<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A Sales Order keeps where it is billed, and who asked for it at the customer (PIC) and its Terms & Condition, as text. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->string('billing_address', 255)->nullable();
            $table->string('contact_person', 150)->nullable();
            $table->text('terms_conditions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', fn (Blueprint $table) => $table->dropColumn(['billing_address', 'contact_person', 'terms_conditions']));
    }
};
