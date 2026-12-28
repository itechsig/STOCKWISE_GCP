<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master Payment Terms, chosen in SQ and SO, and the usual one of a customer. Documents keep the term as text
 * (`payment_terms`), so a renamed term never changes an older document. Additive only.
 */
return new class extends Migration
{
    private const FIRST = ['Immediate Payment', '15 Days', '21 Days', '30 Days', '45 Days', 'End of Following Month', '10 Days after End of Next Month', '30% Now, Balance 60 Days', '2/7 Net 30', '90 days, on the 10th'];

    public function up(): void
    {
        Schema::create('payment_terms', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100)->unique();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        DB::table('payment_terms')->insert(array_map(fn ($name) => ['name' => $name, 'created_at' => now(), 'updated_at' => now()], self::FIRST));
        Schema::table('customers', fn (Blueprint $t) => $t->foreignId('payment_term_id')->nullable()->constrained('payment_terms')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->dropConstrainedForeignId('payment_term_id'));
        Schema::dropIfExists('payment_terms');
    }
};
