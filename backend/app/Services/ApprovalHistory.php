<?php

namespace App\Services;

use App\Models\DisassemblyOrder;
use App\Models\MrpProduction;
use App\Models\Npbg;
use App\Models\Ppb;
use App\Models\PriceListDraft;
use App\Models\PurchaseOrder;
use App\Models\RiCorrection;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\StockAdjustmentDoc;
use App\Models\StockOpname;
use App\Models\User;
use App\Support\SchemaCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The History tab of the Approval page: what this user decided, every document once with their last decision, read from
 * the log each module already keeps. (Item Requests have their own list: ItemRequestController::approvals, scope=done.)
 * As in the inbox, a module shows only to who may approve in it, so nobody sees prices here they do not see there.
 */
class ApprovalHistory
{
    private const LIMIT = 50;

    /** the words of the logs => what the page says */
    private const SAYS = [
        'APPROVE' => 'Approved', 'APPROVED' => 'Approved', 'APPROVE_MANAGER' => 'Approved (Manager)', 'APPROVED_MANAGER' => 'Approved (Manager)', 'APPROVED_DIRECTOR' => 'Approved (Director)',
        'REJECT' => 'Rejected', 'REJECTED' => 'Rejected', 'RETURN' => 'Sent back', 'RETURNED' => 'Sent back', 'REVISION_REQUESTED' => 'Revision asked',
    ];

