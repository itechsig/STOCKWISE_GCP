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
use App\Support\CustomerAddress;
use App\Support\Prices;
use App\Support\LooseSearch;
use App\Support\SchemaCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            // a customer is also found by one of its locations
            $query->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->when(Customer::locationsReady(), fn ($q) => $q
                ->orWhereHas('locations', fn ($l) => $l->where('name', 'like', "%{$s}%")->orWhere('address', 'like', "%{$s}%"))));
        }
        if (Customer::locationsReady()) {
            $query->with('locations');
        }

        $cols = ['id', 'name', 'code', 'is_active'];
        if (SchemaCache::hasColumn('customers', 'tax_no')) {
            array_push($cols, 'address', 'phone', 'email', 'tax_no');
        }
        if (CustomerAddress::ready()) {
            array_push($cols, 'contact_person', 'address_active', ...CustomerAddress::COLUMNS);
            // commercial terms: for who sells or keeps the master, not the warehouse
            if (Prices::sale($request->user()) || $request->user()?->hasAnyPermission('master.customer.manage')) {
                $cols[] = 'terms_conditions';
                if (PaymentTermController::ready()) {
                    $cols[] = 'payment_term_id';
                }
            }
        }

        return response()->json(['address_ready' => CustomerAddress::ready(), 'data' => $query->limit(min(2000, max(1, (int) $request->integer('limit', 100))))->get($cols)]);
    }

    public function storeCustomer(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->saveCustomer(new Customer(['is_active' => true]), $this->customerInput($request, null))], 201);
    }

    public function updateCustomer(Request $request, Customer $customer): JsonResponse
    {
        return response()->json(['data' => $this->saveCustomer($customer, $this->customerInput($request, $customer))]);
    }

    /** The customer with its locations; a list of locations sent replaces the old one, none sent leaves it as it is. */
    private function saveCustomer(Customer $customer, array $data): Customer
    {
        $locations = $data['locations'] ?? null;
        unset($data['locations']);
        // before its migration only the columns of then are saved; the customer's own email is an older one
        $data = CustomerAddress::fill($data) + array_intersect_key($data, ['email' => 1]);
        if (! PaymentTermController::ready()) {
            unset($data['payment_term_id']);
        }
        abort_if($locations && ! Customer::locationsReady(), 422, 'Lokasi customer belum bisa disimpan: migrasi database belum dijalankan.');

        return DB::transaction(function () use ($customer, $data, $locations) {
            $customer->fill($data)->save();
            if (! Customer::locationsReady()) {
                return $customer->refresh();
            }
            if ($locations !== null) {
                $own = $customer->locations()->get()->keyBy('id');
                $kept = [];
                foreach ($locations as $i => $l) {
                    $row = $own->get((int) ($l['id'] ?? 0)) ?? $customer->locations()->make();
                    $place = CustomerAddress::fill(array_diff_key($l, ['id' => 1] + (CustomerAddress::ready() ? [] : ['is_active' => 1])), "locations.{$i}.address");
                    $row->fill(['name' => trim($l['name']), 'address' => trim($place['address']), 'contact_person' => $l['contact_person'] ?? null, 'phone' => $l['phone'] ?? null] + $place)->save();
                    $kept[] = $row->id;
                }
                $customer->locations()->whereNotIn('id', $kept)->delete();
            }

            return $customer->refresh()->load('locations');
        });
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
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:150'],
            ...CustomerAddress::rules(),
            'is_active' => ['sometimes', 'boolean'],
            // an address switched off is no longer offered in SQ and SO
            'address_active' => ['sometimes', 'boolean'],
            'terms_conditions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'payment_term_id' => PaymentTermController::ready() ? ['sometimes', 'nullable', 'integer', Rule::exists('payment_terms', 'id')] : ['sometimes', 'nullable'],
            'locations' => ['sometimes', 'array', 'max:200'],
            'locations.*.id' => ['nullable', 'integer'],
            'locations.*.name' => ['required', 'string', 'max:150', 'distinct:ignore_case'],
            'locations.*.address' => ['nullable', 'required_without:locations.*.street', 'string', 'max:255'],
            ...CustomerAddress::rules('locations.*.'),
            'locations.*.contact_person' => ['nullable', 'string', 'max:150'],
            'locations.*.phone' => ['nullable', 'string', 'max:40'],
            'locations.*.email' => ['nullable', 'email', 'max:150'],
            'locations.*.is_active' => ['sometimes', 'boolean'],
        ], ['name.unique' => 'Nama pelanggan ini sudah ada.', 'locations.*.name.required' => 'Isi nama tiap lokasi.', 'locations.*.name.distinct' => 'Nama lokasi tidak boleh sama dalam satu customer.',
            'locations.*.address.required_without' => 'Isi alamat tiap lokasi.', 'required_with' => 'Negara, provinsi, kota dan jalan diisi semua.']);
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
