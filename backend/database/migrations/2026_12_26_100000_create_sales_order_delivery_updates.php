<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the delivery system (DMS) says about the delivery of a Sales Order: one row per step, never changed. New table only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_order_delivery_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 80); // the delivery's number in the DMS
            $table->string('status', 20);
            $table->string('delivery_order', 60)->nullable(); // our NPBG, when the DMS delivers one of them
            $table->string('driver', 120)->nullable();
            $table->string('vehicle', 60)->nullable();
            $table->string('received_by', 150)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('happened_at');
            $table->timestamp('created_at')->nullable();
            $table->unique(['sales_order_id', 'number', 'status', 'happened_at'], 'so_delivery_updates_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_delivery_updates');
    }
};
