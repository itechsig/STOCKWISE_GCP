<?php

namespace App\Services\Accounting;

use App\Models\AccAccount;
use App\Models\AccJournal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes journals. Every journal balances (debit = credit) and books only to active accounts that are not
 * headers. A journal is never edited or deleted: a mistake is undone by its reversal, dated the day it is reversed.
 */
class JournalService
{
    /**
     * @param  list<array{account_id:int, debit?:float, credit?:float, item_id?:?int, dimension?:?string, memo?:?string}>  $lines
     */
    public function post(string $source, Carbon|string $date, ?string $description, array $lines, ?Model $reference = null, ?User $user = null, ?int $movementId = null): AccJournal
    {
        $lines = array_values(array_filter(array_map(fn ($l) => [
            'account_id' => (int) $l['account_id'],
            'debit' => round(max(0, (float) ($l['debit'] ?? 0)), 2),
            'credit' => round(max(0, (float) ($l['credit'] ?? 0)), 2),
            'item_id' => $l['item_id'] ?? null,
            'dimension' => isset($l['dimension']) ? mb_substr((string) $l['dimension'], 0, 120) : null,
            'memo' => isset($l['memo']) ? mb_substr((string) $l['memo'], 0, 255) : null,
        ], $lines), fn ($l) => $l['debit'] > 0 || $l['credit'] > 0));

        if (count($lines) < 2) {
            throw ValidationException::withMessages(['lines' => 'Jurnal butuh paling sedikit dua baris dengan nilai.']);
        }
        foreach ($lines as $l) {
            if ($l['debit'] > 0 && $l['credit'] > 0) {
                throw ValidationException::withMessages(['lines' => 'Satu baris diisi debit atau kredit, tidak keduanya.']);
            }
        }
        $debit = round(array_sum(array_column($lines, 'debit')), 2);
        $credit = round(array_sum(array_column($lines, 'credit')), 2);
        if (abs($debit - $credit) > 0.004) {
            throw ValidationException::withMessages(['lines' => 'Jurnal tidak seimbang: debit '.number_format($debit, 2, ',', '.').' ≠ kredit '.number_format($credit, 2, ',', '.').'.']);
        }
        $accounts = AccAccount::whereIn('id', array_unique(array_column($lines, 'account_id')))->get()->keyBy('id');
        foreach ($lines as $l) {
            $a = $accounts[$l['account_id']] ?? null;
            if (! $a || ! $a->is_active || $a->is_header) {
                throw ValidationException::withMessages(['lines' => $a ? "Akun {$a->code} {$a->name} adalah akun induk atau tidak aktif." : 'Akun tidak ditemukan.']);
            }
        }

        return DB::transaction(function () use ($source, $date, $description, $lines, $reference, $user, $movementId, $debit) {
            $journal = AccJournal::create([
                'date' => Carbon::parse($date)->toDateString(), 'source' => $source,
                'description' => $description ? mb_substr($description, 0, 255) : null,
                'reference_type' => $reference?->getMorphClass(), 'reference_id' => $reference?->getKey(),
                'stock_movement_id' => $movementId, 'total' => $debit, 'created_by' => $user?->id,
            ]);
            $journal->lines()->createMany($lines);
            $journal->forceFill(['number' => self::number($journal)])->save();

            return $journal;
        });
    }

    /** JS/2612/000123: the source's letters, the year and month of its date, its id */
    public static function number(AccJournal $j): string
    {
        return sprintf('%s/%s/%06d', AccJournal::PREFIX[$j->source] ?? 'JU', $j->date->format('ym'), $j->id);
    }

    /** The journal undone: the same lines with debit and credit swapped, dated today. */
    public function reverse(AccJournal $journal, User $user, string $reason): AccJournal
    {
        return DB::transaction(function () use ($journal, $user, $reason) {
            $journal = AccJournal::whereKey($journal->id)->lockForUpdate()->firstOrFail();
            if ($journal->reversed_by_id) {
                throw ValidationException::withMessages(['journal' => "Jurnal {$journal->number} sudah dibalik."]);
            }
            if ($journal->source === 'REVERSAL') {
                throw ValidationException::withMessages(['journal' => 'Jurnal balik tidak bisa dibalik lagi; buat jurnal umum bila perlu.']);
            }
            if ($journal->stock_movement_id || in_array($journal->source, ['STOCK', 'OPENING', 'REVALUE'], true)) {
                throw ValidationException::withMessages(['journal' => 'Jurnal dari pergerakan stok dibalik oleh dokumennya (koreksi RI, batal transfer, adjustment), bukan di sini.']);
            }
            $lines = $journal->lines->map(fn ($l) => ['account_id' => $l->account_id, 'debit' => $l->credit, 'credit' => $l->debit,
                'item_id' => $l->item_id, 'dimension' => $l->dimension, 'memo' => $l->memo])->all();
            $back = $this->post('REVERSAL', now(), "Balik {$journal->number}: {$reason}", $lines, $journal->reference, $user);
            $back->forceFill(['reversal_of_id' => $journal->id])->save();
            $journal->forceFill(['reversed_by_id' => $back->id])->save();

            return $back;
        });
    }
}
