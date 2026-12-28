<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The status of a delivery in the DMS's own words, shown as it is written there. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_delivery_updates', fn (Blueprint $table) => $table->string('label', 80)->nullable()->after('status'));
    }

    public function down(): void
    {
        Schema::table('sales_order_delivery_updates', fn (Blueprint $table) => $table->dropColumn('label'));
    }
};
