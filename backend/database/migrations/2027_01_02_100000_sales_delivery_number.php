<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SD, the delivery note of a Sales Order's goods: each shipment of the warehouse (one Delivery Order) gets its own
 * number, also those made before. Additive; the stock is not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_request_fulfillments', fn (Blueprint $table) => $table->string('sd_number', 40)->nullable()->unique());
        \App\Support\SchemaCache::forget();
        \App\Services\SalesDeliveryService::numberExisting();
    }

    public function down(): void
    {
        Schema::table('item_request_fulfillments', function (Blueprint $table) {
            $table->dropUnique(['sd_number']);
            $table->dropColumn('sd_number');
        });
    }
};
