<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The warehouse each item of a Sales Order is picked up from: the one of the Product Master unless another is chosen.
 * Existing lines get their item's; a service has none. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_lines', fn (Blueprint $table) => $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete());
        DB::statement("UPDATE sales_order_lines SET warehouse_id = (SELECT i.default_warehouse_id FROM items i WHERE i.id = sales_order_lines.item_id AND COALESCE(i.product_kind, 'BARANG') <> 'JASA') WHERE item_id IS NOT NULL");
    }

    public function down(): void
    {
        Schema::table('sales_order_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('warehouse_id'));
    }
};
