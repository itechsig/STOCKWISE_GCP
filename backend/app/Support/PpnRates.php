<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The PPN rates a document may carry: the active ones of Master PPN, and the one it already has. */
class PpnRates
{
    /** Until migration 2027_01_02_120000 has run: the fixed rates, as before. */
    public static function ready(): bool
    {
        return SchemaCache::hasColumn('ppn_rates', 'rate');
    }

    /** @return Collection<int, object{id:?int, name:string, rate:float, is_active:bool, is_default:bool}> */
    public static function all(): Collection
    {
        if (! self::ready()) {
            return collect([[0, 'Tanpa PPN'], [11, 'PPN 11%'], [12, 'PPN 12%']])
                ->map(fn ($r) => (object) ['id' => null, 'name' => $r[1], 'rate' => (float) $r[0], 'is_active' => true, 'is_default' => $r[0] === 11]);
        }

        return DB::table('ppn_rates')->orderBy('rate')->get(['id', 'name', 'rate', 'is_active', 'is_default'])
            ->map(fn ($r) => (object) ['id' => (int) $r->id, 'name' => $r->name, 'rate' => (float) $r->rate, 'is_active' => (bool) $r->is_active, 'is_default' => (bool) $r->is_default]);
    }

    public static function default(): float
    {
        return self::all()->firstWhere('is_default', true)->rate ?? 11.0;
    }

    /**
     * The rate, checked: active in the master, or the document's own one before (`$kept`), which may be switched off
     * by now. No PPN (0) is always possible.
     */
    public static function check(mixed $rate, mixed $kept = null): float
    {
        $rate = (float) $rate;
        $same = fn (mixed $other) => abs($rate - (float) $other) < 0.001;
        if ($same(0) || ($kept !== null && $same($kept))) {
            return $rate;
        }
        $active = self::all()->where('is_active', true)->where('rate', '>', 0);
        if (! $active->contains(fn ($r) => $same($r->rate))) {
            throw ValidationException::withMessages(['ppn_rate' => 'Tarif PPN ini tidak ada atau tidak aktif di Master PPN. Yang bisa dipakai: '.$active->pluck('name')->implode(', ').'.']);
        }

        return $rate;
    }
}
