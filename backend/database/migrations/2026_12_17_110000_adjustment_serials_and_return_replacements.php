<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * stock_adjustments.serials: the serial numbers no longer there when a count or adjustment lowered the stock
 * (or back again, on a reversal). ri.purchase_return_line_id: goods the vendor sent to replace a returned line.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stock_adjustments', 'serials')) {
            Schema::table('stock_adjustments', fn (Blueprint $table) => $table->text('serials')->nullable());
        }
        if (! Schema::hasColumn('ri', 'purchase_return_line_id')) {
            Schema::table('ri', fn (Blueprint $table) => $table->unsignedBigInteger('purchase_return_line_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        Schema::table('stock_adjustments', fn (Blueprint $table) => $table->dropColumn('serials'));
        Schema::table('ri', function (Blueprint $table) {
            $table->dropIndex(['purchase_return_line_id']);
            $table->dropColumn('purchase_return_line_id');
        });
    }
};
