<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transfer Stok: goods moved from one warehouse to another (App\Services\StockTransferService), posted when it is made
 * (TRANSFER_OUT at the source, TRANSFER_IN at the destination), reversed with a reason while the goods are still there.
 * Also ri.warehouse_id: the warehouse a receipt put its goods in.
 * Permissions: inventory.view to see, inventory.transfer (already in the catalog, unused until now) to make / reverse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->id();
            $t->string('number', 40)->unique();
            $t->date('transfer_date');
            $t->foreignId('from_warehouse_id')->constrained('warehouses');
            $t->foreignId('to_warehouse_id')->constrained('warehouses');
            $t->text('notes')->nullable();
            $t->string('status', 12)->default('POSTED')->index();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reversed_at')->nullable();
            $t->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('reverse_reason', 255)->nullable();
            $t->timestamps();
        });
        Schema::create('stock_transfer_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $t->foreignId('item_id')->constrained('items');
            $t->decimal('qty', 18, 2);
            $t->string('note', 255)->nullable();
            $t->timestamps();
            $t->unique(['stock_transfer_id', 'item_id']);
        });
        if (! Schema::hasColumn('ri', 'warehouse_id')) {
            Schema::table('ri', function (Blueprint $t) {
                $t->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ri', 'warehouse_id')) {
            Schema::table('ri', function (Blueprint $t) {
                $t->dropConstrainedForeignId('warehouse_id');
            });
        }
        Schema::dropIfExists('stock_transfer_lines');
        Schema::dropIfExists('stock_transfers');
    }
};
