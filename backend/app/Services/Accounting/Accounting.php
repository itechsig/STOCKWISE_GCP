<?php

namespace App\Services\Accounting;

use App\Support\SchemaCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Whether Accounting can run here: its migration ran (ready) and Keuangan started the valuation of the stock
 * (valuing). Before that no stock movement gets a value and nothing changes for the warehouse.
 */
final class Accounting
{
    public const STARTED_KEY = 'valuation_started_at';

    private static ?string $started = null;

    private static bool $read = false;

    public static function ready(): bool
    {
        return SchemaCache::hasTable('acc_journal_lines') && SchemaCache::hasColumn('stock_movements', 'unit_cost') && SchemaCache::hasTable('item_costs');
    }

    public static function startedAt(): ?Carbon
    {
        if (! self::$read) {
            self::$started = self::ready() ? DB::table('acc_settings')->where('key', self::STARTED_KEY)->value('value') : null;
            self::$read = true;
        }

        return self::$started ? Carbon::parse(self::$started) : null;
    }

    public static function valuing(): bool
    {
        return self::startedAt() !== null;
    }

    public static function markStarted(Carbon $at): void
    {
        DB::table('acc_settings')->updateOrInsert(['key' => self::STARTED_KEY], ['value' => $at->toDateTimeString(), 'updated_at' => now()]);
        self::forget();
    }

    /** for the tests, and after the start */
    public static function forget(): void
    {
        self::$read = false;
        self::$started = null;
        \App\Support\Accounting\AccountRoles::forget();
        CategoryAccounts::forget();
    }
}
