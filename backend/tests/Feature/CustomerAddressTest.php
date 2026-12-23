<?php

namespace Tests\Feature;

use App\Models\Customer;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Master Customer: the address by column, on the customer and on its locations; documents read the whole `address`. */
class CustomerAddressTest extends TestCase
{
    use RefreshDatabase;

    private const PLACE = ['country' => 'Indonesia', 'province' => 'Jawa Timur', 'city' => 'Sidoarjo', 'street' => 'Jl. Raya 12'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
        $this->actingAsRole('super_admin');
    }

    public function test_the_columns_are_saved_and_write_the_whole_address(): void
    {
        $id = $this->postJson('/api/customers', ['name' => 'PT A', 'contact_person' => 'Budi', 'email' => 'a@a.test', 'postal_code' => '61219'] + self::PLACE + [
            'locations' => [['name' => 'Gresik', 'email' => 'g@a.test', 'city' => 'Gresik'] + self::PLACE],
        ])->assertCreated()
            ->assertJsonPath('data.address', 'Jl. Raya 12, Sidoarjo, Jawa Timur 61219, Indonesia')
            ->assertJsonPath('data.locations.0.address', 'Jl. Raya 12, Gresik, Jawa Timur, Indonesia')
            ->assertJsonPath('data.locations.0.email', 'g@a.test')->json('data.id');

        $this->getJson('/api/customers')->assertOk()->assertJsonPath('address_ready', true)
            ->assertJsonPath('data.0.city', 'Sidoarjo')->assertJsonPath('data.0.contact_person', 'Budi')->assertJsonPath('data.0.email', 'a@a.test');
        $this->assertSame('61219', Customer::find($id)->postal_code);
    }

    public function test_each_address_can_be_switched_off_and_the_default_terms_are_kept(): void
    {
        $id = $this->postJson('/api/customers', ['name' => 'PT D', 'terms_conditions' => 'Franco gudang'] + self::PLACE + ['locations' => [['name' => 'A'] + self::PLACE, ['name' => 'B', 'is_active' => false] + self::PLACE]])
            ->assertCreated()->assertJsonPath('data.address_active', true)->assertJsonPath('data.locations.0.is_active', true)->assertJsonPath('data.locations.1.is_active', false)->json('data.id');
        $this->putJson("/api/customers/{$id}", ['address_active' => false])->assertOk()->assertJsonPath('data.address_active', false)->assertJsonPath('data.terms_conditions', 'Franco gudang');
        $this->getJson('/api/customers')->assertJsonPath('data.0.address_active', false)->assertJsonPath('data.0.terms_conditions', 'Franco gudang');
        // who only looks (the warehouse) gets no commercial terms
        $this->actingAsRole('admin_gudang');
        $r = $this->getJson('/api/customers');
        if ($r->status() === 200) {
            $r->assertJsonMissingPath('data.0.terms_conditions');
        }
    }

    public function test_country_province_city_and_street_go_together_the_rest_is_optional(): void
    {
        $this->postJson('/api/customers', ['name' => 'PT B', 'city' => 'Sidoarjo'])->assertUnprocessable()->assertJsonValidationErrors(['country', 'province', 'street']);
        $this->postJson('/api/customers', ['name' => 'PT B'] + self::PLACE)->assertCreated();
        $this->postJson('/api/customers', ['name' => 'PT C', 'locations' => [['name' => 'X']]])->assertUnprocessable()->assertJsonValidationErrors('locations.0.address');
        $this->postJson('/api/customers', ['name' => 'PT C', 'street' => str_repeat('x', 250)] + self::PLACE)->assertUnprocessable()->assertJsonValidationErrors('address');
    }

    public function test_an_older_customer_keeps_its_address_text_until_the_columns_are_filled(): void
    {
        $c = Customer::create(['name' => 'PT LAMA', 'address' => 'Jl. Lama 1', 'is_active' => true]);
        $none = array_fill_keys(['country', 'province', 'city', 'street', 'postal_code'], null);
        $this->putJson("/api/customers/{$c->id}", ['phone' => '031'] + $none)->assertOk()->assertJsonPath('data.address', 'Jl. Lama 1');
        $this->putJson("/api/customers/{$c->id}", self::PLACE)->assertOk()->assertJsonPath('data.address', 'Jl. Raya 12, Sidoarjo, Jawa Timur, Indonesia');
    }
}
