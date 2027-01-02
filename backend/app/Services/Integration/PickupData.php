<?php

namespace App\Services\Integration;

use App\Models\Npbg;
use App\Models\TrackingPhoto;
use App\Services\DeliveryTracking;
use App\Services\ItemRequestFulfillmentService;
use App\Services\SalesDeliveryService;
use App\Services\SalesOrderService;
use App\Support\SchemaCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** For DataReader: where the goods of a Sales Order are picked up. One pickup = one delivery order in one warehouse. */
trait PickupData
{
    private const PICKUP = ['delivery_order' => 'string', 'delivery_note_number' => 'string', 'status' => 'string', 'warehouse_code' => 'string', 'warehouse_name' => 'string', 'warehouse_address' => 'string',
        'prepared_at' => 'datetime', 'ready_at' => 'datetime', 'ready_photo_url' => 'string', 'handed_over_at' => 'datetime', 'pickup_photo_url' => 'string', 'taken_by' => 'string',
        'items' => ['line' => 'integer', 'item_code' => 'string', 'description' => 'string', 'qty' => 'decimal', 'unit' => 'string']];

    private const PICKUP_STATUS = ['DISIAPKAN' => 'PREPARED', 'SIAP' => 'READY', 'DISERAHKAN' => 'HANDED_OVER'];

    /** a photo of a pickup, in its address => the slot it is kept in */
    private const PICKUP_PHOTOS = ['ready' => 'ready', 'pickup' => 'handover'];

    /** The photo at /pickup-photos/{fulfillment}-{ready|pickup}, when it is one of a Sales Order's goods and the key may see it. */
    public static function pickupPhoto(string $name, Access $access): ?TrackingPhoto
    {
        if (! self::hasPickups() || ! preg_match('/^(\d{1,18})-(ready|pickup)$/', $name, $m) || array_intersect(['pickups', "pickups.{$m[2]}_photo_url"], $access->without('sales_orders'))
            || ! self::orderWork()->where('f.id', (int) $m[1])->whereIn('f.status', $m[2] === 'ready' ? ['SIAP', 'DISERAHKAN'] : ['DISERAHKAN'])->exists()) {
            return null;
        }

        return TrackingPhoto::where(['entity' => ItemRequestFulfillmentService::PHOTO_ENTITY, 'entity_id' => (int) $m[1], 'slot' => self::PICKUP_PHOTOS[$m[2]]])->first();
    }

    /** How far an order is, in one word: the approvals of the order, then those of its Item Request, then the warehouse. */
    private static function progress(object $order, Collection $requests, array $pickups): string
    {
        if ($order->status !== 'CONFIRMED') {
            return $order->status === 'WAITING' ? 'WAITING_APPROVAL' : $order->status;
        }
        $stops = array_column($pickups, 'status');
        $open = $requests->whereNotIn('status', ['SELESAI', 'DITOLAK', 'DIBATALKAN'])->last();

        return match (true) {
            in_array('READY', $stops, true) => 'READY_FOR_PICKUP',
            in_array('PREPARED', $stops, true) => 'PREPARED',
            $open !== null => match (true) {
                in_array($open->status, ['MENUNGGU', 'DIPROSES', 'PERLU_PERBAIKAN', 'CEK_LAPANGAN'], true) => 'IN_VERIFICATION',
                str_starts_with($open->status, 'APPROVAL_') => 'IN_REQUEST_APPROVAL',
                $stops !== [] => 'PARTLY_PICKED_UP',
                in_array($open->status, ['MENUNGGU_PENGADAAN', 'MENUNGGU_BARANG'], true) => 'WAITING_PURCHASE',
                default => 'AT_WAREHOUSE',
            },
            $stops !== [] => 'PICKED_UP',
            default => 'APPROVED',
        };
    }

    private static function hasPickups(): bool
    {
        return SchemaCache::hasTable('warehouse_gate_links') && SchemaCache::hasTable('item_request_fulfillment_lines');
    }

    /** the warehouse's work on a Sales Order, by the order's id */
    private static function orderWork(): Builder
    {
        return DB::table('warehouse_gate_links as g')->join('item_requests as r', 'r.id', '=', 'g.item_request_id')
            ->leftJoin('item_request_fulfillments as f', 'f.item_request_id', '=', 'r.id')->where('g.owner_type', SalesOrderService::OWNER);
    }

    /** what the warehouse noted on a Sales Order's requests; it stays when a delivery order is taken back whole */
    private static function warehouseNotes(): Builder
    {
        return DB::table('warehouse_gate_links as g')->join('item_request_approvals as a', 'a.item_request_id', '=', 'g.item_request_id')
            ->where(['g.owner_type' => SalesOrderService::OWNER, 'a.stage' => 'GUDANG']);
    }

    /** Orders whose goods the warehouse has prepared at some time, and those the delivery system has already: it must hear when one is taken back. */
    private function onlyPrepared(Builder $q): void
    {
        $q->where(fn ($w) => $w->whereRaw('1 = 0')
            ->when(self::hasPickups(), fn ($w) => $w->orWhereIn('sales_orders.id', self::orderWork()->whereNotNull('f.id')->select('g.owner_id'))
                ->orWhereIn('sales_orders.id', self::warehouseNotes()->where('a.action', 'FULFILL')->select('g.owner_id')))
            ->when(DeliveryTracking::ready(), fn ($w) => $w->orWhereIn('sales_orders.id', DB::table(DeliveryTracking::TABLE)->select('sales_order_id'))));
    }

