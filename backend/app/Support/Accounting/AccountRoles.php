<?php

namespace App\Support\Accounting;

use App\Support\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * The accounts a stock movement is booked to, by what they are for. Inventory, cost of sales and usage expense can
 * also come from the item's category (acc_category_accounts); the rest are one account each.
 */
final class AccountRoles
{
    public const KEY = 'account_roles';

    public const INVENTORY = 'inventory';

    public const WIP = 'wip';

    public const GRIR = 'grir';

    public const OTHER_RECEIPT = 'other_receipt';

    public const COGS = 'cogs';

    public const EXPENSE = 'expense';

    public const ADJUST_GAIN = 'adjust_gain';

    public const ADJUST_LOSS = 'adjust_loss';

    public const OPENING_EQUITY = 'opening_equity';

    public const RETURN_CLAIM = 'return_claim';

    public const REVALUE = 'revalue';

    /** role => what it is for (the settings page) */
    public const LABELS = [
        self::INVENTORY => ['Persediaan', 'Akun persediaan bila kategori barang tidak punya akunnya sendiri'],
        self::WIP => ['Barang dalam proses', 'Bahan MO / Disassembly yang diserahkan, hasil dan sisa material yang kembali'],
        self::GRIR => ['Hutang belum ditagih', 'Lawan RI dari PO, sampai faktur vendor dicatat'],
        self::OTHER_RECEIPT => ['Penerimaan lain', 'Lawan RI manual tanpa PO'],
        self::COGS => ['Harga pokok penjualan', 'Barang diserahkan lewat Delivery Order penjualan'],
        self::EXPENSE => ['Beban pemakaian', 'Barang diserahkan lewat Delivery Order non penjualan'],
        self::ADJUST_GAIN => ['Selisih persediaan lebih', 'Opname / Stock Adjustment menambah stok'],
        self::ADJUST_LOSS => ['Selisih persediaan kurang', 'Opname / Stock Adjustment mengurangi stok'],
        self::OPENING_EQUITY => ['Ekuitas saldo awal', 'Lawan nilai persediaan saat valuasi dimulai'],
        self::RETURN_CLAIM => ['Klaim retur ke vendor', 'Barang retur pembelian yang sudah dikirim'],
        self::REVALUE => ['Selisih revaluasi', 'Lawan perubahan harga rata-rata yang diubah Keuangan'],
    ];

    /** @var array<string, int|null>|null */
    private static ?array $cache = null;

    /** @return array<string, int|null> */
    public static function stored(): array
    {
        if (! SchemaCache::hasTable('acc_settings')) {
            return [];
        }
        $raw = DB::table('acc_settings')->where('key', self::KEY)->value('value');

        return is_string($raw) ? (array) json_decode($raw, true) : [];
    }

    /** @return array<string, int|null> */
    public static function all(): array
    {
        return self::$cache ??= self::stored();
    }

    public static function id(string $role): ?int
    {
        $id = self::all()[$role] ?? null;

        return $id ? (int) $id : null;
    }

    /** @param  array<string, int|null>  $roles */
    public static function save(array $roles): void
    {
        $roles = array_intersect_key($roles, self::LABELS) + self::stored();
        DB::table('acc_settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($roles), 'updated_at' => now()]);
        self::$cache = null;
    }

    public static function forget(): void
    {
        self::$cache = null;
    }
}
