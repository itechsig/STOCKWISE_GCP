<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SchemaCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Master Payment Terms: the choices of SQ, SO and the customer. One in use is switched off, never deleted. */
class PaymentTermController extends Controller
{
    /** Until migration 2026_12_28_100000 has run the terms are typed, as before. */
    public static function ready(): bool
    {
        return SchemaCache::hasColumn('customers', 'payment_term_id');
    }

    public function index(): JsonResponse
    {
        return response()->json(['ready' => self::ready(), 'data' => self::ready() ? DB::table('payment_terms')->orderBy('id')->get(['id', 'name', 'is_active']) : []]);
    }

    public function store(Request $request): JsonResponse
    {
        $id = DB::table('payment_terms')->insertGetId($this->input($request) + ['created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => $this->one($id)], 201);
    }

    public function update(Request $request, int $term): JsonResponse
    {
        abort_unless(self::ready() && $this->one($term), 404);
        DB::table('payment_terms')->where('id', $term)->update($this->input($request, $term) + ['updated_at' => now()]);

        return response()->json(['data' => $this->one($term)]);
    }

    private function one(int $id): ?object
    {
        return DB::table('payment_terms')->where('id', $id)->first(['id', 'name', 'is_active']);
    }

    private function input(Request $request, ?int $id = null): array
    {
        abort_unless(self::ready(), 422, 'Payment Terms cannot be saved yet: the database migration has not run.');
        $data = $request->validate(['name' => [$id ? 'sometimes' : 'required', 'string', 'max:100'], 'is_active' => ['sometimes', 'boolean']]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
            if (DB::table('payment_terms')->whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->when($id, fn ($q) => $q->where('id', '<>', $id))->exists()) {
                throw ValidationException::withMessages(['name' => 'This payment term already exists.']);
            }
        }

        return $data;
    }
}
