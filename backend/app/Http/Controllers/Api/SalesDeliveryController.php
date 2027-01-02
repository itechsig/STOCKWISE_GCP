<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrackingPhoto;
use App\Services\ItemRequestFulfillmentService;
use App\Services\SalesDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /api/sales-deliveries — the SDs (delivery notes) of Sales Orders, see SalesDeliveryService. No prices. */
class SalesDeliveryController extends Controller
{
    public function __construct(private readonly SalesDeliveryService $service) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:OPEN,SHIPPED,DELIVERED'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        if (! SalesDeliveryService::ready()) {
            return response()->json(['data' => [], 'meta' => ['page' => 1, 'per_page' => 50, 'total' => 0, 'last_page' => 1]]);
        }

        return response()->json($this->service->page($f, min(max($request->integer('per_page', 50), 1), 100)));
    }

    public function show(int $delivery): JsonResponse
    {
        return response()->json(['data' => $this->service->find($delivery) ?? abort(404)]);
    }

    public function photo(int $delivery, string $slot): StreamedResponse
    {
        abort_unless($this->service->find($delivery), 404);
        $p = TrackingPhoto::where(['entity' => ItemRequestFulfillmentService::PHOTO_ENTITY, 'entity_id' => $delivery, 'slot' => $slot])->first();
        abort_unless($p && Storage::disk('local')->exists($p->path), 404);

        return Storage::disk('local')->response($p->path, null, ['Content-Type' => $p->mime ?? 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }
}
