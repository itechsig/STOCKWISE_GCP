<?php

namespace App\Services\Integration;

use App\Models\Integration\IntegrationEvent;
use App\Models\Item;
use App\Models\ItemRequest;
use App\Models\ItemRequestApproval;
use App\Models\ItemRequestFulfillment;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Services\PpbApprovalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Notes what happens in STOCKWISE for the systems that asked to know. It watches the documents (the workflow
 * services are not touched): the event is one row in the document's own transaction, so a rolled back document
 * leaves none, and sending is the worker's job. Nothing is written while nobody listens to that event, and a
 * failure here never reaches the document.
 */
final class IntegrationEvents
{
    /** @var array{at: float, types: list<string>}|null */
    private static ?array $wanted = null;

    /** what counts as a change of an item for others */
    private const ITEM_FIELDS = ['code', 'description', 'category_id', 'unit_id', 'item_type', 'product_kind', 'manage_sn', 'is_active'];

    public static function register(): void
    {
        Item::created(fn (Item $i) => self::emit('item.created', $i->code, fn () => self::item($i)));
        Item::updated(fn (Item $i) => $i->wasChanged(self::ITEM_FIELDS) ? self::emit('item.updated', $i->code, fn () => self::item($i) + ['changed' => array_values(array_intersect(self::ITEM_FIELDS, array_keys($i->getChanges())))]) : null);
        StockMovement::created(fn (StockMovement $m) => self::emit('stock.updated', (string) $m->item_id, fn () => self::stock($m)));
        StockOpname::updated(fn (StockOpname $o) => $o->wasChanged('status') && $o->status === 'POSTED' ? self::emit('stock.opname.completed', $o->number, fn () => [
            'number' => $o->number, 'warehouse_code' => DB::table('warehouses')->where('id', $o->warehouse_id)->value('code'), 'posted_at' => now()->toIso8601String()]) : null);
        ItemRequest::created(fn (ItemRequest $r) => self::emit('request.created', $r->number, fn () => self::request($r)));
        ItemRequestApproval::created(function (ItemRequestApproval $a) {
            // the Direktur's yes is the last approval (also the one a Sales Order brings along)
            if ($a->stage === 'DIREKTUR' && $a->action === 'APPROVE') {
                self::emit('request.approved', (string) $a->item_request_id, fn () => self::request(ItemRequest::findOrFail($a->item_request_id)));
            }
        });
        ItemRequestFulfillment::created(fn (ItemRequestFulfillment $f) => self::emit('npbg.created', $f->no_npbg, fn () => self::fulfillment($f)));
        ItemRequestFulfillment::updated(fn (ItemRequestFulfillment $f) => $f->wasChanged('status') && $f->status === 'SIAP' ? self::emit('npbg.ready', $f->no_npbg, fn () => self::fulfillment($f)) : null);
        ItemRequestFulfillment::updated(fn (ItemRequestFulfillment $f) => $f->wasChanged('status') && $f->status === 'DISERAHKAN' ? self::emit('npbg.completed', $f->no_npbg, fn () => self::fulfillment($f)) : null);
        // a "Menunggu PO" entry becomes a purchase order when it leaves that status
        PurchaseOrder::created(fn (PurchaseOrder $p) => $p->status !== PpbApprovalService::WAITING ? self::emit('purchasing.order.created', $p->number, fn () => self::order($p)) : null);
        PurchaseOrder::updated(function (PurchaseOrder $p) {
            if (! $p->wasChanged('status')) {
                return;
            }
            if ($p->getOriginal('status') === PpbApprovalService::WAITING && $p->status !== 'CANCELLED') {
                self::emit('purchasing.order.created', $p->number, fn () => self::order($p));
            }
            if ($p->status === 'APPROVED') {
                self::emit('purchasing.order.approved', $p->number, fn () => self::order($p));
            }
        });
        SalesOrder::updated(fn (SalesOrder $s) => $s->wasChanged('status') && $s->status === 'CONFIRMED' ? self::emit('sales.order.approved', $s->number, fn () => [
            'number' => $s->number, 'status' => $s->status, 'customer' => $s->customer_name, 'customer_po' => $s->customer_po]) : null);
    }

