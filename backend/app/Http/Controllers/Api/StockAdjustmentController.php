<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentDoc;
use App\Models\StockAdjustmentEvent;
use App\Models\StockAdjustmentLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockAdjustmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Stock Adjustment (StockAdjustmentService). Every call answers 503 until migration 2026_11_24_100000 has run. */
class StockAdjustmentController extends Controller
{
    private const PEOPLE = ['warehouse:id,code,name', 'creator:id,name', 'submitter:id,name', 'approver:id,name', 'rejecter:id,name', 'poster:id,name', 'canceller:id,name', 'reversalOf:id,number', 'reversals:id,number,status,reversal_of_id'];

    /** items with serial numbers: line id => the serials no longer there */
    private const SERIALS = ['serials' => ['nullable', 'array'], 'serials.*' => ['array', 'max:5000'], 'serials.*.*' => ['string', 'max:100']];

    public function __construct(private readonly StockAdjustmentService $service) {}

    private function ready(): void
    {
        abort_unless(StockAdjustmentDoc::ready(), 503, 'Stock Adjustment belum aktif: migration 2026_11_24_100000_stock_adjustment_documents belum dijalankan.');
    }

    private function doc(int $id): StockAdjustmentDoc
    {
        $this->ready();

        return StockAdjustmentDoc::findOrFail($id);
    }

