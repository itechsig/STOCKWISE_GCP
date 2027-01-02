<?php

namespace App\Services;

use App\Models\ItemRequestFulfillment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Support\LooseSearch;
use App\Support\SchemaCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * SD (Sales Delivery, surat jalan): the delivery note that goes to the customer with the goods of a Sales Order. It is
 * the warehouse's shipment itself (one Delivery Order of the order's Item Request) under its own number, made by itself
 * when the approvals give the goods: nothing is typed again and no stock moves twice. Without prices.
 */
class SalesDeliveryService
{
    /** the shipment's own status => the SD's; a received one is DELIVERED */
    public const STATUS = ['DISIAPKAN' => 'PREPARED', 'SIAP' => 'READY', 'DISERAHKAN' => 'SHIPPED'];

    public static function ready(): bool
    {
        return SchemaCache::hasColumn('item_request_fulfillments', 'sd_number');
    }

    /** A new shipment of a Sales Order takes the next number. */
    public static function number(ItemRequestFulfillment $f, int $orderId, ?User $user): void
    {
        if (! self::ready() || $f->sd_number) {
            return;
        }
        $f->update(['sd_number' => app(DocumentNumberService::class)->nextShort('SD')]);
        self::event($orderId, 'SD_CREATED', $user?->id, "{$f->sd_number} · {$f->no_npbg}");
    }

    /** The whole shipment was taken back: its number is not used again, the order says why it is missing. */
    public static function gone(ItemRequestFulfillment $f, ?int $orderId, ?User $user): void
    {
        if ($orderId && self::ready() && $f->sd_number) {
            self::event($orderId, 'SD_CANCELLED', $user?->id, "{$f->sd_number} · {$f->no_npbg}");
        }
    }

    private static function event(int $orderId, string $action, ?int $userId, string $note): void
    {
        DB::table('sales_order_events')->insert(['sales_order_id' => $orderId, 'action' => $action, 'user_id' => $userId, 'note' => $note, 'created_at' => now()]);
    }

    /** Shipments from before there were SDs, oldest first, numbered in the month they were made. */
    public static function numberExisting(): int
    {
        if (! self::ready() || ! SchemaCache::hasTable('warehouse_gate_links')) {
            return 0;
        }
        $rows = self::query()->whereNull('f.sd_number')->orderBy('f.id')->get(['f.id', 'f.prepared_at', 'f.created_at']);
        foreach ($rows as $r) {
            $at = Carbon::parse($r->prepared_at ?? $r->created_at ?? now());
            DB::table('item_request_fulfillments')->where('id', $r->id)->update(['sd_number' => app(DocumentNumberService::class)->nextShort('SD', $at)]);
        }

        return $rows->count();
    }

    /** the shipments of Sales Orders: f = the shipment, r = its Item Request, o = the order */
    private static function query(): Builder
    {
        return DB::table('item_request_fulfillments as f')->join('item_requests as r', 'r.id', '=', 'f.item_request_id')
            ->join('warehouse_gate_links as g', fn ($j) => $j->on('g.item_request_id', '=', 'r.id')->where('g.owner_type', SalesOrderService::OWNER))
            ->join('sales_orders as o', 'o.id', '=', 'g.owner_id');
    }

