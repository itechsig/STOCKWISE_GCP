<?php

use App\Support\Accounting\DefaultChart;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting, step 1 (docs/accounting-flow.html): the chart of accounts, the accounts of each item category, the
 * value of the stock (moving average per item) on every stock movement, and the journals the movements write.
 * Valuation starts only when Keuangan starts it (opening values); until then nothing changes for the warehouse.
 * Permissions accounting.view / accounting.setup / accounting.journal and the role Keuangan.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'accounting.view' => 'Accounting: lihat bagan akun, jurnal, persediaan bernilai & laporan',
        'accounting.setup' => 'Accounting: kelola bagan akun, akun per kategori, saldo awal & revaluasi persediaan',
        'accounting.journal' => 'Accounting: buat jurnal umum & jurnal balik',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('acc_accounts')) {
            Schema::create('acc_accounts', function (Blueprint $t) {
                $t->id();
                $t->string('code', 20)->unique();
                $t->string('name', 150);
                $t->string('type', 12)->index(); // ASSET / LIABILITY / EQUITY / INCOME / COGS / EXPENSE
                $t->foreignId('parent_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
                $t->boolean('is_header')->default(false); // a group: no journal line is written to it
                $t->boolean('is_active')->default(true);
                $t->string('description', 255)->nullable();
                $t->timestamps();
            });
        }

        // the accounts a stock movement uses by its role (inventory, grir, cogs, …), and the start of valuation
        if (! Schema::hasTable('acc_settings')) {
            Schema::create('acc_settings', function (Blueprint $t) {
                $t->string('key', 40)->primary();
                $t->text('value')->nullable();
                $t->timestamp('updated_at')->nullable();
            });
        }

        // the accounts of an item category; a category without its own takes its parent's, then the defaults
        if (! Schema::hasTable('acc_category_accounts')) {
            Schema::create('acc_category_accounts', function (Blueprint $t) {
                $t->id();
                $t->foreignId('category_id')->unique()->constrained('categories')->cascadeOnDelete();
                $t->foreignId('inventory_account_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
                $t->foreignId('expense_account_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
                $t->foreignId('cogs_account_id')->nullable()->constrained('acc_accounts')->nullOnDelete();
                $t->timestamps();
            });
        }

        // the moving average of an item over every warehouse: qty and value move with each valued movement
        if (! Schema::hasTable('item_costs')) {
            Schema::create('item_costs', function (Blueprint $t) {
                $t->foreignId('item_id')->primary()->constrained()->cascadeOnDelete();
                $t->decimal('qty', 16, 2)->default(0);
                $t->decimal('value', 20, 2)->default(0);
                $t->decimal('avg_cost', 20, 4)->default(0);
                $t->string('opening_source', 10)->nullable(); // PO / PI / MANUAL / NONE
                $t->timestamp('updated_at')->nullable();
            });
        }

        if (! Schema::hasColumn('stock_movements', 'unit_cost')) {
            Schema::table('stock_movements', function (Blueprint $t) {
                $t->decimal('unit_cost', 20, 4)->nullable();
                $t->decimal('value', 20, 2)->nullable(); // signed: + into stock, − out of it
            });
        }

        if (! Schema::hasTable('acc_journals')) {
            Schema::create('acc_journals', function (Blueprint $t) {
                $t->id();
                $t->string('number', 30)->nullable()->unique();
                $t->date('date')->index();
                $t->string('source', 12)->index(); // STOCK / OPENING / REVALUE / MANUAL / REVERSAL
                $t->string('description', 255)->nullable();
                $t->nullableMorphs('reference'); // the document: RI, NPBG, opname, adjustment, transfer, …
                $t->foreignId('stock_movement_id')->nullable()->unique()->constrained('stock_movements')->nullOnDelete();
                $t->decimal('total', 20, 2)->default(0);
                $t->foreignId('reversal_of_id')->nullable()->constrained('acc_journals')->nullOnDelete();
                $t->foreignId('reversed_by_id')->nullable()->constrained('acc_journals')->nullOnDelete();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('acc_journal_lines')) {
            Schema::create('acc_journal_lines', function (Blueprint $t) {
                $t->id();
                $t->foreignId('journal_id')->constrained('acc_journals')->cascadeOnDelete();
                $t->foreignId('account_id')->constrained('acc_accounts');
                $t->decimal('debit', 20, 2)->default(0);
                $t->decimal('credit', 20, 2)->default(0);
                $t->foreignId('item_id')->nullable()->constrained()->nullOnDelete();
                $t->string('dimension', 120)->nullable(); // divisi / proyek / customer of the movement
                $t->string('memo', 255)->nullable();
                $t->index(['account_id', 'journal_id']);
            });
        }

        DefaultChart::install();
        $this->grant();
    }

    private function grant(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $ids = [];
        foreach (self::PERMISSIONS as $slug => $name) {
            $ids[$slug] = DB::table('permissions')->where('slug', $slug)->value('id')
                ?? DB::table('permissions')->insertGetId(['slug' => $slug, 'name' => $name, 'group' => 'accounting', 'created_at' => now(), 'updated_at' => now()]);
        }
        $roleId = DB::table('roles')->where('slug', 'keuangan')->value('id') ?? DB::table('roles')->insertGetId([
            'slug' => 'keuangan', 'name' => 'Keuangan', 'is_system' => true,
            'description' => "Bagan akun & akun per kategori barang\nSaldo awal & nilai persediaan\nJurnal otomatis, jurnal umum & laporan",
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $grants = [
            'super_admin' => array_keys(self::PERMISSIONS),
            'keuangan' => array_keys(self::PERMISSIONS),
            'direktur' => ['accounting.view'],
        ];
        foreach ($grants as $role => $slugs) {
            foreach (DB::table('roles')->where('slug', $role)->pluck('id') as $rid) {
                foreach ($slugs as $slug) {
                    if (! DB::table('permission_role')->where(['role_id' => $rid, 'permission_id' => $ids[$slug]])->exists()) {
                        DB::table('permission_role')->insert(['role_id' => $rid, 'permission_id' => $ids[$slug]]);
                    }
                }
            }
        }
        // the role's basics, as the other roles have them
        foreach (['profile.view_own', 'profile.update_own', 'notification.view_own', 'important_request.access', 'item.view', 'inventory.view', 'stock_movement.view', 'po.view', 'ri.view', 'so.view', 'export.excel', 'export.csv', 'export.pdf'] as $slug) {
            $pid = DB::table('permissions')->where('slug', $slug)->value('id');
            if ($pid && ! DB::table('permission_role')->where(['role_id' => $roleId, 'permission_id' => $pid])->exists()) {
                DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $pid]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('acc_journal_lines');
        Schema::dropIfExists('acc_journals');
        if (Schema::hasColumn('stock_movements', 'unit_cost')) {
            Schema::table('stock_movements', fn (Blueprint $t) => $t->dropColumn(['unit_cost', 'value']));
        }
        Schema::dropIfExists('item_costs');
        Schema::dropIfExists('acc_category_accounts');
        Schema::dropIfExists('acc_settings');
        Schema::dropIfExists('acc_accounts');
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id');
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
            $role = DB::table('roles')->where('slug', 'keuangan')->value('id');
            if ($role && ! DB::table('role_user')->where('role_id', $role)->exists()) {
                DB::table('permission_role')->where('role_id', $role)->delete();
                DB::table('roles')->where('id', $role)->delete();
            }
        }
    }
};
