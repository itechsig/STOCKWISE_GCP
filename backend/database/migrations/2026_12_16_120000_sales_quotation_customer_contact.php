<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a Sales Quotation is sent once the Direktur approved it: the customer's email and WhatsApp number. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_quotations', function (Blueprint $table) {
            $table->string('customer_email', 150)->nullable();
            $table->string('customer_whatsapp', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales_quotations', fn (Blueprint $table) => $table->dropColumn(['customer_email', 'customer_whatsapp']));
    }
};
