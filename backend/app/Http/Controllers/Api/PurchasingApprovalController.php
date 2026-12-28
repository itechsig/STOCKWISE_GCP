<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DisassemblyOrder;
use App\Models\MrpProduction;
use App\Models\Ppb;
use App\Models\PriceListDraft;
use App\Models\SalesOrder;
use App\Models\StockAdjustmentDoc;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Disassembly\DisassemblyService;
use App\Services\Mrp\ProductionService;
use App\Services\PpbApprovalService;
use App\Services\PurchaseOrderService;
use App\Services\SalesOrderService;
use App\Support\SchemaCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Approval page's purchasing part: STOCKWISE PPBs waiting for this user's step (Manager / Direktur)
 * and STOCKWISE POs and Draft Purchase Informations waiting for the Direktur. Accurate's PPBs keep their own list (PPB page).
 */
class PurchasingApprovalController extends Controller
{
    public const PERMISSIONS = ['ppb.approve_manager', 'ppb.approve_director', 'po.approve_director', 'npbg.approve_manager', 'npbg.approve_director', 'adjustment.approve',
        'mrp.approve_manager', 'mrp.approve_director', 'disassembly.approve_manager', 'disassembly.approve_director',
        'so.approve_manager', 'so.approve_director', 'ri.correct_approve'];

    /** GET /api/approvals/purchasing: what waits for this user; scope=done: what they decided (ApprovalHistory) */
    public function index(Request $request): JsonResponse
    {
        if ($request->input('scope') === 'done') {
            return response()->json(['data' => \App\Services\ApprovalHistory::of($request->user())]);
        }

        return response()->json(['data' => self::waiting($request->user())]);
    }

