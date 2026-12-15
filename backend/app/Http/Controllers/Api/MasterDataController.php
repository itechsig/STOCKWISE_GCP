<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Project;
use App\Models\SerialUnit;
use App\Models\Site;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Services\MasterDataQualityService;
use App\Support\LooseSearch;
use App\Support\SchemaCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MasterDataController extends Controller
{
    /** GET /api/master-data/quality: master data that needs a person's look (read only; checks follow the user's permissions) */
    public function quality(Request $request, MasterDataQualityService $service): JsonResponse
    {
        return response()->json(['data' => $service->checks($request->user())]);
    }

    public function categories(Request $request): JsonResponse
    {
        $query = Category::query()->orderBy('path');
        $request->whenFilled('level', fn ($v) => $query->where('level', (int) $v));
        $request->whenFilled('parent_id', fn ($v) => $query->where('parent_id', $v));

        return response()->json(['data' => $query->get(['id', 'parent_id', 'name', 'level', 'path', 'is_active'])]);
    }

    public function categoryTree(): JsonResponse
    {
        $all = Category::query()->orderBy('name')->get(['id', 'parent_id', 'name', 'level', 'path']);

        $build = function ($parentId) use (&$build, $all) {
            return $all->where('parent_id', $parentId)->values()->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'level' => $c->level,
                'path' => $c->path,
                'children' => $build($c->id),
            ]);
        };

        return response()->json(['data' => $build(null)]);
    }

    public function units(): JsonResponse
    {
        return response()->json([
            'data' => Unit::orderBy('code')->get(['id', 'code', 'name', 'is_active']),
        ]);
    }

    public function sites(): JsonResponse
    {
        return response()->json([
            'data' => Site::orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function warehouses(Request $request): JsonResponse
    {
        $query = Warehouse::query()->with('site:id,code,name')->orderBy('code');
        $request->whenFilled('site_id', fn ($v) => $query->where('site_id', $v));

        return response()->json(['data' => $query->get()]);
    }

    public function warehouseLocations(Request $request): JsonResponse
    {
        $query = WarehouseLocation::query()->orderBy('code');
        $request->whenFilled('warehouse_id', fn ($v) => $query->where('warehouse_id', $v));

        return response()->json([
            'data' => $query->get(['id', 'warehouse_id', 'code', 'description', 'is_active']),
        ]);
    }

    public function customers(Request $request): JsonResponse
    {
        $query = Customer::query()->orderBy('name');
        $request->whenFilled('is_active', fn ($v) => $query->where('is_active', filter_var($v, FILTER_VALIDATE_BOOL)));
        foreach (LooseSearch::words($request->string('search')->value()) as $s) {
            $query->where('name', 'like', "%{$s}%");
        }

        $cols = ['id', 'name', 'code', 'is_active'];
        if (SchemaCache::hasColumn('customers', 'tax_no')) {
            array_push($cols, 'address', 'phone', 'email', 'tax_no');
        }

        return response()->json(['data' => $query->limit(min(2000, max(1, (int) $request->integer('limit', 100))))->get($cols)]);
    }

    public function storeCustomer(Request $request): JsonResponse
    {
        return response()->json(['data' => Customer::create($this->customerInput($request, null) + ['is_active' => true])], 201);
    }

    public function updateCustomer(Request $request, Customer $customer): JsonResponse
    {
        $customer->update($this->customerInput($request, $customer));

        return response()->json(['data' => $customer->refresh()]);
    }

    private function customerInput(Request $request, ?Customer $customer): array
    {
        return $request->validate([
            'name' => [$customer ? 'sometimes' : 'required', 'string', 'max:200', Rule::unique('customers', 'name')->ignore($customer?->id)],
            'code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'tax_no' => ['sometimes', 'nullable', 'string', 'max:40'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['name.unique' => 'Nama pelanggan ini sudah ada.']);
    }

    public function projects(Request $request): JsonResponse
    {
        $query = Project::query()->with('customer:id,name')->orderBy('name');
        $request->whenFilled('customer_id', fn ($v) => $query->where('customer_id', $v));
        foreach (LooseSearch::words($request->string('search')->value()) as $s) {
            $query->where('name', 'like', "%{$s}%");
        }

        return response()->json(['data' => $query->limit(100)->get()]);
    }

    public function assets(Request $request): JsonResponse
    {
        $query = Asset::query()->orderBy('code');
        $request->whenFilled('site_id', fn ($v) => $query->where('site_id', $v));
        foreach (LooseSearch::words($request->string('search')->value()) as $s) {
            $query->where(fn ($q) => $q->where('code', 'like', "%{$s}%")->orWhere('name', 'like', "%{$s}%"));
        }

        return response()->json(['data' => $query->limit(100)->get(['id', 'code', 'name', 'asset_type', 'brand_model', 'site_id'])]);
    }

    public function serialUnits(Request $request): JsonResponse
    {
        $query = SerialUnit::query()->orderBy('serial_no');
        $request->whenFilled('kind', fn ($v) => $query->where('kind', strtoupper((string) $v)));
        foreach (LooseSearch::words($request->string('search')->value()) as $s) {
            $query->where('serial_no', 'like', "%{$s}%");
        }

        return response()->json(['data' => $query->limit(100)->get(['id', 'serial_no', 'kind', 'item_id', 'description_raw', 'status'])]);
    }
}
