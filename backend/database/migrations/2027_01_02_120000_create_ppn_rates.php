<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master PPN: the rates offered in SQ, SO and Purchase Information. Documents keep the rate itself (`ppn_rate`),
 * so a changed or switched off rate never changes an older document. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppn_rates', function (Blueprint $t) {
            $t->id();
            $t->string('name', 50)->unique();
            $t->decimal('rate', 5, 2)->unique();
            $t->boolean('is_active')->default(true);
            $t->boolean('is_default')->default(false); // filled in on a new document: always exactly one
            $t->timestamps();
        });
        foreach ([['Tanpa PPN', 0], ['PPN 11%', 11], ['PPN 12%', 12]] as [$name, $rate]) {
            DB::table('ppn_rates')->insert(['name' => $name, 'rate' => $rate, 'is_default' => $rate === 11, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ppn_rates');
    }
};
