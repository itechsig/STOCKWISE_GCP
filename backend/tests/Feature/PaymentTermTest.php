<?php

namespace Tests\Feature;

use App\Support\SchemaCache;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Master Payment Terms, and the usual one of a customer. */
class PaymentTermTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
        $this->actingAsRole('super_admin');
    }

    public function test_the_master_starts_filled_and_is_kept(): void
    {
        $all = $this->getJson('/api/payment-terms')->assertOk()->assertJsonPath('ready', true)->json('data');
        $this->assertCount(10, $all);
        $this->assertSame(['Immediate Payment', '90 days, on the 10th'], [$all[0]['name'], $all[9]['name']]);
        $id = $this->postJson('/api/payment-terms', ['name' => ' 60 Days '])->assertCreated()->assertJsonPath('data.name', '60 Days')->assertJsonPath('data.is_active', true)->json('data.id');
        $this->postJson('/api/payment-terms', ['name' => '60 days'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson("/api/payment-terms/{$id}", ['name' => '60 Days', 'is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->putJson('/api/payment-terms/99999', ['name' => 'x'])->assertNotFound();

        $c = $this->postJson('/api/customers', ['name' => 'PT A', 'payment_term_id' => $id])->assertCreated()->assertJsonPath('data.payment_term_id', $id)->json('data.id');
        $this->getJson('/api/customers')->assertJsonPath('data.0.payment_term_id', $id);
        $this->putJson("/api/customers/{$c}", ['payment_term_id' => null])->assertOk()->assertJsonPath('data.payment_term_id', null);
        $this->postJson('/api/customers', ['name' => 'PT B', 'payment_term_id' => 99999])->assertUnprocessable();
    }

    public function test_the_warehouse_changes_nothing_and_before_the_migration_all_goes_on(): void
    {
        $this->actingAsRole('admin_gudang');
        $this->postJson('/api/payment-terms', ['name' => 'X'])->assertForbidden();

        $this->actingAsRole('super_admin');
        (require database_path('migrations/2026_12_28_100000_create_payment_terms.php'))->down();
        SchemaCache::forget();
        $this->getJson('/api/payment-terms')->assertOk()->assertExactJson(['ready' => false, 'data' => []]);
        $this->postJson('/api/payment-terms', ['name' => 'X'])->assertUnprocessable();
        $this->postJson('/api/customers', ['name' => 'PT A', 'payment_term_id' => 5])->assertCreated();
        $this->getJson('/api/customers')->assertOk();
    }
}
