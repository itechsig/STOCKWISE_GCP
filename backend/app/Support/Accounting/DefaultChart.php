<?php

namespace App\Support\Accounting;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The chart of accounts a new install starts with: a proposal (docs/accounting-flow.html), changed by Keuangan on
 * the Chart of Accounts page; the final chart comes from the company's accountant. Also the default account of each
 * role a stock movement uses (AccountRoles).
 */
final class DefaultChart
{
    /** code => [name, type, parent code or null, header] */
    public const ACCOUNTS = [
        '1000' => ['Aset', 'ASSET', null, true],
        '1100' => ['Kas & Bank', 'ASSET', '1000', true],
        '1110' => ['Kas', 'ASSET', '1100', false],
        '1120' => ['Bank', 'ASSET', '1100', false],
        '1200' => ['Piutang', 'ASSET', '1000', true],
        '1210' => ['Piutang usaha', 'ASSET', '1200', false],
        '1300' => ['Persediaan', 'ASSET', '1000', true],
        '1310' => ['Persediaan barang', 'ASSET', '1300', false],
        '1320' => ['Barang dalam proses', 'ASSET', '1300', false],
        '1330' => ['Persediaan di pihak lain', 'ASSET', '1300', false],
        '1400' => ['Aset lancar lain', 'ASSET', '1000', true],
        '1410' => ['Uang muka pembelian', 'ASSET', '1400', false],
        '1420' => ['PPN masukan', 'ASSET', '1400', false],
        '1430' => ['Klaim retur ke vendor', 'ASSET', '1400', false],
        '1500' => ['Aset tetap', 'ASSET', '1000', true],
        '1510' => ['Peralatan', 'ASSET', '1500', false],
        '1520' => ['Kendaraan', 'ASSET', '1500', false],
        '1590' => ['Akumulasi penyusutan', 'ASSET', '1500', false],
        '2000' => ['Kewajiban', 'LIABILITY', null, true],
        '2110' => ['Hutang usaha', 'LIABILITY', '2000', false],
        '2120' => ['Hutang belum ditagih (RI tanpa faktur)', 'LIABILITY', '2000', false],
        '2130' => ['PPN keluaran', 'LIABILITY', '2000', false],
        '2140' => ['Hutang PPh 23', 'LIABILITY', '2000', false],
        '2150' => ['Uang muka penjualan', 'LIABILITY', '2000', false],
        '3000' => ['Ekuitas', 'EQUITY', null, true],
        '3110' => ['Modal disetor', 'EQUITY', '3000', false],
        '3120' => ['Laba ditahan', 'EQUITY', '3000', false],
        '3190' => ['Ekuitas saldo awal', 'EQUITY', '3000', false],
        '4000' => ['Pendapatan', 'INCOME', null, true],
        '4110' => ['Penjualan', 'INCOME', '4000', false],
        '4120' => ['Pendapatan jasa', 'INCOME', '4000', false],
        '4910' => ['Pendapatan selisih persediaan', 'INCOME', '4000', false],
        '4920' => ['Pendapatan lain-lain', 'INCOME', '4000', false],
        '5000' => ['Harga pokok', 'COGS', null, true],
        '5110' => ['Harga pokok penjualan', 'COGS', '5000', false],
        '6000' => ['Beban', 'EXPENSE', null, true],
        '6110' => ['Beban pemakaian barang', 'EXPENSE', '6000', false],
        '6120' => ['Beban suku cadang & perbaikan', 'EXPENSE', '6000', false],
        '6130' => ['Beban perlengkapan kantor', 'EXPENSE', '6000', false],
        '6910' => ['Beban selisih persediaan', 'EXPENSE', '6000', false],
        '6920' => ['Beban lain-lain', 'EXPENSE', '6000', false],
    ];

    /** role => default account code */
    public const ROLES = [
        AccountRoles::INVENTORY => '1310',
        AccountRoles::WIP => '1320',
        AccountRoles::GRIR => '2120',
        AccountRoles::OTHER_RECEIPT => '4920',
        AccountRoles::COGS => '5110',
        AccountRoles::EXPENSE => '6110',
        AccountRoles::ADJUST_GAIN => '4910',
        AccountRoles::ADJUST_LOSS => '6910',
        AccountRoles::OPENING_EQUITY => '3190',
        AccountRoles::RETURN_CLAIM => '1430',
        AccountRoles::REVALUE => '3190',
    ];

    /** Writes what is missing: a chart already there is left as it is. */
    public static function install(): void
    {
        if (! Schema::hasTable('acc_accounts')) {
            return;
        }
        if (DB::table('acc_accounts')->doesntExist()) {
            $ids = [];
            foreach (self::ACCOUNTS as $code => [$name, $type, $parent, $header]) {
                $ids[$code] = DB::table('acc_accounts')->insertGetId([
                    'code' => (string) $code, 'name' => $name, 'type' => $type, 'parent_id' => $parent ? $ids[$parent] : null,
                    'is_header' => $header, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $roles = AccountRoles::stored();
        foreach (self::ROLES as $role => $code) {
            if (empty($roles[$role])) {
                $roles[$role] = DB::table('acc_accounts')->where('code', $code)->value('id');
            }
        }
        DB::table('acc_settings')->updateOrInsert(['key' => AccountRoles::KEY], ['value' => json_encode($roles), 'updated_at' => now()]);
    }
}
