<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The transaction date of Item Requests, Manufacturing Orders and Disassembly Orders. The documents there are
 * already get the day they were entered. Additive only.
 */
return new class extends Migration
{
    private const DATES = ['item_requests' => 'request_date', 'mrp_productions' => 'order_date', 'disassembly_orders' => 'order_date'];

    public function up(): void
    {
        foreach (self::DATES as $table => $column) {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->date($column)->nullable()->index());
            }
            // created_at is UTC, the date is Jakarta's
            DB::statement("UPDATE {$table} SET {$column} = (created_at + INTERVAL '7 hours')::date WHERE {$column} IS NULL AND created_at IS NOT NULL");
        }
    }

    public function down(): void
    {
        foreach (self::DATES as $table => $column) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
