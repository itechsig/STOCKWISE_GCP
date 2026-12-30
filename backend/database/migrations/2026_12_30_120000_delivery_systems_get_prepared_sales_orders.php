<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A delivery system (it may report deliveries) gets a Sales Order once the warehouse has prepared the goods, not right
 * after the order was approved: the Item Request still had its approvals and the stock to go through.
 */
return new class extends Migration
{
    private const SCOPE = 'only:sales_orders.prepared';

    public function up(): void
    {
        if (! Schema::hasTable('integration_scopes')) {
            return;
        }
        foreach (DB::table('integration_scopes')->where('scope', 'deliveries.update')->distinct()->pluck('integration_id') as $id) {
            if (! DB::table('integration_scopes')->where(['integration_id' => $id, 'scope' => self::SCOPE])->exists()) {
                DB::table('integration_scopes')->insert(['integration_id' => $id, 'scope' => self::SCOPE]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('integration_scopes')) {
            DB::table('integration_scopes')->where('scope', self::SCOPE)->delete();
        }
    }
};
