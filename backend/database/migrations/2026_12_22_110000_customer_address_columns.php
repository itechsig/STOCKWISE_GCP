<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer's address by column (country, province, city, street, postal code) with its contact, on the customer and
 * on each of its locations; each address can be switched off, and the customer has its default Terms & Condition. `address` stays: the whole address as one text, which the documents read. Additive only.
 */
return new class extends Migration
{
    private const ADDRESS = ['country' => 80, 'province' => 100, 'city' => 100, 'street' => 255, 'postal_code' => 20];

    public function up(): void
    {
        foreach (['customers' => 'contact_person', 'customer_locations' => 'email'] as $table => $contact) {
            Schema::table($table, function (Blueprint $t) use ($contact) {
                foreach (self::ADDRESS as $column => $length) {
                    $t->string($column, $length)->nullable();
                }
                $t->string($contact, 150)->nullable();
            });
        }
        Schema::table('customers', function (Blueprint $t) {
            $t->boolean('address_active')->default(true);
            $t->text('terms_conditions')->nullable();
        });
        Schema::table('customer_locations', fn (Blueprint $t) => $t->boolean('is_active')->default(true));
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn([...array_keys(self::ADDRESS), 'contact_person', 'address_active', 'terms_conditions']));
        Schema::table('customer_locations', fn (Blueprint $t) => $t->dropColumn([...array_keys(self::ADDRESS), 'email', 'is_active']));
    }
};
