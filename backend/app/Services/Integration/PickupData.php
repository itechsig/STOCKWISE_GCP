<?php

namespace App\Services\Integration;

use App\Models\Npbg;
use App\Services\ItemRequestFulfillmentService;
use App\Services\SalesOrderService;
use App\Support\SchemaCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** For DataReader: where the goods of a Sales Order are picked up. One pickup = one delivery order in one warehouse. */
trait PickupData
{
    private const PICKUP = ['delivery_order' => 'string', 'status' => 'string', 'warehouse_code' => 'string', 'warehouse_name' => 'string', 'warehouse_address' => 'string',
        'prepared_at' => 'datetime', 'ready_at' => 'datetime', 'handed_over_at' => 'datetime', 'taken_by' => 'string',
        'items' => ['line' => 'integer', 'item_code' => 'string', 'description' => 'string', 'qty' => 'decimal', 'unit' => 'string']];

    private const PICKUP_STATUS = ['DISIAPKAN' => 'PREPARED', 'SIAP' => 'READY', 'DISERAHKAN' => 'HANDED_OVER'];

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

    /** changed since then: the order itself or what the warehouse did for it, which leaves the order's own time as it was */
    private function ordersChangedSince(Builder $q, string $since): void
    {
        $q->where(fn ($w) => $w->where('updated_at', '>=', $since)->when(self::hasPickups(), fn ($w) => $w->orWhereIn('id',
            self::orderWork()->where(fn ($x) => $x->where('r.updated_at', '>=', $since)->orWhere('f.updated_at', '>=', $since))->select('g.owner_id'))));
    }

    /** @return array{0: Collection, 1: Collection} order id => its pickups; order id => the last time the warehouse did something */
    private function pickups(Collection $orders): array
    {
        if (! self::hasPickups()) {
            return [collect(), collect()];
        }
        $changed = self::orderWork()->whereIn('g.owner_id', $orders)->get(['g.owner_id', 'r.updated_at as r_at', 'f.updated_at as f_at'])
            ->groupBy('owner_id')->map(fn ($g) => max($g->max('r_at'), $g->max('f_at')));
        $lines = self::orderWork()->whereIn('g.owner_id', $orders)->whereIn('f.status', array_keys(self::PICKUP_STATUS))
            ->join('item_request_fulfillment_lines as l', 'l.item_request_fulfillment_id', '=', 'f.id')->join('item_request_lines as i', 'i.id', '=', 'l.item_request_line_id')
            ->orderBy('f.id')->orderBy('l.id')
            ->get(['g.owner_id', 'f.id', 'f.item_request_id', 'f.status', 'f.no_npbg', 'f.prepared_at', 'f.handed_at', 'f.received_by_name', 'l.qty', 'l.handed_qty', 'l.npbg_id', 'l.warehouse_id', 'i.kode_barang', 'i.deskripsi_barang', 'i.satuan']);

        // one line may come from several warehouses: the stock movements know how much from which
        $moved = DB::table('stock_movements')->where('reference_type', (new Npbg)->getMorphClass())->whereIn('reference_id', $lines->pluck('npbg_id')->filter())
            ->whereIn('movement_type', ['RESERVATION', 'RELEASE_RESERVATION', 'STOCK_OUT'])->groupBy('reference_id', 'warehouse_id')
            ->selectRaw('reference_id, warehouse_id, SUM(reserved_after - reserved_before) as held, SUM(actual_before - actual_after) as gone')->get()->groupBy('reference_id');
        $ready = ItemRequestFulfillmentService::readyMany($lines->unique('id'));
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
            'delivery_order' => $s['of']->no_npbg, 'status' => self::PICKUP_STATUS[$s['of']->status], 'warehouse_code' => $warehouses->get($s['wh'])?->code,
            'warehouse_name' => $warehouses->get($s['wh'])?->name, 'warehouse_address' => $warehouses->get($s['wh'])?->address ?? null,
            'prepared_at' => self::time($s['of']->prepared_at), 'ready_at' => $ready[$s['of']->id]['at'] ?? null, 'handed_over_at' => self::time($s['of']->handed_at), 'taken_by' => $s['of']->received_by_name, 'items' => $s['items'],
        ])->values()->all()), $changed];
    }
}
