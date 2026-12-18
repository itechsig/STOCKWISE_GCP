<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Transfer Stok between warehouses (StockTransferService). 503 until its migration ran. */
class StockTransferController extends Controller
{
    public function __construct(private StockTransferService $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'warehouse_id' => ['nullable', 'integer'], 'status' => ['nullable', Rule::in([StockTransfer::POSTED, StockTransfer::REVERSED])],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $q = StockTransfer::query()->withCount('lines')->withSum('lines', 'qty')->with(['fromWarehouse:id,code,name', 'toWarehouse:id,code,name', 'creator:id,name'])
            ->when($f['status'] ?? null, fn ($x, $v) => $x->where('status', $v))
            ->when($f['warehouse_id'] ?? null, fn ($x, $v) => $x->where(fn ($w) => $w->where('from_warehouse_id', $v)->orWhere('to_warehouse_id', $v)));
        foreach (preg_split('/\s+/', trim((string) ($f['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $q->where(fn ($x) => $x->where('number', 'like', "%{$w}%")->orWhere('notes', 'like', "%{$w}%")
                ->orWhereHas('lines.item', fn ($i) => $i->where('code', 'like', "%{$w}%")->orWhere('description', 'like', "%{$w}%")));
        }
        $page = $q->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 20));

        return response()->json([
            'data' => collect($page->items())->map(fn (StockTransfer $t) => $this->row($t) + ['lines_count' => (int) $t->lines_count, 'total_qty' => round((float) $t->lines_sum_qty, 2)])->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** GET /stock-transfers/form-options — the active warehouses */
    public function options(): JsonResponse
    {
        return response()->json(['data' => ['warehouses' => Warehouse::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])]]);
    }

    /** GET /stock-transfers/items?search=&ids[]= — Master Items (not Jasa) with their free stock per warehouse */
    public function items(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'ids' => ['nullable', 'array', 'max:200'], 'ids.*' => ['integer']]);
        $items = Item::query()->where('is_active', true)->where(fn ($q) => $q->whereNull('product_kind')->orWhere('product_kind', '!=', 'JASA'))
            ->when($f['ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids))
            ->named($f['search'] ?? null)
            ->with('unit:id,code')->orderBy('code')->limit(empty($f['ids']) ? 30 : 200)->get(['id', 'code', 'description', 'unit_id']);
        $free = StockTransferService::free($items->pluck('id')->all());

        return response()->json(['data' => $items->map(fn (Item $i) => ['id' => $i->id, 'code' => $i->code, 'description' => $i->description, 'unit' => $i->unit?->code,
            'free' => (object) ($free[$i->id] ?? [])])]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->ready();

        return $this->payload(StockTransfer::findOrFail($id), $request->user());
    }

    public function store(Request $request): JsonResponse
    {
        $this->ready();
        $data = $request->validate([
            'transfer_date' => ['nullable', 'date', 'before_or_equal:today'],
            'from_warehouse_id' => ['required', 'integer'], 'to_warehouse_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'], 'lines.*.item_id' => ['required', 'integer'], 'lines.*.qty' => ['required'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->payload($this->service->create($request->user(), $data), $request->user())->setStatusCode(201);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->ready();
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return $this->payload($this->service->reverse(StockTransfer::findOrFail($id), $request->user(), $data['reason']), $request->user());
    }

    private function payload(StockTransfer $t, User $user): JsonResponse
    {
        $t->load(['fromWarehouse:id,code,name', 'toWarehouse:id,code,name', 'creator:id,name', 'reverser:id,name', 'lines.item:id,code,description,unit_id', 'lines.item.unit:id,code']);

        return response()->json(['data' => $this->row($t) + [
            'reversed_by' => $t->reverser?->name, 'reversed_at' => $t->reversed_at?->toIso8601String(), 'reverse_reason' => $t->reverse_reason,
            'lines' => $t->lines->map(fn ($l) => ['id' => $l->id, 'item_id' => $l->item_id, 'code' => $l->item?->code, 'description' => $l->item?->description,
                'unit' => $l->item?->unit?->code, 'qty' => $l->qty, 'note' => $l->note])->values(),
            'can' => ['reverse' => $t->status === StockTransfer::POSTED && $user->hasPermission('inventory.transfer')],
        ]]);
    }

    private function row(StockTransfer $t): array
    {
        return ['id' => $t->id, 'number' => $t->number, 'date' => $t->transfer_date?->toDateString(), 'status' => $t->status, 'notes' => $t->notes,
            'from' => $t->fromWarehouse?->only(['id', 'code', 'name']), 'to' => $t->toWarehouse?->only(['id', 'code', 'name']),
            'created_by' => $t->creator?->name, 'created_at' => $t->created_at?->toIso8601String()];
    }

    private function ready(): void
    {
        abort_unless(StockTransfer::ready(), 503, 'Transfer Stok belum siap: migrasinya belum dijalankan.');
    }
}