    /** @return list<array{type:string, id:int, number:?string, title:?string, subtitle:string, amount:?float, decision:string, note:?string, at:string}> newest first */
    public static function of(User $user): array
    {
        $may = fn (string ...$p) => collect($p)->contains(fn ($x) => $user->hasPermission($x));
        $rows = collect();
        $add = function (string $type, Collection $last, Collection $docs, callable $show) use ($rows): void {
            foreach ($last as $key => $d) {
                if ($doc = $docs->get($key)) {
                    $rows->push(['type' => $type] + $show($doc) + ['subtitle' => '', 'amount' => null, 'decision' => self::SAYS[$d->action] ?? $d->action, 'note' => $d->note, 'at' => Carbon::parse($d->created_at)->toIso8601String()]);
                }
            }
        };
        $sub = fn (...$parts) => implode(' · ', array_filter($parts));

        if ($may('ppb.approve_manager', 'ppb.approve_director')) {
            $last = self::last(DB::table(PpbApprovalService::TABLE), $user, 'no_ppb');
            $add('PPB', $last, Ppb::whereIn('no_ppb', $last->keys())->orderBy('id')->get(['id', 'no_ppb', 'peminta', 'divisi'])->groupBy('no_ppb'),
                fn ($g) => ['id' => $g[0]->id, 'number' => $g[0]->no_ppb, 'title' => $g[0]->peminta ?? 'PPB', 'subtitle' => $sub($g->count().' items', $g[0]->divisi)]);
        }
        if ($may('npbg.approve_manager', 'npbg.approve_director')) {
            $last = self::last(DB::table(NpbgApprovalService::TABLE), $user, 'no_npbg');
            $add('NPBG', $last, Npbg::whereIn('no_npbg', $last->keys())->orderBy('id')->get(['id', 'no_npbg', 'peminta', 'pelanggan', 'divisi'])->groupBy('no_npbg'),
                fn ($g) => ['id' => $g[0]->id, 'number' => $g[0]->no_npbg, 'title' => $g[0]->peminta ?? $g[0]->pelanggan ?? 'Delivery Order', 'subtitle' => $sub($g[0]->pelanggan, $g[0]->divisi)]);
        }
        if ($may(PurchaseOrderService::DIRECTOR)) {
            $last = self::last(DB::table(PurchaseOrderService::LOG), $user, 'purchase_order_id');
            $add('PO', $last, PurchaseOrder::with('vendor:id,name')->withCount('items')->whereKey($last->keys())->get()->keyBy('id'),
                fn ($p) => ['id' => $p->id, 'number' => $p->number, 'title' => $p->vendor?->name ?? 'PO', 'subtitle' => "{$p->items_count} items", 'amount' => (float) $p->total]);
            $last = self::last(DB::table('doc_audit_logs')->where('res_type', 'price_list_draft'), $user, 'model_id', 'event', 'reason');
            $add('PI', $last, PriceListDraft::whereKey($last->keys())->get()->keyBy('id'), fn ($d) => ['id' => $d->id, 'number' => $d->number, 'title' => $d->number, 'subtitle' => (string) $d->note]);
        }
        if ($may('adjustment.approve') && StockAdjustmentDoc::ready()) {
            $last = self::last(DB::table('stock_adjustment_events'), $user, 'stock_adjustment_doc_id', 'event');
            $add('SADJ', $last, StockAdjustmentDoc::with('warehouse:id,code', 'creator:id,name')->whereKey($last->keys())->get()->keyBy('id'),
                fn ($d) => ['id' => $d->id, 'number' => $d->number, 'title' => $d->creator?->name ?? 'Stock Adjustment', 'subtitle' => $sub($d->warehouse?->code, StockAdjustmentDoc::REASONS[$d->reason] ?? $d->reason)]);
        }
        if ($may('opname.approve')) {
            $last = self::last(DB::table('stock_opname_events'), $user, 'stock_opname_id', 'event');
            $add('ADJ', $last, StockOpname::with('warehouse:id,code,name')->whereKey($last->keys())->get()->keyBy('id'),
                fn ($o) => ['id' => $o->id, 'number' => $o->number, 'title' => $sub($o->warehouse?->code, $o->warehouse?->name) ?: 'Stock Opname']);
        }
        foreach (['MO' => ['mrp', MrpProduction::class], 'DSA' => ['disassembly', DisassemblyOrder::class]] as $type => [$module, $model]) {
            if (! $may("{$module}.approve_manager", "{$module}.approve_director") || ! SchemaCache::hasColumn((new $model)->getTable(), 'approval_stage')) {
                continue;
            }
            $last = $type === 'MO' ? self::last(DB::table('mrp_activities')->where('subject_type', 'MO'), $user, 'subject_id') : self::last(DB::table('disassembly_activities'), $user, 'disassembly_order_id');
            $add($type, $last, $model::with('responsible:id,name')->whereKey($last->keys())->get()->keyBy('id'),
                fn ($o) => ['id' => $o->id, 'number' => $o->number, 'title' => $o->product_name, 'subtitle' => $sub(rtrim(rtrim(number_format((float) $o->planned_qty, 2, ',', '.'), '0'), ',')." {$o->base_unit}", $o->responsible?->name)]);
        }
        if (SalesOrder::ready() && $may('so.approve_manager', 'so.approve_director')) {
            $last = self::last(DB::table('sales_order_events'), $user, 'sales_order_id');
            $add('SO', $last, SalesOrder::with('responsible:id,name')->whereKey($last->keys())->get()->keyBy('id'),
                fn ($o) => ['id' => $o->id, 'number' => $o->number, 'title' => $o->customer_name, 'subtitle' => (string) $o->responsible?->name, 'amount' => (float) $o->total]);
        }
        if (SalesQuotation::ready() && $may('sq.approve')) {
            $last = self::last(DB::table('sales_quotation_events'), $user, 'sales_quotation_id');
            $add('SQ', $last, SalesQuotation::with('responsible:id,name')->whereKey($last->keys())->get()->keyBy('id'),
                fn ($q) => ['id' => $q->id, 'number' => $q->label(), 'title' => $q->customer_name, 'subtitle' => (string) $q->responsible?->name, 'amount' => (float) $q->total]);
        }
        if (RiCorrection::ready() && $may('ri.correct_approve')) {
            $docs = RiCorrection::with('ri:id,deskripsi_barang,kode_barang')->where('decided_by', $user->id)->whereIn('status', [RiCorrection::APPROVED, RiCorrection::REJECTED])->orderByDesc('decided_at')->limit(self::LIMIT)->get()->keyBy('id');
            $add('RIC', $docs->map(fn ($c) => (object) ['action' => $c->status, 'note' => $c->decision_note, 'created_at' => $c->decided_at]), $docs,
                fn ($c) => ['id' => $c->id, 'number' => $c->no_ri ?? 'Receipt', 'title' => $c->ri?->deskripsi_barang ?? $c->ri?->kode_barang ?? 'Receipt', 'subtitle' => (float) $c->new_qty == 0.0 ? 'Cancel the line' : '']);
        }

        return $rows->sortByDesc('at')->values()->all();
    }

    /** The user's last decision on each document of a log: document key => {action, note, created_at}. */
    private static function last(Builder $log, User $user, string $key, string $action = 'action', string $note = 'note'): Collection
    {
        $ids = (clone $log)->where('user_id', $user->id)->whereIn($action, array_keys(self::SAYS))->groupBy($key)->selectRaw('MAX(id) as last_id')->orderByDesc('last_id')->limit(self::LIMIT)->pluck('last_id');

        return DB::table($log->from)->whereIn('id', $ids)->get([$key.' as doc', $action.' as action', $note.' as note', 'created_at'])->keyBy('doc');
    }
}
