<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PpnRates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Master PPN: the rates of SQ, SO and Purchase Information. One in use is switched off, never deleted. */
class PpnRateController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['ready' => PpnRates::ready(), 'data' => PpnRates::all()->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->save($request)], 201);
    }

    public function update(Request $request, int $rate): JsonResponse
    {
        abort_unless(PpnRates::ready() && DB::table('ppn_rates')->where('id', $rate)->exists(), 404);

        return response()->json(['data' => $this->save($request, $rate)]);
    }

    private function save(Request $request, ?int $id = null): object
    {
        abort_unless(PpnRates::ready(), 422, 'PPN cannot be saved yet: the database migration has not run.');
        $need = $id ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$need, 'string', 'max:50'], 'rate' => [$need, 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'is_active' => ['sometimes', 'boolean'], 'is_default' => ['sometimes', 'boolean'],
        ]);

        return DB::transaction(function () use ($data, $id) {
            // all rows locked: there is always exactly one default
            $rows = DB::table('ppn_rates')->orderBy('id')->lockForUpdate()->get();
            $others = $rows->where('id', '<>', $id);
            if (isset($data['name'])) {
                $data['name'] = trim($data['name']);
                if ($others->contains(fn ($r) => mb_strtolower($r->name) === mb_strtolower($data['name']))) {
                    throw ValidationException::withMessages(['name' => 'This name already exists.']);
                }
            }
            if (isset($data['rate']) && ($same = $others->first(fn ($r) => abs($r->rate - $data['rate']) < 0.001))) {
                throw ValidationException::withMessages(['rate' => "This rate already exists: {$same->name}."]);
            }
            $now = $rows->firstWhere('id', $id);
            $active = (bool) ($data['is_active'] ?? $now->is_active ?? true);
            $default = (bool) ($data['is_default'] ?? $now->is_default ?? false);
            if ($now?->is_default && ! $default) {
                throw ValidationException::withMessages(['is_default' => 'Make another rate the default instead.']);
            }
            if ($default && ! $active) {
                throw ValidationException::withMessages(['is_active' => 'The default rate must stay active.']);
            }
            if ($default) {
                DB::table('ppn_rates')->where('is_default', true)->update(['is_default' => false]);
            }
            $values = ['is_active' => $active, 'is_default' => $default, 'updated_at' => now()] + $data;
            if ($id) {
                DB::table('ppn_rates')->where('id', $id)->update($values);
            } else {
                $id = DB::table('ppn_rates')->insertGetId($values + ['created_at' => now()]);
            }

            return PpnRates::all()->firstWhere('id', $id);
        });
    }
}
