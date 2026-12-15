<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Workshop;
use App\Support\LooseSearch;
use App\Support\SchemaCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Master Workshop (bengkel): our own workshops and outside ones. Used by Sales Quotation (Workshop) and
 * the maintenance tracking. One that is in use is deactivated, never deleted, so its documents keep it.
 * The site is free text (column `site`); until that migration runs the old site_id's name is shown read-only.
 */
class WorkshopController extends Controller
{
    /** table => column that points at a workshop */
    private const USED_BY = ['sales_quotations' => 'workshop_id', 'maintenance_order_subs' => 'workshop_id'];

    public function index(Request $request): JsonResponse
    {
        $query = Workshop::query()->leftJoin('sites', 'sites.id', '=', 'workshops.site_id')->orderBy('workshops.name');
        foreach (LooseSearch::words($request->string('search')->value()) as $w) {
            $query->where('workshops.name', 'like', "%{$w}%");
        }
        $request->whenFilled('is_active', fn ($v) => $query->where('workshops.is_active', filter_var($v, FILTER_VALIDATE_BOOL)));
        $request->whenFilled('is_internal', fn ($v) => $query->where('workshops.is_internal', filter_var($v, FILTER_VALIDATE_BOOL)));

        $site = $this->hasSiteText() ? 'workshops.site' : 'sites.name';
        $rows = $query->get(['workshops.id', 'workshops.name', 'workshops.is_internal', 'workshops.is_active', "{$site} as site"]);
        $used = $this->usage($rows->pluck('id')->all());

        return response()->json([
            'data' => $rows->map(fn ($w) => [
                'id' => $w->id, 'name' => $w->name, 'is_internal' => (bool) $w->is_internal,
                'site' => $w->site, 'is_active' => (bool) $w->is_active, 'used' => $used[$w->id] ?? 0,
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $workshop = Workshop::create($data + ['is_active' => true]);

        return response()->json(['data' => $workshop], 201);
    }

    public function update(Request $request, Workshop $workshop): JsonResponse
    {
        $workshop->update($this->validated($request, $workshop));

        return response()->json(['data' => $workshop]);
    }

    public function destroy(Workshop $workshop): JsonResponse
    {
        if (($this->usage([$workshop->id])[$workshop->id] ?? 0) > 0) {
            return response()->json(['message' => "Workshop {$workshop->name} sudah dipakai di dokumen, jadi tidak bisa dihapus. Nonaktifkan saja."], 409);
        }
        $workshop->delete();

        return response()->json(['message' => 'Workshop dihapus.']);
    }

    private function validated(Request $request, ?Workshop $workshop = null): array
    {
        $req = $workshop ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:150', Rule::unique('workshops', 'name')->ignore($workshop?->id)],
            'is_internal' => ['sometimes', 'boolean'],
            'site' => ['sometimes', 'nullable', 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'name.unique' => 'Nama workshop sudah ada.',
        ]);
        foreach (['name', 'site'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim(preg_replace('/\s+/', ' ', $data[$field])) ?: null;
            }
        }
        if (! $this->hasSiteText()) {
            unset($data['site']);
        }

        return $data;
    }

    private function hasSiteText(): bool
    {
        return SchemaCache::hasColumn('workshops', 'site');
    }

    /** @return array<int, int> workshop id => number of documents that use it */
    private function usage(array $ids): array
    {
        $count = [];
        if (! $ids) {
            return $count;
        }
        foreach (self::USED_BY as $table => $column) {
            if (! SchemaCache::hasColumn($table, $column)) {
                continue;
            }
            foreach (DB::table($table)->whereIn($column, $ids)->groupBy($column)->selectRaw("{$column} as id, count(*) as n")->get() as $r) {
                $count[$r->id] = ($count[$r->id] ?? 0) + (int) $r->n;
            }
        }

        return $count;
    }
}
