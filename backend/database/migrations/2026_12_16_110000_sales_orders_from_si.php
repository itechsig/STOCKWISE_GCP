<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Sales Order stands on its own: made from a customer's request, each price taken from Sales Information (the row it
 * came from is kept on the line). Orders made before this, by hand or from a quotation, stay as they are. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->boolean('price_from_si')->default(false);
        });
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->foreignId('sales_information_id')->nullable()->constrained('sales_informations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_order_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('sales_information_id'));
        Schema::table('sales_orders', fn (Blueprint $table) => $table->dropColumn('price_from_si'));
    }
};
