<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RiResource;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Ri;
use App\Models\TrackingPhoto;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\DocumentNumberService;
use App\Services\Export\DocumentPrintRenderer;
use App\Services\Inventory\StockLedgerService;
use App\Services\ItemRequestFulfillmentService;
use App\Services\PurchaseOrderService;
use App\Services\PurchaseReturnService;
use App\Services\RiSerialExcel;
use App\Services\Tracking\TrackingPhotoService;
use App\Services\Tracking\UsedReturnSheets;
use App\Services\ReceiptConversion;
use App\Services\UomConverter;
use App\Support\DuplicateGuard;
use App\Support\Prices;
use App\Support\RiSerials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * RI — Accurate APINV/APITMDET mirror. Mostly read-only (rows come from Sync
 * Accurate, App\Services\Accurate\AccurateSyncService) — but store() also
 * allows creating a row manually for goods-in that never went through
 * Accurate (see Ri model docblock for the accurate_* = null convention).
 * A manual RI of a master item adds to its stock (Accurate never sees it — StockwiseNet keeps it
 * through the Accurate sync) and Request Barang waiting for goods return to Gudang.
 */
class RiController extends Controller
{
    public function __construct(private DocumentNumberService $numbers) {}

    public function index(Request $request): JsonResponse
    {
        $query = Ri::query()->with(
            'poItem:id,purchase_order_id,accurate_ppb_id',
            'poItem.purchaseOrder:id,number,date',
            'poItem.accuratePpb:id,no_ppb,tgl_ppb',
        );

        // free text, word by word: every word must be found somewhere on this
        // line — no. RI, barang, vendor, pemeriksa, no. PPB/PO, keterangan, dll
        foreach (\App\Support\LooseSearch::words($request->string('search')->value()) as $w) {
            $query->where(fn ($q) => $q->where('no_ri', 'like', "%{$w}%")
                ->orWhereLoose('kode_barang', $w)
                ->orWhereLoose('deskripsi_barang', $w)
                ->orWhere('vendor', 'like', "%{$w}%")
                ->orWhereIn('kode_barang', \App\Models\ItemAlias::itemCodes($w))
                    ->orWhere('pemeriksa', 'like', "%{$w}%")
                ->orWhere('no_surat_jalan', 'like', "%{$w}%")
                ->orWhere('no_ppb', 'like', "%{$w}%")
                ->orWhere('no_po', 'like', "%{$w}%")
                ->orWhere('no_seri', 'like', "%{$w}%")
                ->orWhere('divisi', 'like', "%{$w}%")
                ->orWhere('keterangan', 'like', "%{$w}%"));
        }

        $request->whenFilled('divisi', fn ($v) => $query->where('divisi', $v));
        // ?sumber=PO|BEKAS|MANUAL|ACCURATE
        $request->whenFilled('sumber', fn ($v) => $query->whereRaw(Ri::sourceSql().' = ?', [$v]));
        $request->whenFilled('vendor', fn ($v) => $query->where('vendor', $v));
        $request->whenFilled('date_from', fn ($v) => $query->whereDate('tgl_ri', '>=', $v));
        $request->whenFilled('date_to', fn ($v) => $query->whereDate('tgl_ri', '<=', $v));

        $query->orderByDesc('tgl_ri')->orderByDesc('id');

        $page = $query->paginate(min((int) $request->integer('per_page', 20), 100));

        return response()->json([
            'data' => RiResource::collection($page->getCollection())->resolve(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** Vendor options for the filter dropdown — distinct text values as Accurate/sync actually stored them (RI's `vendor` is a plain synced string, not every row resolves to a `vendors` master row — see Ri::vendorRecord()). */
    public function vendorOptions(): JsonResponse
    {
        $options = Ri::query()
            ->whereNotNull('vendor')
            ->where('vendor', '!=', '')
            ->distinct()
            ->orderBy('vendor')
            ->pluck('vendor');

        return response()->json(['data' => $options]);
    }

    /**
     * GET /api/ri/po-lines?search= — STOCKWISE PO lines (approved / sent / partly received) still waiting
     * for goods, for the "Dari PO" picker of a manual RI.
     */
    public function poLines(Request $request): JsonResponse
    {
        $q = PurchaseOrderItem::query()->with('purchaseOrder:id,number,vendor_id,status', 'purchaseOrder.vendor:id,name', 'vendor:id,name', 'item:id,code', 'unit:id,code')
            ->whereHas('purchaseOrder', fn ($p) => $p->whereNull('accurate_po_id')->whereIn('status', ['APPROVED', 'SENT', 'DIBELI', 'PARTIAL_RECEIVED']))
            ->whereColumn('qty_received', '<', 'qty');
        foreach (\App\Support\LooseSearch::words($request->string('search')->value()) as $s) {
            $q->where(fn ($w) => $w->where('description_raw', 'like', "%{$s}%")
                ->orWhereHas('purchaseOrder', fn ($p) => $p->where('number', 'like', "%{$s}%"))
                ->orWhereHas('item', fn ($i) => $i->where('code', 'like', "%{$s}%")));
        }

        return response()->json(['data' => $q->orderByDesc('id')->limit(30)->get()->map(fn (PurchaseOrderItem $l) => [
            'id' => $l->id, 'po_id' => $l->purchase_order_id, 'po_number' => $l->purchaseOrder->number, 'vendor' => $l->vendorName(),
            'kode_barang' => $l->item?->code, 'deskripsi' => $l->description_raw, 'satuan' => $l->unit?->code,
            'qty' => (float) $l->qty, 'received' => (float) $l->qty_received, 'remaining' => round((float) $l->qty - (float) $l->qty_received, 2),
            'unit_price' => Prices::purchase($request->user()) ? (float) $l->unit_price : null,
        ])]);
    }

    /**
     * GET /api/ri/po-orders?search= — STOCKWISE POs that can still receive goods (no. PO, vendor or one
     * of its items), each with ALL its lines (ordered / received / left), for "RI dari PO": the user
     * types how much of each line arrived (part of it is fine) and saves one RI for them.
     */
    public function poOrders(Request $request): JsonResponse
    {
        $q = PurchaseOrder::query()->with('vendor:id,name', 'items.vendor:id,name', 'items.item', 'items.item.unit', 'items.unit', 'items.approvedPpb:id,no_ppb', 'items.accuratePpb:id,no_ppb')
            ->whereNull('accurate_po_id')->whereIn('status', ['APPROVED', 'SENT', 'DIBELI', 'PARTIAL_RECEIVED'])
            ->whereHas('items', fn ($i) => $i->whereColumn('qty_received', '<', 'qty'));
        foreach (\App\Support\LooseSearch::words($request->string('search')->value()) as $w) {
            $q->where(fn ($x) => $x->where('number', 'like', "%{$w}%")
                ->orWhereHas('vendor', fn ($v) => $v->where('name', 'like', "%{$w}%"))
                ->orWhereHas('items.vendor', fn ($v) => $v->where('name', 'like', "%{$w}%"))
                ->orWhereHas('items', fn ($i) => $i->where('description_raw', 'like', "%{$w}%")->orWhereHas('item', fn ($it) => $it->where('code', 'like', "%{$w}%"))));
        }

        $active = Warehouse::where('is_active', true)->pluck('id')->flip();

        return response()->json(['data' => $q->orderByDesc('date')->orderByDesc('id')->limit(20)->get()->map(fn ($po) => [
            'id' => $po->id, 'number' => $po->number, 'date' => $po->date?->toDateString(), 'status' => $po->status,
            // one PO number may hold items of several vendors
            'vendor' => $po->items->map(fn ($l) => $l->vendor?->name ?? $po->vendor?->name)->filter()->unique()->implode(', ') ?: null,
            'lines' => $po->items->sortBy('id')->values()->map(fn ($l) => [
                'id' => $l->id, 'kode_barang' => $l->item?->code, 'deskripsi' => $l->description_raw, 'satuan' => $l->unit?->code,
                'vendor' => $l->vendor?->name ?? $po->vendor?->name,
                'no_ppb' => $l->approvedPpb?->no_ppb ?? $l->accuratePpb?->no_ppb,
                'qty' => (float) $l->qty, 'received' => (float) $l->qty_received, 'remaining' => max(0, round((float) $l->qty - (float) $l->qty_received, 2)),
                'unit_price' => Prices::purchase($request->user()) ? (float) $l->unit_price : null,
                // the item is tracked by serial number: the form ticks "Has SN" for it
                'manage_sn' => (bool) $l->item?->manage_sn,
                // where the item is kept; a receipt into another warehouse asks first
                'warehouse_id' => $l->item && $active->has($l->item->default_warehouse_id ?? 0) ? (int) $l->item->default_warehouse_id : null,
                'item_id' => $l->item_id, 'requested_base_qty' => isset($l->requested_base_qty) ? (float) $l->requested_base_qty : null,
            ] + $this->lineConversion($l)),
        ])]);
    }

    /** How this PO line becomes stock, for the form to show before saving: its fixed ratio, or that it is counted. */
    private function lineConversion(PurchaseOrderItem $l): array
    {
        $uom = app(UomConverter::class);
        $base = $l->item?->unit?->code;
        $mode = $uom->mode($l->item, $l->unit);
        // the ratio it was ordered at, once there is one
        $ratio = $mode !== UomConverter::FIXED ? null : ($l->unit_ratio ?? rescue(fn () => $uom->documentRatio($l->item, $l->unit), '1', false));

        return ['mode' => $mode, 'variable' => $mode === UomConverter::VARIABLE,
            // no ratio: the receipt is counted by hand (with a note), or the ratio is set in Master UOM first
            'unit_problem' => $mode === UomConverter::UNKNOWN ? "Belum ada rasio {$l->unit?->code} ke {$base}." : null,
            'unit_ratio' => $ratio === null ? null : (float) $ratio, 'stock_unit' => $base,
            'base_unit' => $mode === UomConverter::FIXED && UomConverter::isOne($ratio) ? null : ($l->base_unit ?? $base),
            // what the receipts before made: reference only, never the count
            'history' => $mode !== UomConverter::FIXED && $l->item && $l->unit ? collect(app(ReceiptConversion::class)->history($l->item, $l->unit))->except('trend')->all() : null,
            'warn_pct' => (float) config('stockwise.conversion_warn_pct', 25), 'warn_min_receipts' => (int) config('stockwise.conversion_warn_min_receipts', 3)];
    }

    /** GET /api/ri/conversion?code=&unit= — the same for an item and a unit typed on a manual RI; null when there is nothing to convert. */
    /** The warehouse picked on the form, active; null when none was picked. */
    private static function chosenWarehouse(mixed $id): ?int
    {
        if (blank($id)) {
            return null;
        }
        $found = Warehouse::where('is_active', true)->whereKey((int) $id)->value('id');
        if (! $found) {
            throw ValidationException::withMessages(['warehouse_id' => 'Gudang tidak ditemukan atau tidak aktif.']);
        }

        return (int) $found;
    }

    /** Where received goods go: the warehouse picked, else the item's default one (if active), else the first. */
    private static function warehouseFor(?int $chosen, ?Item $item): ?int
    {
        if ($chosen) {
            return $chosen;
        }
        if ($home = self::homeOf($item)) {
            return $home;
        }
        $id = Warehouse::where('is_active', true)->orderBy('id')->value('id') ?? Warehouse::query()->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }

    /** Where the Product Master keeps an item: an active warehouse, or null. */
    private static function homeOf(?Item $item): ?int
    {
        return $item?->default_warehouse_id && Warehouse::where('is_active', true)->whereKey($item->default_warehouse_id)->exists() ? (int) $item->default_warehouse_id : null;
    }

    /** Goods for another warehouse than the item is kept in: only when the user said so, after being asked (2027-01-02). */
    private static function askWhere(?int $chosen, ?Item $item, bool $told): void
    {
        $home = $told || ! $chosen ? null : self::homeOf($item);
        if ($home && $home !== $chosen) {
            $codes = Warehouse::whereIn('id', [$home, $chosen])->pluck('code', 'id');
            throw ValidationException::withMessages(['warehouse_id' => "{$item->description} biasanya disimpan di {$codes[$home]}, bukan {$codes[$chosen]}. Pilih dulu mau disimpan di gudang mana."]);
        }
    }

    /** @return array<string, mixed> the RI's warehouse (once the column is migrated) */
    private static function warehouseColumns(?int $warehouseId): array
    {
        if (! $warehouseId || ! \App\Support\SchemaCache::hasColumn('ri', 'warehouse_id')) {
            return [];
        }

        return ['warehouse_id' => $warehouseId, 'lokasi_gudang' => Warehouse::whereKey($warehouseId)->value('code')];
    }

    /** GET /ri/item-warehouse?code= — where an item is kept; null when it is not in the master, warehouse_id null when it has none yet. */
    public function itemWarehouse(Request $request): JsonResponse
    {
        $item = Item::where('code', trim((string) $request->validate(['code' => ['required', 'string', 'max:60']])['code']))->first();

        return response()->json(['data' => $item ? ['warehouse_id' => self::homeOf($item)] : null]);
    }

    /** GET /ri/warehouses — the active warehouses a receipt can go into */
    public function warehouses(): JsonResponse
    {
        return response()->json(['data' => Warehouse::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])]);
    }

    public function conversionOf(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:60'], 'unit' => ['required', 'string', 'max:30']]);
        $item = Item::with('unit')->where('code', trim($data['code']))->first();
        $unit = Unit::fromText($data['unit']);
        if (! $item?->unit_id || ! $unit || (int) $item->unit_id === (int) $unit->id) {
            return response()->json(['data' => null]);
        }
        $line = (new PurchaseOrderItem)->setRelation('item', $item)->setRelation('unit', $unit);

        return response()->json(['data' => $this->lineConversion($line) + ['item_id' => $item->id, 'unit' => $unit->code]]);
    }

    /** GET /api/items/{item}/conversion-history?unit=KG — what the counted receipts of an item made (reference only). */
    public function conversionHistory(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate(['unit' => ['required', 'string', 'max:15']]);
        abort_unless($unit = Unit::fromText($data['unit']), 404);

        return response()->json(['data' => app(ReceiptConversion::class)->history($item, $unit) + ['mode' => app(UomConverter::class)->mode($item, $unit)]]);
    }

    /**
     * POST /api/ri/from-po — one RI for the goods of a STOCKWISE PO that arrived: per line how much came
     * (part of what is left is fine: the PO stays Partial until the rest comes with a next RI),
     * 1–3 photos of the goods and up to 3 documents (surat jalan / invoice, photo or PDF).
     */
    public function storeFromPo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purchase_order_id' => ['required', 'integer', 'exists:purchase_orders,id'],
            'divisi' => ['required', 'in:NA,ATK,NV'],
            'no_surat_jalan' => ['nullable', 'string', 'max:60'],
            'pemeriksa' => ['nullable', 'string', 'max:150'],
            'tgl_ri' => ['nullable', 'date'],
            'keterangan' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_item_id' => ['required', 'integer', 'distinct', 'exists:purchase_order_items,id'],
            'lines.*.qty' => ['nullable', 'numeric', 'min:0'],
            // the warehouse picked for this item, after being asked
            'lines.*.warehouse_id' => ['nullable', 'integer'],
            'lines.*.no_seri' => ['nullable', 'string'],
            // one per unit received, all or none
            'lines.*.serials' => ['nullable', 'array', 'max:'.RiSerialExcel::MAX_ROWS],
            'lines.*.serials.*' => ['nullable', 'string', 'max:100'],
            // proof per item: 1 to 3 photos of each item received
            'lines.*.photos' => ['nullable', 'array', 'max:3'],
            'lines.*.photos.*' => ['required', 'string', 'max:12000000'],
            'documents' => ['nullable', 'array', 'max:3'],
            'documents.*.data' => ['required', 'string', 'max:15000000'],
            'documents.*.name' => ['nullable', 'string', 'max:150'],
            // the warehouse the goods go into (empty: each item's default warehouse, else the first one)
            'warehouse_id' => ['nullable', 'integer'],
            'allow_duplicate' => ['sometimes', 'boolean'],
            // the form's own key: sent twice, received once
            'client_key' => ['nullable', 'string', 'max:64'],
        ] + ReceiptConversion::rules('lines.*.'), [
            'lines.*.photos.max' => 'Foto bukti maksimal 3 per barang.',
            'documents.max' => 'Dokumen maksimal 3.',
        ]);
        if ($made = ReceiptConversion::already($data['client_key'] ?? null)) {
            return response()->json(['data' => new RiResource($made)], 200);
        }
        $lines = collect($data['lines'])->filter(fn ($l) => (float) ($l['qty'] ?? 0) > 0 || ! empty($l['packages']))->values();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['lines' => 'Isi jumlah yang diterima minimal untuk satu barang.']);
        }
        $po = PurchaseOrder::with('vendor:id,name')->findOrFail($data['purchase_order_id']);
        $items = PurchaseOrderItem::with('vendor:id,name', 'item', 'item.unit', 'unit', 'approvedPpb:id,no_ppb', 'accuratePpb:id,no_ppb')
            ->where('purchase_order_id', $po->id)->whereIn('id', $lines->pluck('purchase_order_item_id'))->get()->keyBy('id');
        if ($items->count() !== $lines->count()) {
            throw ValidationException::withMessages(['lines' => 'Ada barang yang bukan dari PO ini.']);
        }
        // every item received has its own proof
        foreach ($lines as $l) {
            if (empty($l['photos'])) {
                throw ValidationException::withMessages(['photos' => 'Upload minimal 1 foto bukti untuk '.$items[$l['purchase_order_item_id']]->description_raw.'.']);
            }
        }
        $allow = (bool) ($data['allow_duplicate'] ?? false);
        $user = $request->user();
        $chosen = self::chosenWarehouse($data['warehouse_id'] ?? null);

        // one PO received at a time (two admins, one delivery)
        $first = DuplicateGuard::locked('ri-po', (string) $po->id, fn () => DB::transaction(function () use ($data, $lines, $items, $po, $user, $allow, $chosen) {
            // sent again while the first one was being saved
            if ($made = ReceiptConversion::already($data['client_key'] ?? null)) {
                return $made;
            }
            $no = $this->numbers->next('RI', 'MANUAL');
            $first = null;
            $seen = [];
            foreach ($lines as $l) {
                $line = $items[$l['purchase_order_item_id']];
                // the document keeps its own unit; stock takes the item's: by the fixed ratio, or what was counted
                $c = app(ReceiptConversion::class)->resolve($line->item, $line->unit, $l, $line->description_raw, 'lines', $line->unit_ratio);
                $qty = $c['qty'];
                // one serial per unit in stock, in the item's own unit (110 PCS counted in 5 KG: 110; 1 BOX of 2 PCS: 2)
                $serials = RiSerials::clean($l['serials'] ?? null, (float) $c['stock_qty'], $line->description_raw);
                app(\App\Services\SerialStock::class)->checkReceived($line->item, $serials, $line->description_raw);
                // the same item on two lines of this RI: still one serial per unit
                $sameItem = $line->item?->code ?? mb_strtolower($line->description_raw);
                if ($twice = RiSerials::firstRepeated([...($seen[$sameItem] ?? []), ...$serials])) {
                    throw ValidationException::withMessages(['serials' => "{$line->description_raw}: nomor seri {$twice} ditulis lebih dari sekali."]);
                }
                $seen[$sameItem] = [...($seen[$sameItem] ?? []), ...$serials];
                $item = $line->item;
                $row = [
                    'divisi' => $data['divisi'], 'sumber' => 'PO', 'vendor' => $line->vendor?->name ?? $po->vendor?->name, 'no_po' => $po->number,
                    'no_ppb' => $line->approvedPpb?->no_ppb ?? $line->accuratePpb?->no_ppb, 'no_surat_jalan' => $data['no_surat_jalan'] ?? null,
                    'kode_barang' => $line->item?->code, 'deskripsi_barang' => $line->description_raw, 'kuantitas' => $qty, 'satuan' => $line->unit?->code,
                    'harga_satuan' => (float) $line->unit_price, 'no_seri' => $serials ? RiSerials::join($serials) : ($l['no_seri'] ?? null), 'pemeriksa' => $data['pemeriksa'] ?? null,
                    'tgl_ri' => $data['tgl_ri'] ?? now()->toDateString(), 'keterangan' => $data['keterangan'] ?? null,
                ];
                [$found, $hard] = DuplicateGuard::ri($row);
                DuplicateGuard::refuse($found, $allow, $hard);
                DuplicateGuard::refuse(DuplicateGuard::riSerials($row, $serials), $allow);
                app(PurchaseOrderService::class)->receive($line, $qty);
                $own = self::chosenWarehouse($l['warehouse_id'] ?? null);
                self::askWhere($chosen, $item, $own !== null);
                $warehouseId = self::warehouseFor($own ?? $chosen, $item);
                $ri = Ri::create($row + ReceiptConversion::columns($c, $first ? null : ($data['client_key'] ?? null)) + ['no_ri' => $no, 'accurate_po_item_id' => $line->id, 'created_by' => $user->id]
                    + self::warehouseColumns($item ? $warehouseId : null));
                ReceiptConversion::savePackages($ri, $c, $user->id);
                $first ??= $ri;
                // the proof of this item, on its own RI line
                foreach (array_values($l['photos']) as $i => $photo) {
                    app(TrackingPhotoService::class)->putDataUrl('ri', $ri->id, 'foto'.($i + 1), $photo, 'bukti-'.($line->item?->code ?? 'barang').'-'.($i + 1), $user->id);
                }
                if ($item && $warehouseId) {
                    app(StockLedgerService::class)->record(['type' => 'RECEIVING', 'item_id' => $item->id, 'warehouse_id' => $warehouseId,
                        'qty' => (float) $c['stock_qty'], 'reference' => $ri, 'note' => "RI {$no} · PO {$po->number}".ReceiptConversion::text($c, $line->unit), 'created_by' => $user->id]);
                }
            }
            $files = app(TrackingPhotoService::class);
            foreach (array_values($data['documents'] ?? []) as $i => $doc) {
                $files->putDataUrl('ri_doc', $first->id, 'doc'.($i + 1), $doc['data'], $doc['name'] ?? 'dokumen-ri-'.($i + 1), $user->id);
            }

            return $first;
        }));
        app(ItemRequestFulfillmentService::class)->refreshWaiting();

        return response()->json(['data' => new RiResource($first)], 201);
    }

    /**
     * GET /api/ri/used-return-lines?search= — used goods still to come back (Tracking Pengembalian Bekas,
     * "Spare Part Lain", no RI back yet), for the "Pengembalian Bekas" picker of a manual RI.
     */
    /**
     * GET /api/ri/mo-leftovers?search= — leftover material of the MOs in production waiting to come back to the
     * warehouse: the estimate of the MO (from its BoM or typed in) and what came back so far. The receipt counts
     * what really comes back.
     */
    public function moLeftovers(Request $request): JsonResponse
    {
        if (! \App\Models\MrpBom::leftoversReady()) {
            return response()->json(['data' => []]);
        }
        $gate = app(\App\Services\WarehouseGate::class);
        $q = DB::table('mrp_production_leftovers as l')->join('mrp_productions as m', 'm.id', '=', 'l.mrp_production_id')
            ->whereIn('m.status', ['IN_PROGRESS', 'TO_CLOSE']);
        foreach (\App\Support\LooseSearch::words($request->string('search')->value()) as $w) {
            $q->where(fn ($x) => $x->where('m.number', 'like', "%{$w}%")->orWhere('l.product_code', 'like', "%{$w}%")->orWhere('l.description', 'like', "%{$w}%")->orWhere('m.product_name', 'like', "%{$w}%"));
        }
        $rows = $q->orderByDesc('m.id')->orderBy('l.sort')->limit(60)
            ->get(['l.id', 'l.item_id', 'l.product_code', 'l.description', 'l.base_unit', 'l.qty', 'l.planned_qty', 'l.qty_per_unit', 'm.id as mo_id', 'm.number', 'm.product_code as mo_product', 'm.product_name']);
        $received = [];
        foreach ($rows->pluck('mo_id')->unique() as $id) {
            $received[$id] = $gate->received('MO', (int) $id);
        }

        $managed = array_flip(\App\Services\SerialStock::managedCodes($rows->pluck('product_code')));

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => $r->id, 'mo_id' => $r->mo_id, 'mo_number' => $r->number, 'mo_product' => trim("{$r->mo_product} {$r->product_name}"),
            'item_id' => $r->item_id, 'kode_barang' => $r->product_code, 'deskripsi' => $r->description, 'satuan' => $r->base_unit, 'manage_sn' => isset($managed[$r->product_code]),
            'estimate' => (float) $r->qty, 'received' => (float) ($received[$r->mo_id][(int) $r->item_id] ?? 0),
        ])->filter(fn ($r) => $r['received'] <= 0)->values()]);
    }

    public function usedReturnLines(Request $request): JsonResponse
    {
        $q = DB::table(UsedReturnSheets::OTHER.' as u')->leftJoin('npbg as n', 'n.id', '=', 'u.npbg_id')
            ->where(fn ($w) => $w->whereNull('u.ri_no')->orWhere('u.ri_no', ''))
            ->whereNotNull('u.npbg_no')->where('u.npbg_no', '!=', '');
        foreach (\App\Support\LooseSearch::words($request->string('search')->value()) as $w) {
            $q->where(fn ($x) => $x->where('u.npbg_no', 'like', "%{$w}%")->orWhere('u.description', 'like', "%{$w}%")
                ->orWhere('n.kode_barang', 'like', "%{$w}%")->orWhere('n.pelanggan', 'like', "%{$w}%")->orWhere('n.peminta', 'like', "%{$w}%"));
        }

        return response()->json(['data' => $q->orderByDesc('u.npbg_date')->orderByDesc('u.id')->limit(30)
            ->get(['u.id', 'u.npbg_no', 'u.npbg_date', 'u.description', 'u.qty', 'u.unit', 'u.item_no', 'n.kode_barang', 'n.pelanggan', 'n.peminta', 'n.divisi'])
            ->map(fn ($r) => [
                'id' => $r->id, 'npbg_no' => $r->npbg_no, 'npbg_date' => $r->npbg_date, 'deskripsi' => $r->description,
                'qty' => $r->qty !== null ? (float) $r->qty : null, 'satuan' => $r->unit, 'item_no' => $r->item_no,
                'kode_barang' => $r->kode_barang, 'pelanggan' => $r->pelanggan, 'peminta' => $r->peminta, 'divisi' => $r->divisi,
            ])]);
    }

    /**
     * POST /api/ri — manual RI, for goods-in that never went through Accurate.
     * sumber: PO (a STOCKWISE PO line), BEKAS (used goods back: its Tracking Pengembalian Bekas row gets
     * this RI and its first photo as "Foto Terima" — CLEAR; used goods do not add to the stock) or
     * MANUAL (anything else, tied to nothing).
     * Numbered distinctly ("RI/MANUAL/26/X/001") so it never collides with a
     * real Accurate invoice number; accurate_apinvoice_id/accurate_seq stay
     * null, the same "is the accurate id null?" marker used elsewhere.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'divisi' => ['required', 'in:NA,ATK,NV'],
            'vendor' => ['nullable', 'string', 'max:200'],
            'no_po' => ['nullable', 'string', 'max:60'],
            'no_surat_jalan' => ['nullable', 'string', 'max:60'],
            'kode_barang' => ['nullable', 'string', 'max:60'],
            'deskripsi_barang' => ['required', 'string', 'max:400'],
            'kuantitas' => ['required', 'numeric', 'min:0.01'],
            'satuan' => ['nullable', 'string', 'max:30'],
            'harga_satuan' => ['nullable', 'numeric', 'min:0'],
            'no_seri' => ['nullable', 'string'],
            'serials' => ['nullable', 'array', 'max:'.RiSerialExcel::MAX_ROWS],
            'serials.*' => ['nullable', 'string', 'max:100'],
            'pemeriksa' => ['nullable', 'string', 'max:150'],
            'tgl_ri' => ['nullable', 'date'],
            'keterangan' => ['nullable', 'string'],
            // goods of a STOCKWISE PO line (maybe only part of it): the PO line counts them as received
            'purchase_order_item_id' => ['nullable', 'integer', 'exists:purchase_order_items,id', 'required_if:sumber,PO'],
            'sumber' => ['nullable', 'in:'.implode(',', Ri::SOURCES)],
            // used goods back: the Tracking Pengembalian Bekas row ("Spare Part Lain")
            'used_return_row_id' => ['nullable', 'integer', 'exists:'.UsedReturnSheets::OTHER.',id', 'required_if:sumber,BEKAS'],
            // leftover material of an MO back (the quantity is what really came back, not the estimate)
            'mrp_leftover_id' => ['nullable', 'integer', 'required_if:sumber,MO'],
            // goods the vendor sent to replace a returned line (Purchase Return)
            'purchase_return_line_id' => ['nullable', 'integer'],
            // the warehouse the goods go into (empty: the item's default warehouse, else the first one)
            'warehouse_id' => ['nullable', 'integer'],
            // the user was asked and wants it there, though the item is kept in another one
            'warehouse_checked' => ['sometimes', 'boolean'],
            // the user confirmed it is not the same RI as a recent look-alike (DuplicateGuard)
            'allow_duplicate' => ['sometimes', 'boolean'],
            'client_key' => ['nullable', 'string', 'max:64'],
            // proof of the goods received: 1 to 3 photos (JPEG / PNG / WEBP data URLs)
            'photos' => ['required', 'array', 'min:1', 'max:3'],
            'photos.*' => ['required', 'string', 'max:12000000'],
        ] + ReceiptConversion::rules(''), [
            'photos.required' => 'Upload minimal 1 foto bukti penerimaan barang.',
            'photos.min' => 'Upload minimal 1 foto bukti penerimaan barang.',
            'photos.max' => 'Foto bukti maksimal 3.',
            'purchase_order_item_id.required_if' => 'Pilih barang PO yang diterima.',
            'used_return_row_id.required_if' => 'Pilih barang bekas yang dikembalikan.',
            'mrp_leftover_id.required_if' => 'Pilih sisa material MO yang dikembalikan.',
        ]);
        // leftover of an MO: its item, and the MO it is received for (still in production)
        $leftover = null;
        if (($data['sumber'] ?? null) === 'MO') {
            $leftover = \App\Models\MrpBom::leftoversReady() ? \App\Models\MrpProductionLeftover::with('production')->find($data['mrp_leftover_id']) : null;
            if (! $leftover || ! in_array($leftover->production?->status, ['IN_PROGRESS', 'TO_CLOSE'], true)) {
                throw ValidationException::withMessages(['mrp_leftover_id' => 'Sisa material ini tidak ada, atau MO-nya tidak sedang berproduksi.']);
            }
            $data['kode_barang'] = $leftover->product_code;
            $data['keterangan'] = trim((string) ($data['keterangan'] ?? '')) ?: "Sisa material {$leftover->production->number} ({$leftover->production->product_code})";
        }
        unset($data['mrp_leftover_id']);
        $returnLine = null;
        if (! empty($data['purchase_return_line_id'])) {
            $returnLine = app(PurchaseReturnService::class)->replaceable((int) $data['purchase_return_line_id'], $data['kuantitas'], $data['satuan'] ?? null);
            $data = ['sumber' => 'MANUAL', 'purchase_order_item_id' => null, 'used_return_row_id' => null, 'no_po' => null, 'kode_barang' => $returnLine->kode_barang,
                'vendor' => $returnLine->purchaseReturn->vendor, 'satuan' => $returnLine->satuan] + $data;
            $data['keterangan'] = trim((string) ($data['keterangan'] ?? '')) ?: "Pengganti retur {$returnLine->purchaseReturn->number}";
        }
        unset($data['purchase_return_line_id']);
        $chosen = self::chosenWarehouse($data['warehouse_id'] ?? null);
        $told = (bool) ($data['warehouse_checked'] ?? false);
        unset($data['warehouse_id'], $data['warehouse_checked']);
        // the warehouse does not set prices either: a PO's goods take the PO's
        if (! Prices::purchase($request->user())) {
            unset($data['harga_satuan']);
        }
        $clientKey = $data['client_key'] ?? null;
        if ($made = ReceiptConversion::already($clientKey)) {
            return response()->json(['data' => new RiResource($made)], 200);
        }
        $allowDuplicate = (bool) ($data['allow_duplicate'] ?? false);
        $count = array_intersect_key($data, array_flip(['qty_counted', 'count_manually', 'conversion_note', 'packages']));
        $data = array_diff_key($data, $count, array_flip(['allow_duplicate', 'client_key']));
        $serialsIn = $data['serials'] ?? null;
        unset($data['serials']);
        // what it makes in stock (for an item kept in a unit, the one written must be a unit of the master: never guessed as 1)
        $master = ($data['sumber'] ?? null) !== 'BEKAS' && empty($data['used_return_row_id']) && filled($data['kode_barang'] ?? null) ? Item::with('unit')->where('code', $data['kode_barang'])->first() : null;
        $poLine = ! empty($data['purchase_order_item_id']) ? PurchaseOrderItem::with('item.unit', 'unit')->find($data['purchase_order_item_id']) : null;
        $master = $poLine?->item ?? $master;
        $written = Unit::fromText($data['satuan'] ?? null);
        if ($master?->unit_id && ! $written && filled($data['satuan'] ?? null)) {
            throw ValidationException::withMessages(['satuan' => "Satuan {$data['satuan']} tidak ada di Master UOM. Pakai {$master->unit?->code}, atau tambahkan satuannya di menu UOM."]);
        }
        if ($written) {
            $data['satuan'] = $written->code; // PACK is the master's PCK
        }
        if ($poLine?->unit_id && $written && (int) $written->id !== (int) $poLine->unit_id) {
            throw ValidationException::withMessages(['satuan' => "PO ini dipesan dalam {$poLine->unit?->code}. Isi jumlah yang diterima dalam {$poLine->unit?->code}."]);
        }
        $unit = $written ?? $poLine?->unit;
        $c = app(ReceiptConversion::class)->resolve($master, $unit, ['qty' => $data['kuantitas']] + $count, $data['deskripsi_barang'], 'satuan', $poLine?->unit_ratio);
        $data['kuantitas'] = $c['qty'];
        $serials = RiSerials::clean($serialsIn, (float) $c['stock_qty'], $data['deskripsi_barang']);
        if ($serials) {
            $data['no_seri'] = RiSerials::join($serials);
        }
        $usedRowId = $data['used_return_row_id'] ?? null;
        $data['sumber'] ??= ! empty($data['purchase_order_item_id']) ? 'PO' : ($usedRowId ? 'BEKAS' : 'MANUAL');
        // one source only: a manual RI is tied to nothing
        if ($data['sumber'] === 'MO' && ! $leftover) {
            $data['sumber'] = 'MANUAL';
        }
        if ($data['sumber'] !== 'PO') {
            $data['purchase_order_item_id'] = null;
        }
        if ($data['sumber'] !== 'BEKAS') {
            $usedRowId = null;
        }
        unset($data['used_return_row_id']);
        $photos = array_values($data['photos']);
        unset($data['photos']);

        $data['tgl_ri'] ??= now()->toDateString();
        $poLineId = $data['purchase_order_item_id'] ?? null;
        unset($data['purchase_order_item_id']);

        // never the same goods received twice (two admins, one delivery): checked and saved under one lock per item
        $ri = DuplicateGuard::locked('ri', $data['kode_barang'] ?? $data['deskripsi_barang'], fn () => DB::transaction(function () use ($data, $request, $poLineId, $photos, $usedRowId, $allowDuplicate, $serials, $c, $unit, $master, $clientKey, $leftover, $returnLine, $chosen, $told) {
            if ($made = ReceiptConversion::already($clientKey)) {
                return $made;
            }
            if ($returnLine) {
                // again under a lock on the return: two receipts never replace the same goods
                app(PurchaseReturnService::class)->replaceable($returnLine->id, $data['kuantitas'], $data['satuan'] ?? null, lock: true);
                $data['purchase_return_line_id'] = $returnLine->id;
            }
            // used goods coming back carry the serial they left with
            if (! $usedRowId) {
                [$found, $hard] = DuplicateGuard::ri($data);
                DuplicateGuard::refuse($found, $allowDuplicate, $hard);
                app(\App\Services\SerialStock::class)->checkReceived($master, $serials, $data['deskripsi_barang']);
                DuplicateGuard::refuse(DuplicateGuard::riSerials($data, $serials), $allowDuplicate);
            }
            $used = null;
            if ($usedRowId) {
                $used = DB::table(UsedReturnSheets::OTHER)->where('id', $usedRowId)->lockForUpdate()->first();
                if (trim((string) $used->ri_no) !== '') {
                    throw ValidationException::withMessages(['used_return_row_id' => "Barang bekas ini sudah dikembalikan dengan RI {$used->ri_no}."]);
                }
                $data['keterangan'] = trim(($data['keterangan'] ?? '') ?: "Pengembalian bekas NPBG {$used->npbg_no}");
                $data['satuan'] ??= $used->unit;
                $data['used_return_row_id'] = $used->id;
            }
            if ($poLineId) {
                $line = PurchaseOrderItem::with('purchaseOrder.vendor:id,name', 'vendor:id,name', 'item:id,code', 'unit:id,code')->findOrFail($poLineId);
                app(PurchaseOrderService::class)->receive($line, (float) $data['kuantitas']);
                $data = array_merge($data, array_filter([
                    'no_po' => $line->purchaseOrder->number, 'vendor' => $data['vendor'] ?? $line->vendorName(),
                    'kode_barang' => $line->item?->code ?? ($data['kode_barang'] ?? null), 'satuan' => $data['satuan'] ?? $line->unit?->code,
                    'harga_satuan' => $data['harga_satuan'] ?? (float) $line->unit_price,
                ], fn ($v) => $v !== null)) + ['accurate_po_item_id' => $line->id]; // same PO-line link Accurate's RI use
            }
            // used goods do not add to the stock of the (new) item
            $item = $used === null ? $master : null;
            self::askWhere($chosen, $item, $told);
            $warehouseId = self::warehouseFor($chosen, $item);
            $ri = Ri::create($data + [
                'no_ri' => $this->numbers->next('RI', 'MANUAL'),
                'created_by' => $request->user()->id,
            ] + ReceiptConversion::columns($c, $clientKey) + self::warehouseColumns($item ? $warehouseId : null));
            ReceiptConversion::savePackages($ri, $c, $request->user()->id);
            if ($item && $warehouseId) {
                app(StockLedgerService::class)->record(['type' => 'RECEIVING', 'item_id' => $item->id, 'warehouse_id' => $warehouseId,
                    'qty' => (float) $c['stock_qty'], 'reference' => $ri, 'note' => "RI {$ri->no_ri}".ReceiptConversion::text($c, $unit), 'created_by' => $request->user()->id]);
            }
            $photoService = app(TrackingPhotoService::class);
            foreach ($photos as $i => $photo) {
                $photoService->putDataUrl('ri', $ri->id, 'foto'.($i + 1), $photo, 'bukti-ri-'.($i + 1), $request->user()->id);
            }
            if ($used) {
                // the tracking row: back with this RI, its first photo is the "Foto Terima" → CLEAR
                DB::table(UsedReturnSheets::OTHER)->where('id', $used->id)->update(['ri_no' => $ri->no_ri, 'return_item_no' => 1,
                    'in_file_name' => UsedReturnSheets::fileName($ri->no_ri, 1), 'updated_at' => now()]);
                $photoService->putDataUrl(UsedReturnSheets::PHOTO_ENTITY, $used->id, 'in', $photos[0], UsedReturnSheets::fileName($ri->no_ri, 1), $request->user()->id);
                UsedReturnSheets::recomputeOther($used->id);
            }
            if ($returnLine) {
                app(PurchaseReturnService::class)->replaced($returnLine, $request->user());
            }
            if ($leftover) {
                // the MO's Receipt; what came back is now the leftover (the estimate stays beside it as the plan)
                $mo = $leftover->production;
                app(\App\Services\Mrp\ProductionService::class)->linkReceipt($mo, $request->user(), $ri->no_ri);
                $back = app(\App\Services\WarehouseGate::class)->received('MO', $mo->id)[(int) $leftover->item_id] ?? '0';
                $leftover->update(['qty' => $back, 'updated_by' => $request->user()->id]);
                \App\Services\Mrp\MrpLog::write($mo, 'LEFTOVER_SET', $request->user(), null, null, "Sisa {$leftover->product_code} kembali lewat RI {$ri->no_ri}: ".\App\Services\Mrp\MrpQty::show($back)." {$leftover->base_unit}");
            }

            return $ri;
        }));
        app(ItemRequestFulfillmentService::class)->refreshWaiting();

        return response()->json(['data' => new RiResource($ri)], 201);
    }

    /** POST /api/ri/serials/template {name?, lines: [{key, kode?, deskripsi?, satuan?, qty, serials?}]} — one row per unit, to fill in. */
    public function serialTemplate(Request $request, RiSerialExcel $excel): Response
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.key' => ['required', 'integer'],
            'lines.*.kode' => ['nullable', 'string', 'max:60'],
            'lines.*.deskripsi' => ['nullable', 'string', 'max:400'],
            'lines.*.satuan' => ['nullable', 'string', 'max:30'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:'.RiSerialExcel::MAX_ROWS],
            'lines.*.serials' => ['nullable', 'array', 'max:'.RiSerialExcel::MAX_ROWS],
            'lines.*.serials.*' => ['nullable', 'string', 'max:100'],
        ]);
        if (array_sum(array_column($data['lines'], 'qty')) > RiSerialExcel::MAX_ROWS) {
            throw ValidationException::withMessages(['lines' => 'Maksimal '.RiSerialExcel::MAX_ROWS.' unit per file.']);
        }

        return $excel->download($data['lines'], $this->serialFile($data['name'] ?? 'RI'));
    }

    /** POST /api/ri/serials/import (file) — what an exported file holds, per line, for the form to check and show. Nothing is saved. */
    public function serialImport(Request $request, RiSerialExcel $excel): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:xlsx']], ['file.extensions' => 'Pakai file Excel .xlsx dari tombol Export.']);

        return response()->json(['data' => $excel->parse($request->file('file')->getRealPath())]);
    }

    /** GET /api/ri/{ri}/serials-export — the serial numbers recorded on every line of this RI. */
    public function serialExport(Ri $ri, RiSerialExcel $excel): Response
    {
        $lines = ($ri->no_ri ? Ri::where('no_ri', $ri->no_ri)->orderBy('id')->get() : collect([$ri]))
            ->map(fn (Ri $l) => ['key' => $l->id, 'kode' => $l->kode_barang, 'deskripsi' => $l->deskripsi_barang, 'satuan' => $l->base_satuan ?: $l->satuan, 'serials' => RiSerials::split($l->no_seri)])
            ->filter(fn ($l) => $l['serials'] !== [])->map(fn ($l) => $l + ['qty' => count($l['serials'])]);
        abort_if($lines->isEmpty(), 404, 'RI ini belum punya nomor seri.');

        return $excel->download($lines->values()->all(), $this->serialFile($ri->no_ri ?? 'RI'));
    }

    private function serialFile(string $name): string
    {
        return 'serial-'.trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '-').'.xlsx';
    }

    /**
     * GET /api/ri/{ri}/print — one printable RI document, styled after the
     * real Accurate template (Template\RI.frf). Groups every line sharing the
     * same no_ri into one item table, same as NpbgController::print().
     */
    /**
     * GET /api/ri/{ri}/print — one printable RI document, positioned to match
     * the real Accurate template (Template\RI.frf, page 210×147mm) — coordinates
     * read out of that file's binary, see NpbgController::print(). No "Pemeriksa"
     * slot exists on this particular template (only Vendor/No. RI/Tgl. RI/No.
     * Surat Jalan/Tgl. Kirim/Pengirim/FOB in the header, plus No. PPB/No. PO
     * per item line) — pemeriksa isn't printed here, same as the real form.
     */
    public function print(Request $request, Ri $ri, DocumentPrintRenderer $renderer): Response
    {
        $html = $renderer->render(...$this->printArgs($ri, $request));

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /** GET …/print-pdf — the same document as a real PDF (data only), printed from a desktop PDF reader; see DocumentPdfWriter. */
    public function printPdf(Request $request, Ri $ri, DocumentPrintRenderer $renderer): Response
    {
        $file = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($ri->no_ri ?? 'dokumen')).'.pdf';

        return response($renderer->pdf(...$this->printArgs($ri, $request)))
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="'.$file.'"');
    }

    private function printArgs(Ri $ri, Request $request): array
    {
        $lines = $ri->no_ri ? Ri::where('no_ri', $ri->no_ri)->orderBy('id')->get() : collect([$ri]);
        $first = $lines->first();
        $fmtDate = fn ($d) => $d?->format('d/m/Y');

        return [
            'pageWidthMm' => 210,
            'pageHeightMm' => 147,
            'offsetXMm' => (float) $request->input('offset_x', 0),
            'offsetYMm' => (float) $request->input('offset_y', 0),
            'autoPageSize' => $request->string('page_size', 'a4')->value() === 'auto',
            'fitA4' => $request->string('page_size', 'a4')->value() === 'a4',
            'full' => $request->string('mode', 'full')->value() !== 'data',
            'texts' => [
                ['x' => 28.6, 'y' => 6.3, 'w' => 78.3, 'text' => 'PT SURYA INTI GAS', 'size' => 9, 'bold' => true, 'static' => true],
                ['x' => 121.7, 'y' => 5.3, 'w' => 73, 'h' => 16.9, 'text' => "PENERIMAAN BARANG\n(RI)", 'size' => 9, 'bold' => true, 'align' => 'center', 'static' => true],
                ['x' => 7.4, 'y' => 24.3, 'w' => 11.6, 'text' => 'Vendor', 'bold' => true, 'static' => true],
                ['x' => 23.3, 'y' => 24.3, 'w' => 96.3, 'text' => $first->vendor],
                ['x' => 121.7, 'y' => 23.3, 'w' => 9.5, 'text' => 'No. RI', 'bold' => true, 'static' => true],
                ['x' => 121.7, 'y' => 26.5, 'w' => 37, 'text' => $first->no_ri],
                ['x' => 158.8, 'y' => 23.3, 'w' => 10.6, 'text' => 'Tgl. RI', 'bold' => true, 'static' => true],
                ['x' => 158.8, 'y' => 26.5, 'w' => 36, 'text' => $fmtDate($first->tgl_ri)],
                ['x' => 121.7, 'y' => 30.7, 'w' => 22.2, 'text' => 'No. Surat Jalan', 'bold' => true, 'static' => true],
                ['x' => 122.8, 'y' => 33.9, 'w' => 36, 'text' => $first->no_surat_jalan],
                ['x' => 158.8, 'y' => 30.7, 'w' => 14.8, 'text' => 'Tgl. Kirim', 'bold' => true, 'static' => true],
                ['x' => 158.8, 'y' => 33.9, 'w' => 36, 'text' => $fmtDate($first->shipdate)],
                ['x' => 121.7, 'y' => 38.1, 'w' => 14.8, 'text' => 'Pengirim', 'bold' => true, 'static' => true],
                ['x' => 121.7, 'y' => 42.3, 'w' => 37, 'text' => $first->pengirim],
                ['x' => 158.8, 'y' => 38.1, 'w' => 7.4, 'text' => 'FOB', 'bold' => true, 'static' => true],
                ['x' => 158.8, 'y' => 41.3, 'w' => 36, 'text' => $first->fob],
                ['x' => 6.3, 'y' => 69.3, 'w' => 101.6, 'text' => 'Keterangan:', 'bold' => true, 'static' => true],
                ['x' => 6.3, 'y' => 73.2, 'w' => 101.6, 'h' => 13, 'text' => $first->keterangan],
            ],
            'table' => [
                'y' => 47.1,
                'rowHeight' => 6.9,
                'columns' => [
                    ['x' => 5.3, 'w' => 8.5, 'header' => 'No.', 'align' => 'center'],
                    ['x' => 13.8, 'w' => 21.2, 'header' => 'Kode Barang'],
                    ['x' => 34.9, 'w' => 56.1, 'header' => 'Deskripsi Barang'],
                    ['x' => 91.0, 'w' => 9.5, 'header' => 'Kts', 'align' => 'right'],
                    ['x' => 100.5, 'w' => 12.7, 'header' => 'Satuan'],
                    ['x' => 113.2, 'w' => 33.9, 'header' => 'No. Seri'],
                    ['x' => 147.1, 'w' => 23.3, 'header' => 'No. PPB'],
                    ['x' => 170.4, 'w' => 24.3, 'header' => 'No. PO'],
                ],
            ],
            'tableRows' => $lines->values()->map(fn ($l, $i) => [
                $i + 1, $l->kode_barang, $l->deskripsi_barang, $l->kuantitas, $l->satuan, RiSerials::summary($l->no_seri), $l->no_ppb, $l->no_po,
            ])->all(),
            'signatures' => [
                'y' => 68.3,
                'lineY' => 83.1,
                'roleY' => 84.1,
                'columns' => [
                    ['x' => 110.1, 'w' => 21.2, 'action' => 'Diterima Oleh', 'role' => 'Nama:'],
                    ['x' => 131.2, 'w' => 21.2, 'action' => 'Dibuat Oleh', 'role' => 'Adm. Gudang'],
                    ['x' => 152.4, 'w' => 21.2, 'action' => 'Diperiksa Oleh', 'role' => 'Manager'],
                    ['x' => 173.6, 'w' => 21.2, 'action' => 'Disetujui Oleh', 'role' => 'Direktur'],
                ],
            ],
        ];
    }

    /** GET /api/ri/{ri}/photo/{slot} — a proof photo (foto1..3) or document (doc1..3) of a manual RI. */
    public function photo(Ri $ri, string $slot): StreamedResponse
    {
        $doc = str_starts_with($slot, 'doc');
        $p = (! $doc ? TrackingPhoto::where(['entity' => 'ri', 'entity_id' => $ri->id, 'slot' => $slot])->first() : null)
            ?? TrackingPhoto::where(['entity' => $doc ? 'ri_doc' : 'ri', 'entity_id' => $ri->fileOwnerId(), 'slot' => $slot])->first();
        abort_unless($p && Storage::disk('local')->exists($p->path), 404);

        return Storage::disk('local')->response($p->path, null, ['Content-Type' => $p->mime ?? 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    public function show(Ri $ri): RiResource
    {
        $ri->load(
            'poItem:id,purchase_order_id,accurate_ppb_id',
            'poItem.purchaseOrder:id,number,date',
            'poItem.accuratePpb:id,no_ppb,tgl_ppb',
        );

        return new RiResource($ri);
    }
}
