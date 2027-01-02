<?php

namespace App\Services\Inventory;

use App\Models\Item;
use App\Support\RequestOrigin;
use App\Support\SchemaCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What will be left of an item (agreed 2027-01-02): stock − what the Item Requests still ask + what is being bought.
 *
 *  - stock     on hand, held for a prepared Delivery Order included (it is still asked until it is handed over);
 *  - asked     lines of Item Requests not finished, refused or cancelled: the approved (before that the asked) quantity
 *              not handed over yet. A Sales / Manufacturing Order asks with an Item Request too, so only those count;
 *  - incoming  running Purchase Requests without a PO, and what is not received of running POs (OnOrder).
 *
 * Below zero = short: the Purchase Request has to cover at least that. Draft Purchase Requests are not in it, they are
 * what is being decided.
 */
class Forecast
{
    /** @return array<int, array{stock:float, asked:float, ppb:float, po:float, draft:float, forecast:float}> item id => its figures */
    public static function byItem(array $itemIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        if ($ids === []) {
            return [];
        }
        $stock = DB::table('inventory')->whereIn('item_id', $ids)->groupBy('item_id')->selectRaw('item_id, SUM(actual_qty) q')->pluck('q', 'item_id');
        $asked = self::requests($ids)->groupBy('l.item_id')->selectRaw('l.item_id, SUM('.self::LEFT.') q')->pluck('q', 'item_id');
        $coming = OnOrder::byItem($ids);
        $out = [];
        foreach ($ids as $id) {
            $o = $coming[$id] ?? ['ppb' => 0.0, 'po' => 0.0, 'draft' => 0.0];
            $s = round((float) ($stock[$id] ?? 0), 2);
            $a = round((float) ($asked[$id] ?? 0), 2);
            $out[$id] = ['stock' => $s, 'asked' => $a, 'ppb' => $o['ppb'], 'po' => $o['po'], 'draft' => $o['draft'], 'forecast' => round($s - $a + $o['ppb'] + $o['po'], 2)];
        }

        return $out;
    }

    /** Where the figure of one item comes from: every document behind it. */
    public static function explain(Item $item): array
    {
        $f = self::byItem([$item->id])[$item->id];
        $rows = self::requests([$item->id])->orderBy('r.id')->orderBy('l.id')
            ->get(['r.id', 'r.number', 'r.status', 'r.requester_name', 'r.needed_date', DB::raw(self::LEFT.' as q')])->groupBy('id');
        $requests = \App\Models\ItemRequest::whereIn('id', $rows->keys())->get()->keyBy('id');
        RequestOrigin::load($requests);
        $docs = OnOrder::documents($item->id);

        return ['item' => ['id' => $item->id, 'code' => $item->code, 'description' => $item->description, 'unit' => $item->unit?->code], ...$f,
            'after' => round($f['forecast'] + $f['draft'], 2),
            'requests' => $rows->map(function ($g, $id) use ($requests) {
                $o = RequestOrigin::of($requests[$id]);

                return ['id' => (int) $id, 'number' => $g[0]->number, 'status' => $g[0]->status, 'requester' => $o['customer'] ?? $g[0]->requester_name,
                    'origin' => $o ? ['type' => $o['type'], 'id' => $o['id'], 'number' => $o['number']] : null, 'needed_date' => $g[0]->needed_date ? substr((string) $g[0]->needed_date, 0, 10) : null,
                    'qty' => round((float) $g->sum('q'), 2)];
            })->values()->all(),
            'purchase_requests' => $docs['ppb'], 'purchase_orders' => $docs['po'], 'drafts' => $docs['draft']];
    }

    private const LEFT = 'COALESCE(l.approved_qty, l.qty) - COALESCE(l.fulfilled_qty, 0)';

    private static function requests(array $ids): Builder
    {
        return DB::table('item_request_lines as l')->join('item_requests as r', 'r.id', '=', 'l.item_request_id')->whereIn('l.item_id', $ids)
            ->whereNotIn('r.status', ['SELESAI', 'DITOLAK', 'DIBATALKAN'])->where(fn ($w) => $w->whereNull('l.decision')->orWhere('l.decision', '!=', 'TOLAK'))
            ->when(SchemaCache::hasColumn('item_request_lines', 'closed_at'), fn ($q) => $q->whereNull('l.closed_at'))
            ->whereRaw('('.self::LEFT.') > 0');
    }
}
