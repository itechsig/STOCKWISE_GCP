<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master Workshop: the site is typed freely (e.g. "Sidoarjo", "Cilegon") instead of picked from the sites
 * master. Filled from the site each workshop pointed at; site_id stays, untouched, for older data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workshops', function (Blueprint $table) {
            $table->string('site', 150)->nullable()->after('is_internal');
        });

        foreach (DB::table('workshops')->whereNotNull('site_id')->get(['id', 'site_id']) as $w) {
            $name = DB::table('sites')->where('id', $w->site_id)->value('name');
            if ($name !== null) {
                DB::table('workshops')->where('id', $w->id)->update(['site' => $name]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('workshops', function (Blueprint $table) {
            $table->dropColumn('site');
        });
    }
};