    /** changed since then: the order itself or what the warehouse did for it, which leaves the order's own time as it was */
    private function ordersChangedSince(Builder $q, string $since): void
    {
        $q->where(fn ($w) => $w->where('updated_at', '>=', $since)->when(self::hasPickups(), fn ($w) => $w->orWhereIn('id',
            self::orderWork()->where(fn ($x) => $x->where('r.updated_at', '>=', $since)->orWhere('f.updated_at', '>=', $since))->select('g.owner_id'))
            ->orWhereIn('id', self::warehouseNotes()->where('a.created_at', '>=', $since)->select('g.owner_id'))));
    }

    /** @return array{0: Collection, 1: Collection, 2: Collection} order id => its pickups; order id => the last time the warehouse did something; order id => its Item Requests, oldest first */
    private function pickups(Collection $orders): array
    {
        if (! self::hasPickups()) {
            return [collect(), collect(), collect()];
        }
        $work = self::orderWork()->whereIn('g.owner_id', $orders)->orderBy('r.id')->get(['g.owner_id', 'r.status', 'r.updated_at as r_at', 'f.updated_at as f_at'])->groupBy('owner_id');
        $noted = self::warehouseNotes()->whereIn('g.owner_id', $orders)->groupBy('g.owner_id')->selectRaw('g.owner_id, MAX(a.created_at) as at')->pluck('at', 'owner_id');
        $changed = $work->map(fn ($g, $id) => max($g->max('r_at'), $g->max('f_at'), $noted->get($id)));
        $lines = self::orderWork()->whereIn('g.owner_id', $orders)->whereIn('f.status', array_keys(self::PICKUP_STATUS))
            ->join('item_request_fulfillment_lines as l', 'l.item_request_fulfillment_id', '=', 'f.id')->join('item_request_lines as i', 'i.id', '=', 'l.item_request_line_id')
            ->orderBy('f.id')->orderBy('l.id')
            ->get([...(SalesDeliveryService::ready() ? ['f.sd_number'] : []), 'g.owner_id', 'f.id', 'f.item_request_id', 'f.status', 'f.no_npbg', 'f.prepared_at', 'f.handed_at', 'f.received_by_name', 'l.qty', 'l.handed_qty', 'l.npbg_id', 'l.warehouse_id', 'i.kode_barang', 'i.deskripsi_barang', 'i.satuan']);

        // one line may come from several warehouses: the stock movements know how much from which
        $moved = DB::table('stock_movements')->where('reference_type', (new Npbg)->getMorphClass())->whereIn('reference_id', $lines->pluck('npbg_id')->filter())
            ->whereIn('movement_type', ['RESERVATION', 'RELEASE_RESERVATION', 'STOCK_OUT'])->groupBy('reference_id', 'warehouse_id')
            ->selectRaw('reference_id, warehouse_id, SUM(reserved_after - reserved_before) as held, SUM(actual_before - actual_after) as gone')->get()->groupBy('reference_id');
        $ready = ItemRequestFulfillmentService::readyMany($lines->unique('id'));
        $photos = DB::table('tracking_photos')->where('entity', ItemRequestFulfillmentService::PHOTO_ENTITY)->whereIn('slot', self::PICKUP_PHOTOS)->whereIn('entity_id', $lines->pluck('id')->unique())
            ->get(['entity_id', 'slot'])->mapWithKeys(fn ($p) => ["{$p->entity_id}-{$p->slot}" => true]);
        // fetched with the same API key
        $photo = fn (object $f, string $kind) => isset($photos["{$f->id}-".self::PICKUP_PHOTOS[$kind]]) && ($kind === 'ready' ? $f->status !== 'DISIAPKAN' : $f->status === 'DISERAHKAN') ? url("/api/v1/pickup-photos/{$f->id}-{$kind}") : null;
        $stops = [];
        foreach ($lines as $l) {
            $done = $l->status === 'DISERAHKAN';
            $from = ($moved->get($l->npbg_id) ?? collect())->mapWithKeys(fn ($m) => [$m->warehouse_id => round((float) ($done ? $m->gone : $m->held), 2)])->filter(fn ($q) => $q > 0);
            $qty = (float) ($done ? $l->handed_qty : $l->qty);
            if ($from->isEmpty() && $qty > 0) {
                $from = collect([(int) $l->warehouse_id => $qty]);
            }
            foreach ($from as $wh => $q) {
                $stops["{$l->id}@{$wh}"] ??= ['of' => $l, 'wh' => $wh, 'items' => []];
                $stops["{$l->id}@{$wh}"]['items'][] = ['line' => count($stops["{$l->id}@{$wh}"]['items']) + 1, 'item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => $q, 'unit' => $l->satuan];
            }
        }
        $warehouses = DB::table('warehouses')->whereIn('id', array_column($stops, 'wh'))->get()->keyBy('id');

        return [collect($stops)->groupBy(fn ($s) => $s['of']->owner_id)->map(fn ($g) => $g->map(fn ($s) => [
            'delivery_order' => $s['of']->no_npbg, 'delivery_note_number' => $s['of']->sd_number ?? null, 'status' => self::PICKUP_STATUS[$s['of']->status], 'warehouse_code' => $warehouses->get($s['wh'])?->code,
            'warehouse_name' => $warehouses->get($s['wh'])?->name, 'warehouse_address' => $warehouses->get($s['wh'])?->address ?? null,
            'prepared_at' => self::time($s['of']->prepared_at), 'ready_at' => $ready[$s['of']->id]['at'] ?? null, 'ready_photo_url' => $photo($s['of'], 'ready'),
            'handed_over_at' => self::time($s['of']->handed_at), 'pickup_photo_url' => $photo($s['of'], 'pickup'), 'taken_by' => $s['of']->received_by_name, 'items' => $s['items'],
        ])->values()->all()), $changed, $work];
    }
}
