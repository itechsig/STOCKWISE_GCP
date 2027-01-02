<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Unit;
use App\Models\Vendor;
use App\Models\VendorPrice;
use App\Support\PpnRates;
use App\Support\SchemaCache;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Master PPN: the rates of SQ, SO and Purchase Information. */
class PpnRateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
        $this->actingAsRole('super_admin');
    }

    private function id(float $rate): int
    {
        return PpnRates::all()->firstWhere('rate', $rate)->id;
    }

    public function test_the_master_is_kept_with_one_default(): void
    {
        $all = $this->getJson('/api/ppn-rates')->assertOk()->assertJsonPath('ready', true)->json('data');
        $this->assertEquals([0, 11, 12], array_column($all, 'rate'));
        $this->assertSame([false, true, false], array_column($all, 'is_default'));

        $this->postJson('/api/ppn-rates', ['name' => 'Lain', 'rate' => 11])->assertUnprocessable()->assertJsonValidationErrors('rate');
        $this->postJson('/api/ppn-rates', ['name' => 'ppn 11%', 'rate' => 5])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/ppn-rates', ['name' => 'X', 'rate' => 101])->assertUnprocessable()->assertJsonValidationErrors('rate');
        $id = $this->postJson('/api/ppn-rates', ['name' => ' PPN 1,1% ', 'rate' => 1.1])->assertCreated()->assertJsonPath('data.name', 'PPN 1,1%')->assertJsonPath('data.is_active', true)->json('data.id');

        $this->putJson("/api/ppn-rates/{$this->id(11)}", ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->putJson("/api/ppn-rates/{$this->id(11)}", ['is_default' => false])->assertUnprocessable();
        $this->putJson("/api/ppn-rates/{$id}", ['is_default' => true])->assertOk()->assertJsonPath('data.is_default', true);
        $this->assertSame(1.1, PpnRates::default());
        $this->assertSame(1, PpnRates::all()->where('is_default', true)->count());
        $this->putJson("/api/ppn-rates/{$this->id(11)}", ['is_active' => false])->assertOk();
        $this->putJson('/api/ppn-rates/99999', ['name' => 'x'])->assertNotFound();
    }

    public function test_only_finance_changes_it(): void
    {
        foreach (['purchasing', 'sales', 'admin_gudang', 'direktur'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/ppn-rates')->assertOk();
            $this->postJson('/api/ppn-rates', ['name' => 'X', 'rate' => 5])->assertForbidden();
            $this->putJson("/api/ppn-rates/{$this->id(12)}", ['rate' => 5])->assertForbidden();
        }
        $this->actingAsRole('keuangan');
        $this->putJson("/api/ppn-rates/{$this->id(12)}", ['is_active' => false])->assertOk();
    }

    public function test_a_quotation_takes_active_rates_and_keeps_its_own(): void
    {
        $pcs = Unit::firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces']);
        $item = Item::factory()->create(['code' => 'PPN.1', 'unit_id' => $pcs->id]);
        $customer = $this->postJson('/api/customers', ['name' => 'PT PAJAK'])->assertCreated()->json('data.id');
        $body = fn (float $ppn) => ['customer_id' => $customer, 'quotation_date' => now()->toDateString(), 'valid_until' => now()->addDays(14)->toDateString(), 'ppn_rate' => $ppn,
            'lines' => [['line_type' => 'ITEM', 'item_id' => $item->id, 'description' => 'BARANG', 'qty' => 1, 'unit' => 'PCS', 'price' => 1000]]];
        $this->postJson('/api/sales-quotations', $body(5))->assertUnprocessable()->assertJsonValidationErrors('ppn_rate');
        $this->postJson('/api/ppn-rates', ['name' => 'PPN 5%', 'rate' => 5])->assertCreated();
        $sq = $this->postJson('/api/sales-quotations', $body(5))->assertCreated()->assertJsonPath('data.ppn_amount', 50)->json('data.id');
        $this->putJson("/api/ppn-rates/{$this->id(5)}", ['is_active' => false])->assertOk();

        $this->putJson("/api/sales-quotations/{$sq}", $body(5))->assertOk()->assertJsonPath('data.ppn_rate', 5); // its own rate stays
        $this->postJson('/api/sales-quotations', $body(5))->assertUnprocessable();
        $this->postJson('/api/sales-quotations', $body(0))->assertCreated();
    }

    public function test_purchase_information_takes_the_default_and_an_approval_keeps_the_rate(): void
    {
        $pcs = Unit::firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces']);
        $item = Item::factory()->create(['code' => 'PPN.2', 'unit_id' => $pcs->id]);
        $vendor = Vendor::factory()->create(['is_active' => true]);
        $this->putJson("/api/ppn-rates/{$this->id(12)}", ['is_default' => true])->assertOk();
        $d = $this->postJson('/api/price-list/drafts', ['item_ids' => [$item->id], 'vendor_ids' => [$vendor->id]])->assertCreated()->json('data');
        $this->assertEquals(['EXCL', 12], [$d['vendors'][0]['price_type'], $d['vendors'][0]['ppn_rate']]);
        $url = "/api/price-list/drafts/{$d['id']}/vendors/{$vendor->id}";
        $this->putJson($url, ['price_type' => 'EXCL', 'ppn_rate' => 7])->assertUnprocessable()->assertJsonValidationErrors('ppn_rate');

        $data = ['item_id' => $item->id, 'vendor_id' => $vendor->id, 'unit_id' => $pcs->id, 'price' => 1000, 'price_type' => 'EXCL', 'ppn_rate' => 12];
        $price = $this->postJson('/api/price-list', $data)->assertSuccessful()->json('data.id');
        $this->putJson("/api/ppn-rates/{$this->id(11)}", ['is_default' => true])->assertOk();
        $this->putJson("/api/ppn-rates/{$this->id(12)}", ['is_active' => false])->assertOk();
        // the column and the price that carry 12% keep it; nothing else can choose it
        $this->putJson($url, ['price_type' => 'EXCL', 'ppn_rate' => 12, 'vendor_ref' => 'SPH-1'])->assertOk();
        $this->putJson("/api/price-list/{$price}", ['price' => 1100] + array_diff_key($data, ['item_id' => 1]))->assertOk();
        $this->assertSame(1232.0, VendorPrice::findOrFail($price)->finalPrice());
        $this->putJson("/api/price-list/{$price}", ['price_type' => 'NETT', 'ppn_rate' => null] + array_diff_key($data, ['item_id' => 1]))->assertOk();
        $this->putJson("/api/price-list/{$price}", array_diff_key($data, ['item_id' => 1]))->assertUnprocessable();
    }

    public function test_before_the_migration_the_fixed_rates_stay(): void
    {
        Schema::drop('ppn_rates');
        SchemaCache::forget();
        $this->getJson('/api/ppn-rates')->assertOk()->assertJsonPath('ready', false)->assertJsonCount(3, 'data');
        $this->postJson('/api/ppn-rates', ['name' => 'X', 'rate' => 5])->assertUnprocessable();
        $this->assertSame(11.0, PpnRates::check(11));
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('ppn_rates'));
    }
}
