<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ItemAlias;
use App\Models\SalesInformation;
use App\Models\SalesOrder;
use App\Services\DeliveryTracking;
use App\Services\DocumentNumberService;
use App\Services\ItemRequestFulfillmentService;
use App\Services\Mrp\MrpQty;
use App\Services\SalesOrderPurchasing;
use App\Services\SalesOrderService;
use App\Services\SalesPrices;
use App\Services\Integration\DeliveryPull;
use App\Services\Integration\SalesConnections;
use App\Services\WarehouseGate;
use App\Support\LooseSearch;
use App\Support\Prices;
use App\Support\SalesRows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** /api/sales-orders — see SalesOrderService. */
class SalesOrderController extends Controller
{
    public function __construct(private readonly SalesOrderService $service)
    {
        abort_unless(SalesOrder::ready(), 503, 'Migrasi Sales Order belum dijalankan.');
    }

    public function index(Request $request): JsonResponse
    {
        $q = SalesOrder::query()->with('responsible:id,name')->withCount('lines');
        $request->whenFilled('status', fn ($v) => $q->whereIn('status', array_filter(array_map(fn ($s) => strtoupper(trim($s)), explode(',', (string) $v)))));
        $request->whenFilled('customer_id', fn ($v) => $q->where('customer_id', (int) $v));
        $request->whenFilled('from', fn ($v) => $q->whereDate('order_date', '>=', $v));
        $request->whenFilled('to', fn ($v) => $q->whereDate('order_date', '<=', $v));
        foreach (LooseSearch::words($request->string('search')->value()) as $w) {
            $q->where(fn ($x) => $x->where('number', 'like', "%{$w}%")->orWhere('customer_name', 'like', "%{$w}%")->orWhere('customer_po', 'like', "%{$w}%")->orWhere('notes', 'like', "%{$w}%")
                ->orWhereHas('responsible', fn ($u) => $u->where('name', 'like', "%{$w}%"))
                ->orWhereHas('lines', fn ($l) => $l->where(fn ($y) => $y->where('item_code', 'like', "%{$w}%")->orWhereLoose('description', $w)->orWhereIn('item_id', ItemAlias::itemIds($w)))));
        }
        $page = $q->orderByDesc('id')->paginate(min(max((int) $request->integer('per_page', 20), 1), 100));

        $tracked = app(DeliveryTracking::class)->of(collect($page->items())->pluck('id')->all());

        return response()->json([
            'data' => collect($page->items())->map(fn (SalesOrder $o) => $this->summary($o) + ['tracking' => $tracked->get($o->id)[0]['status'] ?? null, 'tracking_label' => $tracked->get($o->id)[0]['label'] ?? null,
                'tracking_info' => ($t = $tracked->get($o->id)[0] ?? null) ? ['driver' => $t['driver'], 'vehicle' => $t['vehicle'], 'at' => $t['at']] : null, 'delivery' => in_array($o->status, ['CONFIRMED', 'DONE'], true) ? $this->service->delivery($o)['state'] : null]),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(SalesOrder $order): JsonResponse
    {
        $o = $order->load('responsible:id,name', 'creator:id,name', 'customer');
        // the warehouse sees what to ship, to whom and what was shipped: no prices, terms or notes about them
        $money = Prices::sale(request()->user());
        $delivery = $this->service->delivery($o);
        $gate = app(WarehouseGate::class);
        $requests = $gate->requests(SalesOrderService::OWNER, $o->id);
        // the Delivery Orders made from those Item Requests
        $dos = DB::table('item_request_fulfillments')->whereIn('item_request_id', array_column($requests, 'id'))->whereNotNull('no_npbg')->orderBy('id')->get(['id', 'no_npbg', 'status', ...(\App\Services\SalesDeliveryService::ready() ? ['sd_number'] : [])]);
        $doIds = DB::table('npbg')->whereIn('no_npbg', $dos->pluck('no_npbg'))->groupBy('no_npbg')->selectRaw('no_npbg, MIN(id) id')->pluck('id', 'no_npbg');
        $lines = $o->rows()->with('item:id,product_kind')->get();
        // asked and shipped are known per item: an item on several lines fills them one after the other
        $left = ['requested' => $delivery['requested'], 'issued' => $delivery['issued']];
        $last = $lines->filter(fn ($l) => $l->item_id && SalesRows::isCounted($l))->groupBy('item_id')->map(fn ($g) => $g->last()->id);
        $share = function ($l, string $what) use (&$left, $last) {
            $have = $left[$what][(int) $l->item_id] ?? '0';
            if (! $l->item_id || ! SalesRows::isCounted($l)) {
                return 0;
            }
            $part = $last[$l->item_id] === $l->id || MrpQty::cmp($have, $l->base_qty) < 0 ? $have : MrpQty::dec($l->base_qty);
            $left[$what][(int) $l->item_id] = MrpQty::sub($have, $part);

            return MrpQty::num($part);
        };
        $sources = $o->price_from_si && $money ? SalesInformation::with('quotation')->whereIn('id', $lines->pluck('sales_information_id')->filter())->get()->keyBy('id') : collect();
        // what the warehouse has of each item (free = on hand − reserved): a guide, the stock leaves only at the handover
        $stock = DB::table('inventory')->whereIn('item_id', $lines->pluck('item_id')->filter())->groupBy('item_id')
            ->selectRaw('item_id, SUM(actual_qty) - SUM(COALESCE(reserved_qty, 0)) free')->pluck('free', 'item_id');
        $warehouses = SalesOrderService::warehouseReady() ? DB::table('warehouses')->whereIn('id', $lines->pluck('warehouse_id')->filter())->pluck('code', 'id') : collect();
        $sq = SalesOrderService::fromQuotationsOnly() && $o->sales_quotation_id ? \App\Models\SalesQuotation::find($o->sales_quotation_id) : null;
        $current = $sq && $o->quotation_version_id && (int) $o->quotation_version_id !== $sq->id ? \App\Models\SalesQuotation::find($o->quotation_version_id) : $sq;

        return response()->json(['data' => $this->summary($o) + [
            // the quotation it was made from (kept for ever) and the version in force; legacy = made by hand before quotations
            'quotation' => $sq ? ['id' => $sq->id, 'label' => $sq->label(), 'current_id' => $current?->id, 'current_label' => $current?->label(),
                'approved_at' => $sq->approved_at?->copy()->timezone(config('app.timezone'))->toIso8601String(), 'approved_by' => \App\Models\User::whereKey($sq->approved_by)->value('name'),
                'latest_id' => app(\App\Services\SalesQuotationService::class)->latest($sq)->id] : null,
            'legacy' => SalesOrderService::fromQuotationsOnly() && ! $o->sales_quotation_id && ! $o->price_from_si,
            // made on its own, priced from Sales Information
            'price_from_si' => (bool) $o->price_from_si,
            'review_required' => (bool) $o->review_required, 'review_note' => $o->review_note,
            'customer_id' => $o->customer_id, 'customer' => $o->customer?->only('id', 'name', 'code', 'address', 'phone', 'email', 'tax_no'),
            'delivery_address' => $o->delivery_address, 'payment_terms' => $money ? $o->payment_terms : null, 'notes' => $o->notes,
            'delivery_method' => SalesOrderService::deliveryMethodReady() ? $o->delivery_method : null, 'delivery_note' => SalesOrderService::deliveryMethodReady() ? $o->delivery_note : null,
            'billing_ready' => SalesOrderService::billingReady(), 'billing_address' => $o->billing_address, 'contact_person' => $o->contact_person, 'terms_conditions' => $money ? $o->terms_conditions : null,
            'delivery_method_ready' => SalesOrderService::deliveryMethodReady(),
            'ppn_rate' => $money ? (float) $o->ppn_rate : null, 'subtotal' => $money ? (float) $o->subtotal : null, 'ppn_amount' => $money ? (float) $o->ppn_amount : null,
            'created_by_id' => $o->created_by, 'created_by_name' => $o->creator?->name, 'created_at' => $this->iso($o->created_at),
            'close_reason' => $o->close_reason, 'cancel_reason' => $o->cancel_reason,
            'approval' => SalesOrderService::approvalInfo($o, request()->user()),
            'delivery' => $delivery['state'], 'can_request' => $o->status === 'CONFIRMED' && $delivery['open'] && ! $o->review_required,
            'line_actions' => SalesRows::ready(),
            'lines' => $lines->map(fn ($l) => SalesRows::read($l) + [
                'id' => $l->id, 'line_type' => SalesRows::isText($l) ? $l->line_type : 'ITEM', 'item_id' => $l->item_id, 'item_code' => $l->item_code, 'description' => $l->description, 'kind' => $l->non_stock ? 'TEXT' : ($l->item?->product_kind ?? 'BARANG'),
                // typed freely, not matched to the master yet (by admin gudang, in the Item Request)
                'free' => $l->item_id === null && ! $l->non_stock,
                'non_stock' => (bool) $l->non_stock,
                'available' => $l->item_id ? MrpQty::num($stock[(int) $l->item_id] ?? 0) : null,
                'warehouse_id' => $l->warehouse_id, 'warehouse' => $warehouses[$l->warehouse_id ?? 0] ?? null,
                'qty' => MrpQty::num($l->qty), 'unit' => $l->unit, 'base_qty' => MrpQty::num($l->base_qty), 'base_unit' => $l->base_unit,
                'price' => $money ? (float) $l->price : null, 'discount_pct' => $money ? (float) $l->discount_pct : null, 'line_total' => $money ? (float) $l->line_total : null, 'note' => $l->note,
                // where its price comes from; none yet = it needs a quotation first
                'price_missing' => $o->price_from_si && ! $l->sales_information_id && ! SalesRows::isText($l),
                'price_source' => $money && $l->sales_information_id ? ($sources->get($l->sales_information_id)?->sales_quotation_id ? $sources->get($l->sales_information_id)->quotation?->label() : $sources->get($l->sales_information_id)?->title) : null,
                'requested' => $share($l, 'requested'), 'issued' => $share($l, 'issued'),
            ]),
            'requests' => $requests,
            'request_log' => $this->requestLog($requests),
            // its documents (the customer's PO, a quotation …): they may carry prices, so only for who sees them
            'attachments' => $money ? $this->attachments($o) : [],
            'attachments_ready' => self::filesReady(),
            // what left the warehouse, and what the customer received
            // what was not in stock: where buying it stands
            'purchasing' => app(SalesOrderPurchasing::class)->of($o->id),
            // prepared and waiting to be handed over
            'prepared' => $dos->contains(fn ($d) => in_array($d->status, ItemRequestFulfillmentService::OPEN, true)),
            // made ready by the warehouse, waiting to be picked up
            'ready' => $this->service->readyGoods($o),
            // where the DMS says the delivery is
            'deliveries' => app(DeliveryTracking::class)->of([$o->id])->get($o->id, []),
            // the connection that reads it there; null = none is set up
            'dms' => $o->delivery_method === 'DELIVERY' && in_array($o->status, ['CONFIRMED', 'DONE'], true) ? DeliveryPull::state() : null,
            'shipments' => $this->service->shipments($o), 'can_deliver' => $o->status === 'CONFIRMED' && SalesOrderService::deliveredReady() && request()->user()->hasAnyPermission('so.process', 'item_request.handover'),
            'delivery_orders' => $dos->map(fn ($d) => ['no' => $d->no_npbg, 'id' => (int) ($doIds[$d->no_npbg] ?? 0), 'status' => $d->status])->values(),
            // the delivery notes that go to the customer with the goods, by the id of the shipment
            'sales_deliveries' => $dos->filter(fn ($d) => ($d->sd_number ?? null) !== null)->map(fn ($d) => ['id' => $d->id, 'number' => $d->sd_number])->values(),
            'activity' => DB::table('sales_order_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.sales_order_id', $o->id)->orderByDesc('e.id')
                ->get(['e.id', 'e.action', 'e.note', 'e.created_at', 'u.name as user_name'])->map(fn ($e) => ['id' => $e->id, 'action' => $e->action, 'note' => $money || $e->action !== 'UPDATED' ? $e->note : null, 'user_name' => $e->user_name, 'at' => $this->iso($e->created_at)]),
        ]]);
    }

    /** Which other systems the orders are shared with, and whether there is contact. */
    public function connections(): JsonResponse
    {
        return response()->json(['data' => SalesConnections::all()]);
    }

    /** Somebody looks at an order delivered by us: read the DMS now. */
    public function readDms(SalesOrder $order, DeliveryPull $pull): JsonResponse
    {
        if ($order->status === 'CONFIRMED' && $order->delivery_method === 'DELIVERY') {
            $pull->refresh();
        }

        return response()->json(['data' => DeliveryPull::state()]);
    }

    /** The number a new document will get if it is saved now. Only shown: it is taken when saving. */
    public function nextNumber(DocumentNumberService $numbers): JsonResponse
    {
        return response()->json(['data' => ['number' => $numbers->peekShort('SO')]]);
    }

    public function store(Request $request): JsonResponse
    {
        // it stands on its own; its prices come from Sales Information, never from what is sent here
        abort_unless(SalesOrderService::standalone(), 422, 'Sales Order belum bisa dibuat langsung: migrasi database belum dijalankan. Sementara ini dibuat dari Sales Quotation.');

        return $this->show($this->service->create($request->user(), $this->input($request), true))->setStatusCode(201);
    }

    /** GET /sales-orders/prices?customer_id= — the last price in Sales Information of everything this customer has one for. */
    public function prices(Request $request, SalesPrices $prices): JsonResponse
    {
        abort_unless(Prices::sale($request->user()), 403);
        $data = $request->validate(['customer_id' => ['required', 'integer']]);

        return response()->json(['data' => $prices->forCustomer((int) $data['customer_id'])->values()->map(fn ($p) => ['price' => (float) $p['price'], 'discount_pct' => (float) $p['discount_pct']] + $p),
            'meta' => ['ready' => SalesOrderService::standalone(), 'billing_ready' => SalesOrderService::billingReady(), 'line_actions' => SalesRows::ready()]]);
    }

    public function update(Request $request, SalesOrder $order): JsonResponse
    {
        return $this->show($this->service->update($order, $request->user(), $this->input($request)));
    }

    public function submit(Request $request, SalesOrder $order): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->show($this->service->submit($order, $request->user(), $data['note'] ?? null));
    }

    public function decide(Request $request, SalesOrder $order): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['APPROVE', 'RETURN'])], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->show($this->service->decide($order, $request->user(), $data['action'] === 'APPROVE', $data['note'] ?? null));
    }

    public function requestGoods(Request $request, SalesOrder $order): JsonResponse
    {
        $made = $this->service->requestGoods($order, $request->user());

        return response()->json(['data' => ['id' => $made->id, 'number' => $made->number]], 201);
    }

    /** POST /sales-orders/{order}/shipments/{fulfillment}/delivered — the customer received it, with the proof. */
    public function delivered(Request $request, SalesOrder $order, int $fulfillment): JsonResponse
    {
        $data = $request->validate([
            'delivered_on' => ['required', 'date'],
            'delivered_to' => ['required', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:255'],
            'photo' => ['required', 'string', 'max:12000000'],
        ], ['photo.required' => 'Unggah foto surat jalan yang sudah ditandatangani.', 'delivered_to.required' => 'Isi nama penerima.']);

        return $this->show($this->service->received($order, $fulfillment, $request->user(), $data));
    }

    /** GET /sales-orders/{order}/shipments/{fulfillment}/photo?slot=ready — the proof of receipt, or of the goods ready to ship. */
    public function deliveredPhoto(SalesOrder $order, int $fulfillment): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $slot = request()->query('slot') === 'ready' ? 'ready' : 'delivered';
        abort_unless(in_array($fulfillment, [...array_column($this->service->shipments($order), 'id'), ...array_column($this->service->readyGoods($order), 'id')], true), 404);
        $p = \App\Models\TrackingPhoto::where(['entity' => \App\Services\ItemRequestFulfillmentService::PHOTO_ENTITY, 'entity_id' => $fulfillment, 'slot' => $slot])->first();
        abort_unless($p && \Illuminate\Support\Facades\Storage::disk('local')->exists($p->path), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($p->path, null, ['Content-Type' => $p->mime ?? 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    public function close(Request $request, SalesOrder $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return $this->show($this->service->close($order, $request->user(), $data['reason'] ?? null));
    }

    public function cancel(Request $request, SalesOrder $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return $this->show($this->service->cancel($order, $request->user(), $data['reason'] ?? null));
    }

    /** GET /sales-orders/items/{item}/units — the units an item can be sold in. */
    private const FILE_MIMES = 'pdf,jpg,jpeg,png,webp,heic,doc,docx,xls,xlsx,csv,txt';

    private static function filesReady(): bool
    {
        return \App\Support\SchemaCache::hasTable('sales_order_attachments');
    }

    private function attachments(SalesOrder $o): array
    {
        if (! self::filesReady()) {
            return [];
        }

        return DB::table('sales_order_attachments as a')->leftJoin('users as u', 'u.id', '=', 'a.uploaded_by')->where('a.sales_order_id', $o->id)->orderBy('a.id')
            ->get(['a.id', 'a.original_name', 'a.mime', 'a.size', 'a.created_at', 'u.name as by'])
            ->map(fn ($a) => ['id' => $a->id, 'name' => $a->original_name, 'mime' => $a->mime, 'size' => (int) $a->size, 'by' => $a->by, 'at' => $this->iso($a->created_at)])->all();
    }

    /** POST /sales-orders/{order}/attachments (files[]) — documents of the order, until it is closed or cancelled */
    public function addAttachments(Request $request, SalesOrder $order): JsonResponse
    {
        abort_unless(self::filesReady(), 409, 'Migrasi dokumen Sales Order belum dijalankan.');
        abort_unless(Prices::sale($request->user()), 403, 'Dokumen Sales Order hanya untuk yang boleh melihat harga.');
        abort_if(in_array($order->status, ['DONE', 'CANCELLED'], true), 422, 'Sales Order ini sudah ditutup.');
        $request->validate(['files' => ['required', 'array', 'min:1', 'max:10'], 'files.*' => ['file', 'max:10240', 'mimes:'.self::FILE_MIMES]],
            ['files.*.max' => 'Ukuran tiap dokumen maksimal 10 MB.', 'files.*.mimes' => 'Dokumen harus PDF, gambar, Word, Excel, CSV, atau TXT.']);
        abort_if(DB::table('sales_order_attachments')->where('sales_order_id', $order->id)->count() + count($request->file('files')) > 30, 422, 'Paling banyak 30 dokumen per Sales Order.');
        DB::transaction(function () use ($request, $order) {
            foreach ($request->file('files') as $file) {
                $path = $file->store("sales-orders/{$order->id}", 'local');
                DB::table('sales_order_attachments')->insert(['sales_order_id' => $order->id, 'path' => $path, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime' => $file->getClientMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('sales_order_events')->insert(['sales_order_id' => $order->id, 'action' => 'FILES_ADDED', 'user_id' => $request->user()->id,
                'note' => collect($request->file('files'))->map(fn ($f) => $f->getClientOriginalName())->implode(', '), 'created_at' => now()]);
        });

        return $this->show($order->refresh());
    }

    /** GET /sales-orders/{order}/attachments/{id} — the file, for who sees the order's prices */
    public function attachment(Request $request, SalesOrder $order, int $attachment): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless(Prices::sale($request->user()), 403);
        $a = self::filesReady() ? DB::table('sales_order_attachments')->where(['id' => $attachment, 'sales_order_id' => $order->id])->first() : null;
        abort_unless($a && \Illuminate\Support\Facades\Storage::disk('local')->exists($a->path), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($a->path, $a->original_name, [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], 'attachment');
    }

    public function deleteAttachment(Request $request, SalesOrder $order, int $attachment): JsonResponse
    {
        abort_unless(Prices::sale($request->user()), 403);
        abort_if(in_array($order->status, ['DONE', 'CANCELLED'], true), 422, 'Sales Order ini sudah ditutup.');
        $a = self::filesReady() ? DB::table('sales_order_attachments')->where(['id' => $attachment, 'sales_order_id' => $order->id])->first() : null;
        abort_unless($a, 404);
        DB::transaction(function () use ($a, $order, $request) {
            DB::table('sales_order_attachments')->where('id', $a->id)->delete();
            DB::table('sales_order_events')->insert(['sales_order_id' => $order->id, 'action' => 'FILE_REMOVED', 'user_id' => $request->user()->id, 'note' => $a->original_name, 'created_at' => now()]);
        });
        \Illuminate\Support\Facades\Storage::disk('local')->delete($a->path);

        return $this->show($order->refresh());
    }

    public function units(\App\Models\Item $item, \App\Services\UomConverter $uom): JsonResponse
    {
        return response()->json(['data' => $uom->orderUnits($item)]);
    }

    private function input(Request $request): array
    {
        return $request->validate([
            'customer_id' => ['required', 'integer'],
            'customer_po' => ['nullable', 'string', 'max:60'],
            'order_date' => ['required', 'date'],
            'delivery_date' => ['nullable', 'date'],
            'delivery_address' => ['nullable', 'string', 'max:255'],
            'billing_address' => ['nullable', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:150'], // PIC: who asked for it at the customer
            'terms_conditions' => ['nullable', 'string', 'max:5000'],
            // how the goods reach the customer: always asked (the warehouse goes by it at the handover)
            'delivery_method' => [SalesOrderService::deliveryMethodReady() ? 'required' : 'nullable', Rule::in(array_keys(SalesOrderService::DELIVERY_METHODS))],
            'delivery_note' => ['nullable', 'string', 'max:150'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'ppn_rate' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            // empty = typed freely, matched by admin gudang later
            'lines.*.item_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:400'],
            ...SalesRows::rules(),
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            // picked up from; the form does not ask it (2026-12-31): the item's warehouse in the Product Master
            'lines.*.warehouse_id' => ['nullable', 'integer'],
            'lines.*.price' => ['nullable'],
            'lines.*.discount_pct' => ['nullable'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
            'lines.*.alias' => ['nullable', 'string', 'max:400'], // optional: another name of the item, kept in its master
        ], ['customer_id.required' => 'Pilih pelanggan.', 'lines.required' => 'Tambahkan minimal satu barang.']);
    }

    private function summary(SalesOrder $o): array
    {
        return [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'customer_name' => $o->customer_name, 'customer_po' => $o->customer_po,
            'order_date' => $o->order_date?->toDateString(), 'delivery_date' => $o->delivery_date?->toDateString(), 'total' => Prices::sale(request()->user()) ? (float) $o->total : null,
            'from_quotation' => (bool) $o->sales_quotation_id, 'review_required' => (bool) $o->review_required,
            'responsible_id' => $o->responsible_id, 'responsible_name' => $o->responsible?->name, 'lines_count' => $o->lines_count ?? null,
        ];
    }

    /**
     * When and by whom each step of the Item Request that counts (the running one, or the last) was done.
     *
     * @return object{verified?: array, manager?: array, director?: array, prepared?: array, ready?: array, picked_up?: array}
     */
    private function requestLog(array $requests): object
    {
        $r = collect($requests)->last(fn ($r) => ! in_array($r['status'], ['SELESAI', 'DITOLAK', 'DIBATALKAN'], true)) ?? collect($requests)->last();
        $steps = ['ADMIN VALIDASI' => 'verified', 'MANAGER APPROVE' => 'manager', 'DIREKTUR APPROVE' => 'director', 'LAPANGAN APPROVE' => 'ready', 'GUDANG FULFILL' => 'prepared', 'GUDANG CONFIRM' => 'ready', 'SERAH_TERIMA HANDOVER' => 'picked_up'];
        $out = [];
        foreach ($r ? DB::table('item_request_approvals')->where('item_request_id', $r['id'])->orderBy('id')->get(['stage', 'action', 'user_name', 'created_at']) : [] as $l) {
            // ready is when the field warehouse checked the goods, before the approvals; goods that came later are made ready after them
            if (($step = $steps["{$l->stage} {$l->action}"] ?? null) && ! ("{$l->stage} {$l->action}" === 'GUDANG CONFIRM' && isset($out['ready']))) {
                $out[$step] = ['at' => $l->created_at ? $this->iso(Carbon::parse($l->created_at)) : null, 'by' => $l->user_name];
            }
        }

        return (object) $out;
    }

    private function iso(mixed $t): ?string
    {
        return $t ? Carbon::parse($t)->timezone(config('app.timezone'))->toIso8601String() : null;
    }
}