    /** GET /stock-adjustments?search=&date_from=&date_to=&warehouse_id=&status=&reason=&page= */
    public function index(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date'], 'warehouse_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(StockAdjustmentDoc::STATUSES)], 'reason' => ['nullable', Rule::in(array_keys(StockAdjustmentDoc::REASONS))],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $sum = fn (string $sql) => DB::table('stock_adjustment_lines')->selectRaw($sql)->whereColumn('stock_adjustment_doc_id', 'stock_adjustment_docs.id');
        $q = StockAdjustmentDoc::query()->select('stock_adjustment_docs.*')
            ->selectSub($sum('COUNT(*)'), 'lines_count')->selectSub($sum('COALESCE(SUM(difference), 0)'), 'net_qty')
            ->selectSub($sum('COALESCE(SUM(CASE WHEN difference > 0 THEN difference ELSE 0 END), 0)'), 'plus_qty')
            ->selectSub($sum('COALESCE(SUM(CASE WHEN difference < 0 THEN difference ELSE 0 END), 0)'), 'minus_qty')
            ->with(self::PEOPLE)
            ->when($f['status'] ?? null, fn ($x, $v) => $x->where('status', $v))
            ->when($f['reason'] ?? null, fn ($x, $v) => $x->where('reason', $v))
            ->when($f['warehouse_id'] ?? null, fn ($x, $v) => $x->where('warehouse_id', $v))
            ->when($f['date_from'] ?? null, fn ($x, $v) => $x->whereDate('adjustment_date', '>=', $v))
            ->when($f['date_to'] ?? null, fn ($x, $v) => $x->whereDate('adjustment_date', '<=', $v));
        foreach (preg_split('/\s+/', trim((string) ($f['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $q->where(fn ($x) => $x->where('number', 'like', "%{$w}%")->orWhere('notes', 'like', "%{$w}%")
                ->orWhereHas('creator', fn ($u) => $u->where('name', 'like', "%{$w}%"))
                ->orWhereHas('lines.item', fn ($i) => $i->where('code', 'like', "%{$w}%")->orWhere('description', 'like', "%{$w}%")));
        }
        $page = $q->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 20));

        return response()->json([
            'data' => collect($page->items())->map(fn (StockAdjustmentDoc $d) => $this->row($d) + ['lines_count' => (int) $d->lines_count, 'net_qty' => round((float) $d->net_qty, 2),
                'plus_qty' => round((float) $d->plus_qty, 2), 'minus_qty' => round((float) $d->minus_qty, 2)])->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET /stock-adjustments/form-options */
    public function options(): JsonResponse
    {
        $this->ready();

        return response()->json(['data' => [
            'warehouses' => Warehouse::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'reasons' => collect(StockAdjustmentDoc::REASONS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
        ]]);
    }

    /** GET /stock-adjustments/items?warehouse_id=&search=&ids[]= — Master Items with their stock in the warehouse now */
    public function items(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate(['warehouse_id' => ['required', 'integer', 'exists:warehouses,id'], 'search' => ['nullable', 'string', 'max:100'], 'ids' => ['nullable', 'array', 'max:200'], 'ids.*' => ['integer']]);
        $items = Item::query()->where('is_active', true)->where(fn ($q) => $q->whereNull('product_kind')->orWhere('product_kind', '!=', 'JASA'))
            ->when($f['ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids))
            ->named($f['search'] ?? null)
            ->with('unit:id,code')->orderBy('code')->limit(empty($f['ids']) ? 30 : 200)->get(['id', 'code', 'description', 'unit_id']);
        $stock = $this->service->stock((int) $f['warehouse_id'], $items->pluck('id')->all());

        return response()->json(['data' => $items->map(fn (Item $i) => ['id' => $i->id, 'code' => $i->code, 'description' => $i->description, 'unit' => $i->unit?->code, 'system_qty' => $stock[$i->id]])]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->payload($this->doc($id), $request->user());
    }

    public function store(Request $request): JsonResponse
    {
        $this->ready();

        return $this->payload($this->service->create($request->user(), $this->fields($request)), $request->user())->setStatusCode(201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->payload($this->service->update($this->doc($id), $request->user(), $this->fields($request)), $request->user());
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        return $this->payload($this->service->submit($this->doc($id), $request->user()), $request->user());
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']] + self::SERIALS);

        return $this->payload($this->service->approve($this->doc($id), $request->user(), $data['note'] ?? null, $data['serials'] ?? []), $request->user());
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        return $this->payload($this->service->reject($this->doc($id), $request->user(), $this->reason($request)), $request->user());
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        return $this->payload($this->service->reopen($this->doc($id), $request->user(), $this->reason($request)), $request->user());
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->payload($this->service->cancel($this->doc($id), $request->user(), $this->reason($request)), $request->user());
    }

    public function post(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(self::SERIALS);

        return $this->payload($this->service->post($this->doc($id), $request->user(), $data['serials'] ?? []), $request->user());
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        return $this->payload($this->service->reverse($this->doc($id), $request->user(), $this->reason($request)), $request->user())->setStatusCode(201);
    }

    public function markAccurate(Request $request, int $id): JsonResponse
    {
        return $this->payload($this->service->markAccurate($this->doc($id), $request->user()), $request->user());
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Alasan wajib diisi.'])['reason'];
    }

    private function fields(Request $request): array
    {
        return $request->validate([
            'adjustment_date' => ['required', 'date', 'before_or_equal:today'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'reason' => ['required', Rule::in(array_keys(StockAdjustmentDoc::REASONS))],
            'notes' => ['nullable', 'string', 'max:2000'],
            'stock_opname_id' => ['nullable', 'integer', 'exists:stock_opnames,id'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'integer', 'distinct', 'exists:items,id'],
            'lines.*.actual_qty' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
        ], [
            'adjustment_date.before_or_equal' => 'Tanggal adjustment tidak boleh di masa depan.',
            'lines.required' => 'Pilih minimal satu barang.', 'lines.*.item_id.distinct' => 'Barang yang sama ditulis dua kali.',
            'lines.*.actual_qty.required' => 'Isi stok aktual setiap barang.', 'lines.*.actual_qty.min' => 'Stok aktual tidak boleh negatif.',
        ]);
    }

    private function payload(StockAdjustmentDoc $doc, User $user): JsonResponse
    {
        $doc->refresh()->load(self::PEOPLE);
        $lines = $doc->lines()->with('item:id,code,description,is_active,manage_sn', 'unit:id,code')->orderBy('id')->get();
        $serials = StockAdjustment::whereIn('stock_adjustment_line_id', $lines->pluck('id'))->get()->keyBy('stock_adjustment_line_id');
        $open = ! in_array($doc->status, [StockAdjustmentDoc::POSTED, StockAdjustmentDoc::CANCELLED], true);
        $now = $open ? $this->service->stock($doc->warehouse_id, $lines->pluck('item_id')->all()) : [];

        return response()->json(['data' => $this->row($doc) + $this->service->totals($lines) + [
            'lines_count' => $lines->count(),
            'items' => $lines->map(fn (StockAdjustmentLine $l) => [
                'id' => $l->id, 'item_id' => $l->item_id, 'code' => $l->item?->code, 'description' => $l->item?->description, 'unit' => $l->unit?->code,
                'system_qty' => $l->system_qty, 'actual_qty' => $l->actual_qty, 'difference' => $l->difference, 'note' => $l->note,
                // the stock of today, while it is not posted: another figure than system_qty means it moved
                'current_qty' => $open ? $now[$l->item_id] : null, 'stock_before' => $l->stock_before, 'stock_after' => $l->stock_after, 'stock_movement_id' => $l->stock_movement_id,
                'manage_sn' => (bool) $l->item?->manage_sn, 'serials' => \App\Support\RiSerials::split($serials[$l->id]?->serials ?? null),
            ])->values(),
            'conflicts' => $open ? $this->service->conflicts($doc, $lines) : [],
            'can' => $this->service->abilities($doc, $user),
            'events' => $doc->events()->orderByDesc('id')->get()->map(fn (StockAdjustmentEvent $e) => ['id' => $e->id, 'event' => $e->event, 'from' => $e->from_status, 'to' => $e->to_status,
                'note' => $e->note, 'meta' => $e->meta, 'user' => $e->user_name, 'at' => $e->created_at?->toIso8601String()]),
        ]]);
    }

    private function row(StockAdjustmentDoc $d): array
    {
        return [
            'id' => $d->id, 'number' => $d->number, 'date' => $d->adjustment_date?->toDateString(), 'warehouse' => $d->warehouse?->only('id', 'code', 'name'),
            'reason' => $d->reason, 'reason_label' => StockAdjustmentDoc::REASONS[$d->reason] ?? $d->reason, 'notes' => $d->notes, 'status' => $d->status,
            'created_by' => $d->creator?->name, 'created_at' => $d->created_at?->toIso8601String(),
            'submitted_by' => $d->submitter?->name, 'submitted_at' => $d->submitted_at?->toIso8601String(),
            'approved_by' => $d->approver?->name, 'approved_at' => $d->approved_at?->toIso8601String(), 'approval_note' => $d->approval_note,
            'rejected_by' => $d->rejecter?->name, 'rejected_at' => $d->rejected_at?->toIso8601String(), 'reject_reason' => $d->reject_reason,
            'posted_by' => $d->poster?->name, 'posted_at' => $d->posted_at?->toIso8601String(),
            'cancelled_by' => $d->canceller?->name, 'cancelled_at' => $d->cancelled_at?->toIso8601String(), 'cancel_reason' => $d->cancel_reason,
            'accurate_recorded' => (bool) $d->accurate_recorded_at,
            'reversal_of' => $d->reversalOf?->only('id', 'number'), 'reversals' => $d->reversals->map->only('id', 'number', 'status')->values(),
        ];
    }
}
