<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Item;
use App\Models\Role;
use App\Models\Site;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * The Playwright (frontend/e2e) data set: the accounts of UserSeeder plus a small, fixed master
 * (one warehouse, a category, five items with stock, a vendor) instead of the company Excel files.
 *
 * It runs only on a database whose name ends in _test or _e2e, never on the live `stockwise`:
 * frontend/e2e/global-setup.ts runs `migrate:fresh --seed --seeder=E2eSeeder` before every e2e run.
 */
class E2eSeeder extends Seeder
{
    /** The account that proves the e2e server reads the e2e database (it is not in the live one). */
    public const MARKER_USER = 'e2e.keuangan';

    public const ITEMS = [
        ['code' => 'E2E.0001', 'description' => 'BAUT E2E M10 X 30', 'unit' => 'PCS', 'qty' => 120],
        ['code' => 'E2E.0002', 'description' => 'MUR E2E M10', 'unit' => 'PCS', 'qty' => 300],
        ['code' => 'E2E.0003', 'description' => 'KABEL E2E NYM 3X2.5', 'unit' => 'MTR', 'qty' => 50],
        ['code' => 'E2E.0004', 'description' => 'OLI E2E MESIN 10W-40', 'unit' => 'LTR', 'qty' => 24],
        ['code' => 'E2E.0005', 'description' => 'SARUNG TANGAN E2E', 'unit' => 'PCS', 'qty' => 0],
    ];

    public function run(): void
    {
        ProductionGuard::refuse(static::class);

        $database = (string) DB::connection()->getDatabaseName();
        if (! preg_match('/_(test|e2e)$/', $database)) {
            throw new RuntimeException("E2eSeeder ditolak: database \"{$database}\" bukan database uji (nama harus berakhiran _test atau _e2e).");
        }

        $this->call([SiteSeeder::class, RbacSeeder::class, UserSeeder::class]);
        Artisan::call('stockwise:seed-uom');

        User::updateOrCreate(['username' => self::MARKER_USER], [
            'name' => 'E2E Keuangan', 'email' => 'e2e.keuangan@example.test',
            'password' => Hash::make(UserSeeder::PASSWORD), 'is_active' => true,
            'site_id' => Site::where('code', 'SIG-SDA')->value('id'),
        ])->roles()->sync([Role::where('slug', 'keuangan')->value('id')]);

        $site = Site::where('code', 'SIG-SDA')->firstOrFail();
        $warehouse = Warehouse::updateOrCreate(['code' => 'E2E-GU'], ['site_id' => $site->id, 'name' => 'Gudang E2E', 'is_active' => true]);
        Warehouse::updateOrCreate(['code' => 'E2E-G2'], ['site_id' => $site->id, 'name' => 'Gudang E2E 2', 'is_active' => true]);
        $parent = Category::updateOrCreate(['path' => 'E2E'], ['name' => 'E2E', 'level' => 1, 'parent_id' => null, 'is_active' => true]);
        $category = Category::updateOrCreate(['path' => 'E2E > Sparepart'], ['name' => 'Sparepart', 'level' => 2, 'parent_id' => $parent->id, 'is_active' => true]);
        Vendor::updateOrCreate(['name' => 'PT E2E Supplier'], ['code' => 'E2E-V1', 'is_active' => true, 'source' => 'e2e']);

        $ledger = app(StockLedgerService::class);
        foreach (self::ITEMS as $row) {
            $item = Item::updateOrCreate(['code' => $row['code']], [
                'description' => $row['description'],
                'description_normalized' => $row['description'],
                'category_id' => $category->id,
                'unit_id' => Unit::where('code', $row['unit'])->value('id') ?? Unit::where('code', 'PCS')->value('id'),
                'item_type' => 'CONSUMABLE', 'needs_blueprint' => false, 'manage_sn' => false,
                'lead_time_days' => 7, 'default_warehouse_id' => $warehouse->id, 'is_active' => true, 'source' => 'e2e',
            ]);
            if ($row['qty'] > 0) {
                $ledger->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'qty' => $row['qty'], 'note' => 'E2E stok awal']);
            }
        }
    }
}
