<?php

namespace Tests\Feature\Inventory;

use App\Models\Item;
use App\Models\Ri;
use App\Models\Site;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Transfer Stok between warehouses, and the warehouse a receipt puts its goods in. */
class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private Warehouse $a;

    private Warehouse $b;

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->artisan('stockwise:seed-uom');
        $site = Site::factory()->create();
        $this->a = Warehouse::factory()->create(['site_id' => $site->id, 'code' => 'GA', 'name' => 'GA']);
        $this->b = Warehouse::factory()->create(['site_id' => $site->id, 'code' => 'GB', 'name' => 'GB']);
        foreach (['gudang' => 'admin_gudang', 'direktur' => 'direktur', 'karyawan' => 'karyawan'] as $k => $role) {
            $this->u[$k] = User::factory()->create(['is_active' => true]);
            $this->u[$k]->roles()->attach($this->role($role));
        }
    }

    private function item(string $code, ?int $defaultWarehouse = null): Item
    {
        return Item::factory()->create(['code' => $code, 'description' => "BARANG {$code}", 'is_active' => true, 'manage_sn' => false,
            'unit_id' => Unit::firstWhere('code', 'PCS')->id, 'default_warehouse_id' => $defaultWarehouse]);
    }

    private function stockIn(Item $item, Warehouse $wh, float $qty): void
    {
        app(StockLedgerService::class)->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $wh->id, 'qty' => $qty]);
    }

    private function at(Item $item, Warehouse $wh): float
    {
        return (float) DB::table('inventory')->where(['item_id' => $item->id, 'warehouse_id' => $wh->id])->value('actual_qty');
    }

    private function move(array $lines, ?Warehouse $from = null, ?Warehouse $to = null): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->u['gudang']);

        return $this->postJson('/api/stock-transfers', ['from_warehouse_id' => ($from ?? $this->a)->id, 'to_warehouse_id' => ($to ?? $this->b)->id, 'lines' => $lines]);
    }

    public function test_goods_move_between_warehouses_and_back(): void
    {
        $x = $this->item('TRF.001');
        $this->stockIn($x, $this->a, 10);

        $made = $this->move([['item_id' => $x->id, 'qty' => '4,5']])->assertCreated()->assertJsonPath('data.status', 'POSTED');
        $this->assertSame([5.5, 4.5], [$this->at($x, $this->a), $this->at($x, $this->b)]);
        $this->assertStringStartsWith('TRF/', $made->json('data.number'));
        $this->assertSame(2, DB::table('stock_movements')->whereIn('movement_type', ['TRANSFER_OUT', 'TRANSFER_IN'])->count());

        // the Direktur sees it, cannot move anything
        Sanctum::actingAs($this->u['direktur']);
        $this->getJson('/api/stock-transfers')->assertOk()->assertJsonPath('data.0.total_qty', 4.5);
        $this->getJson('/api/stock-transfers/'.$made->json('data.id'))->assertOk()->assertJsonPath('data.can.reverse', false);
        $this->postJson('/api/stock-transfers', [])->assertForbidden();
        Sanctum::actingAs($this->u['karyawan']);
        $this->getJson('/api/stock-transfers')->assertForbidden();

        Sanctum::actingAs($this->u['gudang']);
        $id = $made->json('data.id');
        $this->postJson("/api/stock-transfers/{$id}/reverse", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/stock-transfers/{$id}/reverse", ['reason' => 'Salah gudang'])->assertOk()->assertJsonPath('data.status', 'REVERSED');
        $this->assertSame([10.0, 0.0], [$this->at($x, $this->a), $this->at($x, $this->b)]);
        $this->postJson("/api/stock-transfers/{$id}/reverse", ['reason' => 'lagi'])->assertStatus(422);
    }

    public function test_only_free_stock_moves(): void
    {
        $x = $this->item('TRF.002');
        $this->stockIn($x, $this->a, 5);
        app(StockLedgerService::class)->record(['type' => 'RESERVATION', 'item_id' => $x->id, 'warehouse_id' => $this->a->id, 'reserve_delta' => 3]);

        $this->move([['item_id' => $x->id, 'qty' => 3]])->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->assertSame(5.0, $this->at($x, $this->a));
        $this->move([['item_id' => $x->id, 'qty' => 2]])->assertCreated();
        $this->move([['item_id' => $x->id, 'qty' => 1]], $this->a, $this->a)->assertStatus(422)->assertJsonValidationErrors('to_warehouse_id');
        $this->move([['item_id' => $x->id, 'qty' => 1], ['item_id' => $x->id, 'qty' => 1]])->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->move([['item_id' => $x->id, 'qty' => 0]])->assertStatus(422);
    }

    public function test_a_transfer_whose_goods_were_used_is_not_cancelled(): void
    {
        $x = $this->item('TRF.003');
        $this->stockIn($x, $this->a, 4);
        $id = $this->move([['item_id' => $x->id, 'qty' => 4]])->assertCreated()->json('data.id');
        app(StockLedgerService::class)->record(['type' => 'STOCK_OUT', 'item_id' => $x->id, 'warehouse_id' => $this->b->id, 'qty' => 1]);

        $this->postJson("/api/stock-transfers/{$id}/reverse", ['reason' => 'batal'])->assertStatus(422);
        $this->assertSame([0.0, 3.0], [$this->at($x, $this->a), $this->at($x, $this->b)]);
    }

    public function test_a_receipt_goes_into_the_warehouse_picked_or_the_items_default(): void
    {
        $x = $this->item('TRF.004', $this->b->id);
        $base = ['sumber' => 'MANUAL', 'divisi' => 'NV', 'kode_barang' => $x->code, 'deskripsi_barang' => $x->description, 'satuan' => 'PCS', 'photos' => [self::PNG], 'allow_duplicate' => true];
        Sanctum::actingAs($this->u['gudang']);

        $this->postJson('/api/ri', $base + ['kuantitas' => 3])->assertCreated();
        $this->assertSame(3.0, $this->at($x, $this->b));
        $this->assertSame([$this->b->id, 'GB'], [(int) Ri::latest('id')->value('warehouse_id'), Ri::latest('id')->value('lokasi_gudang')]);

        $this->postJson('/api/ri', $base + ['kuantitas' => 2, 'warehouse_id' => $this->a->id, 'warehouse_checked' => true])->assertCreated();
        $this->assertSame([2.0, 3.0], [$this->at($x, $this->a), $this->at($x, $this->b)]);

        $this->b->update(['is_active' => false]);
        $this->postJson('/api/ri', $base + ['kuantitas' => 1, 'warehouse_id' => $this->b->id])->assertStatus(422)->assertJsonValidationErrors('warehouse_id');
        Sanctum::actingAs($this->u['gudang']);
        $this->getJson('/api/ri/warehouses')->assertOk()->assertJsonCount(1, 'data');
    }
}
