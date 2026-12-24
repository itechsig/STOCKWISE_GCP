<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Order line actions of the Sales Quotation and the Sales Order (as in Odoo): sections, subsections and notes between
 * the items (line_type SECT / GROUP / NOTE), optional items, and what the customer's document leaves out. Adds columns, and lets an item be
 * on an order more than once (Duplicate): the unique rule of the order lines becomes a plain index. No row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->string('line_type', 6)->default('ITEM'); // sales_quotation_lines has it since it was made
            $table->index(['sales_order_id', 'item_id'], 'so_lines_item_idx');
            $table->dropUnique('so_lines_item_unique');
        });
        foreach (['sales_quotation_lines', 'sales_order_lines'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->boolean('is_optional')->default(false);
                $table->boolean('optional_selected')->default(false);
                $table->boolean('hide_prices')->default(false);
                $table->boolean('hide_composition')->default(false);
            });
        }
    }

    public function down(): void
    {
        // sections, subsections and notes are nothing without the columns: they would read as items
        foreach (['sales_quotation_lines', 'sales_order_lines'] as $name) {
            DB::table($name)->whereIn('line_type', ['SECT', 'GROUP', 'NOTE'])->delete();
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['is_optional', 'optional_selected', 'hide_prices', 'hide_composition']));
        }
        $twice = DB::table('sales_order_lines')->whereNotNull('item_id')->groupBy('sales_order_id', 'item_id')->havingRaw('COUNT(*) > 1')->exists();
        Schema::table('sales_order_lines', function (Blueprint $table) use ($twice) {
            $table->dropColumn('line_type');
            if (! $twice) { // orders with an item on two lines keep the plain index
                $table->unique(['sales_order_id', 'item_id'], 'so_lines_item_unique');
                $table->dropIndex('so_lines_item_idx');
            }
        });
    }
};