    /** @return array{ppb: list<array>, po: list<array>, npbg: list<array>, pi: list<array>, adj: list<array>, mfg: list<array>, so: list<array>, total: int} */
    public static function waiting(User $user): array
    {
        $ppb = [];
        if ($user->hasPermission('ppb.approve_manager') || $user->hasPermission('ppb.approve_director')) {
            $docs = Ppb::query()->whereNull('accurate_reqid')->whereNotNull('created_by')->whereNotNull('no_ppb')
                ->selectRaw('no_ppb, MIN(id) as id, MIN(tgl_ppb) as tgl, COUNT(*) as line_count, MAX(peminta) as peminta, MAX(divisi) as divisi')
                ->groupBy('no_ppb')->orderBy('tgl')->get();
            $status = PpbApprovalService::statusFor($docs->pluck('no_ppb'));
            foreach ($docs as $d) {
                $s = $status[$d->no_ppb] ?? null;
                if (! $s || ! in_array($s['status'], ['MENUNGGU', 'MENUNGGU_DIREKTUR'], true) || ! PpbApprovalService::canDecide($user, $s)) {
                    continue;
                }
                $ppb[] = ['id' => (int) $d->id, 'no_ppb' => $d->no_ppb, 'tgl_ppb' => substr((string) $d->tgl, 0, 10), 'lines' => (int) $d->line_count,
                    'peminta' => $d->peminta, 'divisi' => $d->divisi, 'status' => $s['status'], 'step' => $s['step'],
                    'items' => Ppb::where('no_ppb', $d->no_ppb)->orderBy('id')->limit(3)->pluck('deskripsi_barang')];
            }
        }
        $po = [];
        if ($user->hasPermission(PurchaseOrderService::DIRECTOR)) {
            $last = DB::table(PurchaseOrderService::LOG.' as a')->whereRaw('a.id = (select max(b.id) from '.PurchaseOrderService::LOG.' b where b.purchase_order_id = a.purchase_order_id)')
                ->where('a.action', 'DIAJUKAN')->pluck('a.purchase_order_id');
            foreach (PurchaseOrder::with('vendor:id,name', 'items.quotes.vendor:id,name')->withCount('items')->whereIn('id', $last)->where('status', 'DRAFT')->whereNull('accurate_po_id')->orderBy('id')->get() as $p) {
                $po[] = ['id' => $p->id, 'number' => $p->number, 'vendor' => $p->vendor?->name, 'total' => (float) $p->total, 'items_count' => $p->items_count,
                    'off_pick' => $p->items->filter(fn ($l) => \App\Services\PoDraftService::directorPick($l, $p->vendor_id)['status'] === 'BUKAN')->count(),
                    'from_ppb' => $p->from_ppb_approval, 'date' => $p->date?->toDateString()];
            }
        }

        // manual NPBG (not from a Request Barang): Manager → Direktur
        $npbg = [];
        if ($user->hasPermission('npbg.approve_manager') || $user->hasPermission('npbg.approve_director')) {
            $rows = \App\Models\Npbg::query()->whereNull('accurate_arinvoice_id')->whereNotNull('created_by')->orderBy('id')->get();
            $status = \App\Services\NpbgApprovalService::statusFor($rows->pluck('no_npbg'));
            foreach ($rows->groupBy('no_npbg') as $no => $docRows) {
                $s = $status[$no] ?? null;
                if (! $s || ! \App\Services\NpbgApprovalService::canDecide($user, $s)) {
                    continue;
                }
                $first = $docRows->first();
                $npbg[] = ['id' => $first->id, 'no_npbg' => $no, 'tgl_npbg' => $first->tgl_npbg?->toDateString(), 'pelanggan' => $first->pelanggan,
                    'peminta' => $first->peminta, 'divisi' => $first->divisi, 'step' => $s['step'],
                    'items' => $docRows->map(fn ($r) => "{$r->deskripsi_barang} ".rtrim(rtrim(number_format((float) $r->kuantitas, 2, ',', '.'), '0'), ',')." {$r->satuan}")->values()];
            }
        }

        // a Draft Purchase Information Purchasing sent: the Direktur picks a vendor per item, then approves
        $pi = [];
        if ($user->hasPermission(PurchaseOrderService::DIRECTOR) && SchemaCache::hasColumn('price_list_drafts', 'submitted_at')) {
            $drafts = PriceListDraft::with('submitter:id,name')->where('status', PriceListDraft::WAITING)->orderBy('submitted_at')->orderBy('id')->get();
            $count = fn (string $table) => DB::table($table)->whereIn('price_list_draft_id', $drafts->pluck('id'))->groupBy('price_list_draft_id')
                ->selectRaw('price_list_draft_id, COUNT(*) as n')->pluck('n', 'price_list_draft_id');
            [$items, $vendors] = [$count('price_list_draft_items'), $count('price_list_draft_vendors')];
            foreach ($drafts as $d) {
                $pi[] = ['id' => $d->id, 'number' => $d->number, 'submitted_by' => $d->submitter?->name, 'submitted_at' => $d->submitted_at?->toIso8601String(),
                    'items_count' => (int) ($items[$d->id] ?? 0), 'vendors_count' => (int) ($vendors[$d->id] ?? 0), 'note' => $d->note,
                    'items' => DB::table('price_list_draft_items as l')->join('items as i', 'i.id', '=', 'l.item_id')->where('l.price_list_draft_id', $d->id)
                        ->orderBy('l.id')->limit(3)->pluck('i.description')];
            }
        }

        // a Stock Adjustment submitted by somebody else (nobody approves their own)
        $adj = [];
        if ($user->hasPermission('adjustment.approve') && StockAdjustmentDoc::ready()) {
            $docs = StockAdjustmentDoc::with('warehouse:id,code,name', 'creator:id,name')->withCount(['lines', 'lines as differ_count' => fn ($q) => $q->whereRaw('ABS(difference) >= 0.005')])
                ->where('status', StockAdjustmentDoc::SUBMITTED)->where('created_by', '!=', $user->id)->orderBy('submitted_at')->orderBy('id')->get();
            foreach ($docs as $d) {
                $adj[] = ['id' => $d->id, 'number' => $d->number, 'warehouse' => $d->warehouse?->code, 'reason' => StockAdjustmentDoc::REASONS[$d->reason] ?? $d->reason,
                    'created_by' => $d->creator?->name, 'submitted_at' => $d->submitted_at?->toIso8601String(), 'lines' => (int) $d->lines_count, 'differ' => (int) $d->differ_count];
            }
        }

        // Manufacturing / Disassembly Orders: Manager → Direktur, before anything starts
        $mfg = [];
        foreach (['MO' => [MrpProduction::class, ProductionService::class], 'DSA' => [DisassemblyOrder::class, DisassemblyService::class]] as $type => [$model, $service]) {
            $module = $service::approvalModule();
            if (! $service::approvalReady() || ! ($user->hasPermission("{$module}.approve_manager") || $user->hasPermission("{$module}.approve_director"))) {
                continue;
            }
            foreach ($model::with('responsible:id,name', 'components')->where('status', 'WAITING')->orderBy('submitted_at')->orderBy('id')->get() as $o) {
                if (! $service::canDecide($user, $o)) {
                    continue;
                }
                $mfg[] = ['type' => $type, 'id' => $o->id, 'number' => $o->number, 'product' => $o->product_name, 'qty' => (float) $o->planned_qty, 'unit' => $o->base_unit,
                    'step' => $o->approval_stage, 'bom' => $o->bom_code, 'responsible' => $o->responsible?->name, 'urgent' => $o->priority === 'URGENT',
                    'submitted_at' => $o->submitted_at?->toIso8601String(), 'items' => $o->components->take(3)->pluck('description')->values()];
            }
        }

        // Sales Orders: the Direktur
        $so = [];
        if (SalesOrder::ready() && $user->hasPermission('so.approve_director')) {
            foreach (SalesOrder::with('responsible:id,name', 'lines')->where('status', 'WAITING')->orderBy('submitted_at')->orderBy('id')->get() as $o) {
                if (SalesOrderService::canDecide($user, $o)) {
                    $so[] = ['id' => $o->id, 'number' => $o->number, 'customer' => $o->customer_name, 'total' => (float) $o->total, 'step' => SalesOrderService::stageOf($o), 'lines' => $o->lines->count(),
                        'responsible' => $o->responsible?->name, 'submitted_at' => $o->submitted_at?->toIso8601String(), 'items' => $o->lines->take(3)->pluck('description')->values()];
                }
            }
        }

        // Sales Quotations: the Direktur approves the selling prices and terms
        $sq = [];
        if (\App\Models\SalesQuotation::ready() && $user->hasPermission('sq.approve')) {
            foreach (\App\Models\SalesQuotation::with('responsible:id,name', 'lines')->where('status', 'WAITING')->orderBy('submitted_at')->orderBy('id')->get() as $q) {
                $sq[] = ['id' => $q->id, 'number' => $q->label(), 'customer' => $q->customer_name, 'total' => (float) $q->total, 'revision' => (int) $q->revision, 'lines' => $q->lines->count(),
                    'responsible' => $q->responsible?->name, 'submitted_at' => $q->submitted_at?->toIso8601String(), 'valid_until' => $q->valid_until?->toDateString(),
                    'items' => $q->lines->take(3)->pluck('description')->values()];
            }
        }

        // a receipt correction / cancellation asked by somebody else
        $ric = [];
        if (\App\Models\RiCorrection::ready() && $user->hasPermission('ri.correct_approve')) {
            foreach (\App\Models\RiCorrection::with('requester:id,name', 'ri:id,deskripsi_barang,kode_barang,satuan')->where('status', \App\Models\RiCorrection::PENDING)
                ->where('requested_by', '!=', $user->id)->orderBy('id')->get() as $c) {
                $ric[] = ['id' => $c->id, 'no_ri' => $c->no_ri, 'item' => $c->ri?->deskripsi_barang, 'code' => $c->ri?->kode_barang, 'unit' => $c->ri?->satuan,
                    'old_qty' => $c->old_qty, 'new_qty' => $c->new_qty, 'cancels' => $c->new_qty == 0.0, 'reason' => $c->reason,
                    'requested_by' => $c->requester?->name, 'requested_at' => $c->created_at?->toIso8601String()];
            }
        }

        return ['ppb' => $ppb, 'po' => $po, 'npbg' => $npbg, 'pi' => $pi, 'adj' => $adj, 'mfg' => $mfg, 'so' => $so, 'sq' => $sq, 'ric' => $ric,
            'total' => count($ppb) + count($po) + count($npbg) + count($pi) + count($adj) + count($mfg) + count($so) + count($sq) + count($ric)];
    }
}
