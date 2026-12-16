<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One customer (PT), several locations: kept under the customer in Master Customer (customers.address stays its main
 * address). A Sales Quotation keeps the billing address as text, so a later change of the master leaves it alone.
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('address', 255);
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 40)->nullable();
            $table->timestamps();
        });

        Schema::table('sales_quotations', function (Blueprint $table) {
            $table->string('billing_address', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales_quotations', fn (Blueprint $table) => $table->dropColumn('billing_address'));
        Schema::dropIfExists('customer_locations');
    }
};
