<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Integration\Integration;
use App\Models\Item;
use App\Models\PpbDraft;
use App\Services\DeliveryTracking;
use App\Services\DocumentNumberService;
use App\Services\Integration\ApiCatalog;
use App\Services\Integration\DataReader;
use App\Services\Integration\OpenApi;
use App\Services\ItemRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** /api/v1: what other systems read and create. The gateway (IntegrationGateway) already decided who may. */
class PublishedApiController extends Controller
{
    public function __construct(private DataReader $reader) {}

    /** Every GET list of ApiCatalog. */
    public function index(Request $request): JsonResponse
    {
        $spec = ApiCatalog::endpoints()[$request->route()->defaults['endpoint']];
        $f = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'updated_since' => ['sometimes', 'date'], 'date_from' => ['sometimes', 'date_format:Y-m-d'], 'date_to' => ['sometimes', 'date_format:Y-m-d'],
            'is_active' => ['sometimes', 'in:true,false,1,0'],
            'search' => ['sometimes', 'string', 'max:100'], 'kind' => ['sometimes', 'string', 'max:20'], 'status' => ['sometimes', 'string', 'max:40'],
            'number' => ['sometimes', 'string', 'max:80'], 'item_code' => ['sometimes', 'string', 'max:60'], 'warehouse_code' => ['sometimes', 'string', 'max:60'],
        ]);
        // a misspelled filter must not silently give everything
        if ($unknown = array_diff(array_keys($request->query()), array_keys($spec['params']))) {
            throw ValidationException::withMessages([reset($unknown) => 'Unknown parameter. Known: '.implode(', ', array_keys($spec['params'])).'.']);
        }
        $p = $this->reader->page($spec['entity'], $f, $this->integration($request)->access());

        return new JsonResponse(['data' => $p->items(), 'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage()]]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        $spec = ApiCatalog::endpoints()[$request->route()->defaults['endpoint']];
        $row = $this->reader->find($spec['entity'], $key, $this->integration($request)->access());
        abort_if($row === null, 404, 'Not found.');

        return new JsonResponse(['data' => $row]);
    }

    /** POST /requests: an Item Request like any other (verification and approval stay in STOCKWISE). */
    public function storeRequest(Request $request, ItemRequestService $service): JsonResponse
    {
        $data = $request->validate([
            'requester_name' => ['required', 'string', 'max:120'], 'division' => ['nullable', 'string', 'max:100'], 'contact' => ['nullable', 'string', 'max:50'],
            'needed_date' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:1500'],
        ] + self::itemRules());
        $integration = $this->integration($request);
        $made = $service->create(
            ['id' => $integration->service_user_id, 'name' => $data['requester_name'], 'contact' => $data['contact'] ?? null],
            ['divisi' => $data['division'] ?? null, 'needed_date' => $data['needed_date'],
                'note' => trim(($data['note'] ?? '')."\nAPI: {$integration->name}"),
                'lines' => array_map(fn ($l) => ['item_id' => $l['item']?->id, 'deskripsi_barang' => $l['description'], 'qty' => $l['qty'], 'satuan' => $l['unit'], 'note' => $l['note']], $this->lines($data['items']))],
        );

        return new JsonResponse(['data' => $this->reader->find('requests', $made->number, $integration->access())], 201);
    }

    /** POST /purchase-requests: a Draft Purchase Request; a purchase order always goes through the Purchase Information. */
    public function storePurchaseRequest(Request $request, DocumentNumberService $numbers): JsonResponse
    {
        $data = $request->validate([
            'requester_name' => ['nullable', 'string', 'max:120'], 'division' => ['nullable', 'string', 'max:30'],
            'needed_date' => ['nullable', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:1500'],
        ] + self::itemRules());
        $integration = $this->integration($request);
        $lines = $this->lines($data['items']);
        $draft = DB::transaction(function () use ($data, $integration, $lines, $numbers) {
            $draft = PpbDraft::create([
                'number' => $numbers->nextShort('RST'), 'status' => 'DRAFT', 'source' => 'API', 'divisi' => $data['division'] ?? null,
                'tgl_diperlukan' => $data['needed_date'] ?? null, 'peminta' => $data['requester_name'] ?? $integration->name,
                'keterangan' => trim(($data['note'] ?? '')."\nAPI: {$integration->name}"), 'created_by' => $integration->service_user_id,
            ]);
            foreach ($lines as $l) {
                $draft->lines()->create(['item_id' => $l['item']?->id, 'kode_barang' => $l['item']?->code, 'deskripsi_barang' => $l['item']?->description ?? $l['description'],
                    'qty' => $l['qty'], 'satuan' => $l['unit'], 'catatan' => $l['note'], 'basis' => mb_substr("API: {$integration->name}", 0, 255)]);
            }

            return $draft;
        });

        return new JsonResponse(['data' => ['number' => $draft->number, 'status' => $draft->status, 'needed_date' => $draft->tgl_diperlukan?->toDateString(),
            'items' => $draft->lines()->get()->values()->map(fn ($l, $i) => ['line' => $i + 1, 'item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => $l->qty, 'unit' => $l->satuan])]], 201);
    }

    /** POST /delivery-updates: where the delivery of a Sales Order is, told by the system that drives it. */
    public function storeDeliveryUpdate(Request $request, DeliveryTracking $tracking): JsonResponse
    {
        $data = $request->validate([
            'order_number' => ['required', 'string', 'max:80'], 'delivery_number' => ['required', 'string', 'max:80'], 'status' => ['required', Rule::in(DeliveryTracking::STATUSES)], 'status_label' => ['nullable', 'string', 'max:80'],
            'happened_at' => ['nullable', 'date', 'after:2020-01-01'], 'delivery_order' => ['nullable', 'string', 'max:60'], 'driver' => ['nullable', 'string', 'max:120'], 'vehicle' => ['nullable', 'string', 'max:60'],
            'received_by' => ['nullable', 'string', 'max:150'], 'note' => ['nullable', 'string', 'max:500'],
        ], ['status.in' => 'The status must be one of: '.implode(', ', DeliveryTracking::STATUSES).'.']);

        return new JsonResponse(['data' => ['order_number' => $data['order_number']] + $tracking->record($this->integration($request), $data)], 201);
    }

    /** GET /pickup-photos/{photo}: the goods of a sales order when they were ready, or when they were picked up. */
    public function pickupPhoto(Request $request, string $photo): Response
    {
        $p = DataReader::pickupPhoto($photo, $this->integration($request)->access());
        abort_unless($p && Storage::disk('local')->exists($p->path), 404, 'Not found.');

        return new Response(Storage::disk('local')->get($p->path), 200, ['Content-Type' => $p->mime ?: 'image/jpeg']);
    }

    /** GET /ping: is the key good, and what may it do. */
    public function ping(Request $request): JsonResponse
    {
        $i = $this->integration($request);

        return new JsonResponse(['data' => ['integration' => $i->name, 'scopes' => $i->scopes->pluck('scope')->sort()->values(), 'time' => now()->toIso8601String()]]);
    }

    /** GET /openapi.json: the documentation of what this key may use. */
    public function openapi(Request $request): JsonResponse
    {
        return new JsonResponse(OpenApi::document($this->integration($request)->access()));
    }

    private function integration(Request $request): Integration
    {
        return $request->attributes->get('integration');
    }

    private static function itemRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:50'], 'items.*' => ['array'],
            'items.*.item_code' => ['nullable', 'string', 'max:60'], 'items.*.description' => ['nullable', 'required_without:items.*.item_code', 'string', 'max:400'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999'], 'items.*.unit' => ['nullable', 'string', 'max:20'], 'items.*.note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return list<array{item:?Item, description:string, qty:float, unit:?string, note:?string}> */
    private function lines(array $items): array
    {
        $codes = array_filter(array_column($items, 'item_code'));
        $known = Item::with('unit:id,code')->whereIn('code', $codes)->where('is_active', true)->get()->keyBy('code');
        $out = $errors = [];
        foreach (array_values($items) as $i => $l) {
            $code = $l['item_code'] ?? null;
            $item = $code !== null ? $known->get($code) : null;
            if ($code !== null && ! $item) {
                $errors["items.{$i}.item_code"] = "Item {$code} is not an active item of STOCKWISE.";
            }
            $out[] = ['item' => $item, 'description' => $l['description'] ?? $item?->description ?? '', 'qty' => (float) $l['qty'], 'unit' => ($l['unit'] ?? null) ?: $item?->unit?->code, 'note' => $l['note'] ?? null];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }
}
