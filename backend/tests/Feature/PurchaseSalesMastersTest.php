<?php

namespace Tests\Feature;

use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sales and Purchase see Inventory's masters, view only: no permission is added to their roles (2026-12-21). */
class PurchaseSalesMastersTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchasing_sees_the_customers_and_sales_the_categories_but_changes_neither(): void
    {
        $this->seed(RbacSeeder::class);
        $this->actingAsRole('purchasing');
        $this->getJson('/api/customers')->assertOk();
        $this->postJson('/api/customers', ['name' => 'PT X'])->assertForbidden();

        $this->actingAsRole('sales');
        $this->getJson('/api/item-categories')->assertOk();
        $this->postJson('/api/item-categories', ['name' => 'X'])->assertForbidden();
    }
}