    /** @param array{search?:?string, status?:?string, from?:?string, to?:?string} $filter */
    public function page(array $filter, int $perPage): array
    {
        $q = self::query()->whereNotNull('f.sd_number');
        foreach (LooseSearch::words((string) ($filter['search'] ?? '')) as $w) {
            $q->where(fn ($x) => $x->where('f.sd_number', 'like', "%{$w}%")->orWhere('o.number', 'like', "%{$w}%")->orWhere('o.customer_name', 'like', "%{$w}%")
                ->orWhere('o.customer_po', 'like', "%{$w}%")->orWhere('f.no_npbg', 'like', "%{$w}%"));
        }
        $received = SalesOrderService::deliveredReady();
        match ($filter['status'] ?? null) {
            'OPEN' => $q->whereIn('f.status', ItemRequestFulfillmentService::OPEN),
            'SHIPPED' => $q->where('f.status', 'DISERAHKAN')->when($received, fn ($x) => $x->whereNull('f.delivered_on')),
            'DELIVERED' => $received ? $q->whereNotNull('f.delivered_on') : $q->whereRaw('1 = 0'),
            default => null,
        };
        ($filter['from'] ?? null) && $q->where('f.created_at', '>=', Carbon::parse($filter['from'], 'Asia/Jakarta')->utc());
        ($filter['to'] ?? null) && $q->where('f.created_at', '<', Carbon::parse($filter['to'], 'Asia/Jakarta')->addDay()->utc());
        $page = $q->orderByDesc('f.id')->select(self::columns())->paginate($perPage);

        return ['data' => $this->present(collect($page->items())), 'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]];
    }

    /** One SD with its goods, by the shipment's id; null when there is none. */
    public function find(int $id): ?array
    {
        $row = self::ready() ? self::query()->where('f.id', $id)->whereNotNull('f.sd_number')->first(self::columns()) : null;
        if (! $row) {
            return null;
        }
        $o = SalesOrder::find($row->order_id);
        $f = ItemRequestFulfillment::find($id);
        $ready = ItemRequestFulfillmentService::readyMany([$f])[$id] ?? null;
        $photos = DB::table('tracking_photos')->where(['entity' => ItemRequestFulfillmentService::PHOTO_ENTITY, 'entity_id' => $id])->pluck('slot')->all();
        $iso = fn ($t) => $t?->copy()->timezone(config('app.timezone'))->toIso8601String();

        return $this->present(collect([$row]))[0] + [
            'contact_person' => $o->contact_person, 'phone' => $o->customer?->phone, 'customer_id' => $o->customer_id,
            'item_request' => ['id' => (int) $row->request_id, 'number' => $row->request_number],
            'npbg_id' => ($n = DB::table('npbg')->where('no_npbg', $row->no_npbg)->min('id')) ? (int) $n : null,
            'ready' => $ready, 'shipped_at' => $iso($f->handed_at), 'note' => $f->note, 'photos' => array_values(array_intersect($photos, ['ready', 'handover', 'signature', 'delivered'])),
            'delivered' => SalesOrderService::deliveredReady() && $f->delivered_on ? ['on' => $f->delivered_on->toDateString(), 'to' => $f->delivered_to, 'note' => $f->delivered_note,
                'by' => User::whereKey($f->delivered_by)->value('name')] : null,
            'lines' => self::goods($id, $row->status === 'DISERAHKAN'),
        ];
    }

    /** @return list<array{item_id:?int, item_code:?string, description:string, qty:float, unit:?string, serials:?string}> */
    public static function goods(int $id, bool $shipped): array
    {
        return DB::table('item_request_fulfillment_lines as l')->join('item_request_lines as i', 'i.id', '=', 'l.item_request_line_id')->leftJoin('npbg as n', 'n.id', '=', 'l.npbg_id')
            ->leftJoin('items as m', 'm.id', '=', 'i.item_id')->where('l.item_request_fulfillment_id', $id)->orderBy('l.id')
            ->get(['i.item_id', 'i.kode_barang', 'i.deskripsi_barang', 'm.description as master', 'i.satuan', 'l.qty', 'l.handed_qty', 'n.no_seri'])
            ->map(fn ($l) => ['item_id' => $l->item_id ? (int) $l->item_id : null, 'item_code' => $l->kode_barang, 'description' => $l->master ?? $l->deskripsi_barang,
                'qty' => round((float) ($shipped ? $l->handed_qty ?? $l->qty : $l->qty), 2), 'unit' => $l->satuan, 'serials' => $l->no_seri ?: null])
            ->filter(fn ($l) => $l['qty'] > 0)->values()->all();
    }

    private static function columns(): array
    {
        return ['f.id', 'f.sd_number', 'f.no_npbg', 'f.status', 'f.prepared_at', 'f.created_at', 'f.received_by_name', ...(SalesOrderService::deliveredReady() ? ['f.delivered_on'] : []),
            'r.id as request_id', 'r.number as request_number', 'o.id as order_id', 'o.number as order_number', 'o.status as order_status', 'o.customer_name', 'o.customer_po', 'o.delivery_address', 'o.delivery_date',
            ...(SalesOrderService::deliveryMethodReady() ? ['o.delivery_method', 'o.delivery_note'] : [])];
    }

    private function present(Collection $rows): array
    {
        $trips = app(DeliveryTracking::class)->of($rows->pluck('order_id')->unique()->values()->all());
        $alone = self::query()->whereIn('o.id', $rows->pluck('order_id')->unique())->groupBy('o.id')->selectRaw('o.id, COUNT(*) n')->pluck('n', 'id');

        return $rows->map(function ($r) use ($trips, $alone) {
            // what the DMS says of it: the trip that names this Delivery Order, or the order's only one
            $trip = $trips->get($r->order_id, collect())->first(fn ($t) => $t['status'] !== 'CANCELLED' && ($t['delivery_order'] === $r->no_npbg || ($t['delivery_order'] === null && ($alone[$r->order_id] ?? 0) === 1)));
            $status = ($r->delivered_on ?? null) || ($trip && $trip['status'] === 'DELIVERED') ? 'DELIVERED' : self::STATUS[$r->status];

            return ['id' => (int) $r->id, 'number' => $r->sd_number, 'date' => Carbon::parse($r->prepared_at ?? $r->created_at)->timezone('Asia/Jakarta')->toDateString(), 'status' => $status,
                'sales_order' => ['id' => (int) $r->order_id, 'number' => $r->order_number, 'status' => $r->order_status], 'customer_name' => $r->customer_name, 'customer_po' => $r->customer_po,
                'delivery_address' => $r->delivery_address, 'delivery_date' => $r->delivery_date ? substr((string) $r->delivery_date, 0, 10) : null,
                'delivery_method' => $r->delivery_method ?? null, 'delivery_note' => $r->delivery_note ?? null, 'npbg' => $r->no_npbg,
                'taken_by' => $r->received_by_name, 'driver' => $trip['driver'] ?? null, 'vehicle' => $trip['vehicle'] ?? null,
                'tracking' => $trip ? ['status' => $trip['status'], 'label' => $trip['label'], 'number' => $trip['number'], 'at' => $trip['at'], 'received_by' => $trip['received_by']] : null];
        })->values()->all();
    }
}
