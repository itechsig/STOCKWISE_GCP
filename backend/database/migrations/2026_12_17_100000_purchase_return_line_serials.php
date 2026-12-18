<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The serial numbers of the units sent back to the vendor ("A1 ; A2", one per unit in stock), written when the return is sent. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('purchase_return_lines', 'serials')) {
            Schema::table('purchase_return_lines', fn (Blueprint $table) => $table->text('serials')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('purchase_return_lines', fn (Blueprint $table) => $table->dropColumn('serials'));
    }
};