    /** @param  callable(): array<string, mixed>  $payload */
    public static function emit(string $type, ?string $subject, callable $payload): void
    {
        try {
            if (! in_array($type, self::wanted(), true)) {
                return;
            }
            // its own savepoint: on PostgreSQL a failed statement would otherwise spoil the document's transaction
            DB::transaction(fn () => IntegrationEvent::create([
                'uuid' => (string) Str::uuid(), 'type' => $type, 'subject' => $subject === null ? null : mb_substr($subject, 0, 120),
                'payload' => $payload(), 'occurred_at' => now(),
            ]));
        } catch (\Throwable $e) {
            Log::warning("integration event {$type} not written: ".$e->getMessage());
        }
    }

    /** @return list<string> the events somebody listens to, looked up again after a few seconds */
    private static function wanted(): array
    {
        if (self::$wanted && microtime(true) - self::$wanted['at'] < 5) {
            return self::$wanted['types'];
        }
        $types = [];
        if (Integrations::ready()) {
            $lists = DB::table('webhook_subscriptions as w')->join('integrations as i', 'i.id', '=', 'w.integration_id')->whereNull('i.deleted_at')
                ->where('i.status', 'ACTIVE')->where('w.direction', 'OUT')->where('w.is_active', true)->pluck('w.events')
                ->merge(DB::table('integration_syncs as s')->join('integrations as i', 'i.id', '=', 's.integration_id')->whereNull('i.deleted_at')
                    ->where('i.status', 'ACTIVE')->where('s.is_active', true)->whereNotNull('s.events')->pluck('s.events'));
            $types = $lists->flatMap(fn ($j) => json_decode((string) $j, true) ?: [])->unique()->values()->all();
        }
        self::$wanted = ['at' => microtime(true), 'types' => $types];

        return $types;
    }

    /** after a subscription changed, and for the tests */
    public static function forget(): void
    {
        self::$wanted = null;
    }

    private static function item(Item $i): array
    {
        return ['code' => $i->code, 'name' => $i->description, 'kind' => $i->product_kind ?? 'BARANG', 'unit' => $i->unit()->value('code'), 'is_active' => $i->is_active ?? true];
    }

    private static function stock(StockMovement $m): array
    {
        return ['item_code' => DB::table('items')->where('id', $m->item_id)->value('code'), 'warehouse_code' => DB::table('warehouses')->where('id', $m->warehouse_id)->value('code'),
            'movement' => $m->movement_type, 'direction' => (int) $m->direction, 'qty' => (float) $m->qty, 'on_hand' => (float) $m->actual_after,
            'reserved' => (float) $m->reserved_after, 'available' => round((float) $m->actual_after - (float) $m->reserved_after, 2)];
    }

    private static function request(ItemRequest $r): array
    {
        return ['number' => $r->number, 'status' => $r->status, 'requester' => $r->requester_name, 'division' => $r->divisi, 'needed_date' => $r->needed_date ? substr((string) $r->needed_date, 0, 10) : null];
    }

    private static function fulfillment(ItemRequestFulfillment $f): array
    {
        return ['number' => $f->no_npbg, 'status' => $f->status, 'request_number' => DB::table('item_requests')->where('id', $f->item_request_id)->value('number'), 'received_by' => $f->received_by_name];
    }

    private static function order(PurchaseOrder $p): array
    {
        return ['number' => $p->number, 'status' => $p->status, 'date' => $p->date ? substr((string) $p->date, 0, 10) : null, 'vendor' => DB::table('vendors')->where('id', $p->vendor_id)->value('name')];
    }
}
