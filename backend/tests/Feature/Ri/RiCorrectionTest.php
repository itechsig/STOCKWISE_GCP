<?php

namespace Tests\Feature\Ri;

use App\Models\Item;
use App\Models\ItemUnitConversion;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Ri;
use App\Models\Site;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\SerialStock;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Koreksi RI: asked by the warehouse, applied only when somebody else approves it. */
class RiCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /** @var array<string, User> */
    private array $u = [];

    private Warehouse $wh;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->artisan('stockwise:seed-uom');
        $this->wh = Warehouse::factory()->create(['site_id' => Site::factory()->create()->id]);
        foreach (['gudang' => 'admin_gudang', 'gudang2' => 'admin_gudang', 'manager' => 'manager', 'direktur' => 'direktur', 'super' => 'super_admin'] as $k => $role) {
            $this->u[$k] = User::factory()->create(['is_active' => true]);
            $this->u[$k]->roles()->attach($this->role($role));
        }
    }

    private function as(string $who): self
    {
        Sanctum::actingAs($this->u[$who]);

        return $this;
    }

    private function item(string $code, bool $sn = false): Item
    {
        return Item::factory()->create(['code' => $code, 'description' => "BARANG {$code}", 'is_active' => true, 'manage_sn' => $sn, 'unit_id' => Unit::firstWhere('code', 'PCS')->id]);
    }

    private function receive(Item $item, float $qty, array $serials = []): Ri
    {
        $id = $this->as('gudang')->postJson('/api/ri', ['sumber' => 'MANUAL', 'divisi' => 'NV', 'kode_barang' => $item->code, 'deskripsi_barang' => $item->description,
            'kuantitas' => $qty, 'satuan' => 'PCS', 'serials' => $serials, 'photos' => [self::PNG], 'allow_duplicate' => true])->assertCreated()->json('data.id');

        return Ri::findOrFail($id);
    }

    private function stock(Item $item): float
    {
        return (float) DB::table('inventory')->where('item_id', $item->id)->sum('actual_qty');
    }

    private function ask(Ri $ri, array $body, string $who = 'gudang'): \Illuminate\Testing\TestResponse
    {
        return $this->as($who)->postJson("/api/ri/{$ri->id}/corrections", $body + ['reason' => 'salah ketik']);
    }

    public function test_a_correction_changes_nothing_until_somebody_else_approves_it(): void
    {
        $item = $this->item('RC.1');
        $ri = $this->receive($item, 10);

        // only the warehouse asks; a Manager cannot
        $this->ask($ri, ['qty' => 8], 'manager')->assertForbidden();
        $this->ask($ri, ['qty' => 8, 'reason' => ''])->assertStatus(422);
        $id = $this->ask($ri, ['qty' => 8])->assertCreated()->assertJsonPath('data.status', 'PENDING')->json('data.id');
        $this->ask($ri, ['qty' => 7])->assertStatus(422)->assertJsonValidationErrors('ri'); // one at a time
        $this->assertSame([10.0, 10.0], [(float) $ri->refresh()->kuantitas, $this->stock($item)]);

        // who asked never approves, nor does another of the warehouse
        $this->as('gudang')->postJson("/api/ri-corrections/{$id}/approve")->assertForbidden();
        $this->as('gudang2')->postJson("/api/ri-corrections/{$id}/approve")->assertForbidden();
        $this->as('super')->getJson('/api/approvals/purchasing')->assertOk()->assertJsonPath('data.ric.0.id', $id);
        $this->as('manager')->getJson('/api/approvals/purchasing')->assertOk()->assertJsonPath('data.ric.0.new_qty', 8);
        $this->as('manager')->getJson("/api/ri-corrections/{$id}")->assertOk()->assertJsonPath('data.can.decide', true)->assertJsonPath('data.ri.free_stock', 10);

        $this->as('manager')->postJson("/api/ri-corrections/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame([8.0, 8.0], [(float) $ri->refresh()->kuantitas, $this->stock($item)]);
        $this->assertSame(1, DB::table('stock_movements')->where('movement_type', 'RI_CORRECTION_OUT')->count());
        $this->as('manager')->postJson("/api/ri-corrections/{$id}/approve")->assertStatus(422);
    }

    public function test_rejected_or_withdrawn_corrections_change_nothing(): void
    {
        $item = $this->item('RC.2');
        $ri = $this->receive($item, 5);
        $id = $this->ask($ri, ['qty' => 6])->assertCreated()->json('data.id');
        $this->as('direktur')->postJson("/api/ri-corrections/{$id}/reject", [])->assertStatus(422);
        $this->as('direktur')->postJson("/api/ri-corrections/{$id}/reject", ['reason' => 'cek lagi'])->assertOk()->assertJsonPath('data.status', 'REJECTED');

        $id = $this->ask($ri, ['qty' => 6])->assertCreated()->json('data.id');
        $this->as('gudang2')->postJson("/api/ri-corrections/{$id}/cancel")->assertStatus(422); // not theirs
        $this->as('gudang')->postJson("/api/ri-corrections/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->assertSame([5.0, 5.0], [(float) $ri->refresh()->kuantitas, $this->stock($item)]);

        // more came than written: the stock goes up when approved
        $id = $this->ask($ri, ['qty' => 6])->assertCreated()->json('data.id');
        $this->as('direktur')->postJson("/api/ri-corrections/{$id}/approve")->assertOk();
        $this->assertSame(6.0, $this->stock($item));
    }

    public function test_a_cancellation_is_refused_while_the_goods_are_used_and_takes_the_serials_away(): void
    {
        $item = $this->item('RC.3', true);
        $ri = $this->receive($item, 2, ['S1', 'S2']);
        $this->ask($ri, ['qty' => 1])->assertStatus(422)->assertJsonValidationErrors('serials_remove'); // which unit?
        $this->ask($ri, ['qty' => 0, 'serials_remove' => ['S1']])->assertStatus(422)->assertJsonValidationErrors('serials_remove');
        $id = $this->ask($ri, ['qty' => 0, 'serials_remove' => ['S1', 'S2']])->assertCreated()->json('data.id');

        // meanwhile a unit left the stock: approving is refused, nothing changes
        $wh = DB::table('inventory')->where('item_id', $item->id)->value('warehouse_id');
        $out = app(StockLedgerService::class)->record(['type' => 'STOCK_OUT', 'item_id' => $item->id, 'warehouse_id' => $wh, 'qty' => 1]);
        $this->as('manager')->postJson("/api/ri-corrections/{$id}/approve")->assertStatus(422);
        $this->assertSame([2.0, 1.0], [(float) $ri->refresh()->kuantitas, $this->stock($item)]);
        app(StockLedgerService::class)->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $wh, 'qty' => 1]);
        unset($out);

        $this->as('manager')->postJson("/api/ri-corrections/{$id}/approve")->assertOk();
        $this->assertSame([0.0, 0.0, null], [(float) $ri->refresh()->kuantitas, $this->stock($item), $ri->no_seri]);
        $this->assertSame([], app(SerialStock::class)->available($item->code));

        // a smaller one names the unit that never came
        $two = $this->receive($item, 2, ['T1', 'T2']);
        $id = $this->ask($two, ['qty' => 1, 'serials_remove' => ['T2']])->assertCreated()->json('data.id');
        $this->as('manager')->postJson("/api/ri-corrections/{$id}/approve")->assertOk();
        $this->assertSame(['T1'], array_column(app(SerialStock::class)->available($item->code), 'serial'));
    }

    public function test_a_po_receipt_corrected_moves_the_po_back(): void
    {
        $item = $this->item('RC.4');
        $pck = Unit::firstWhere('code', 'PCK');
        ItemUnitConversion::create(['item_id' => $item->id, 'unit_id' => $pck->id, 'ratio' => 10]);
        $po = PurchaseOrder::factory()->create(['status' => 'APPROVED', 'accurate_po_id' => null]);
        $line = PurchaseOrderItem::create(['purchase_order_id' => $po->id, 'item_id' => $item->id, 'description_raw' => $item->description, 'qty' => 5, 'unit_id' => $pck->id, 'unit_price' => 100, 'line_total' => 500]);
        $riId = $this->as('gudang')->postJson('/api/ri/from-po', ['purchase_order_id' => $po->id, 'divisi' => 'NA', 'no_surat_jalan' => 'SJ-RC',
            'lines' => [['purchase_order_item_id' => $line->id, 'qty' => 5, 'photos' => [self::PNG]]]])->assertCreated()->json('data.id');
        $this->assertSame(['RECEIVED', 50.0], [$po->refresh()->status, $this->stock($item)]);
        $ri = Ri::findOrFail($riId);

        $this->ask($ri, ['qty' => 6])->assertStatus(422)->assertJsonValidationErrors('qty'); // more than ordered
        $id = $this->ask($ri, ['qty' => 3])->assertCreated()->json('data.id');
        $this->as('manager')->postJson("/api/ri-corrections/{$id}/approve")->assertOk();
        $this->assertSame([3.0, 'PARTIAL_RECEIVED', 30.0], [(float) $line->refresh()->qty_received, $po->refresh()->status, $this->stock($item)]);

        $id = $this->ask($ri->refresh(), ['qty' => 0])->assertCreated()->json('data.id');
        $this->as('manager')->postJson("/api/ri-corrections/{$id}/approve")->assertOk();
        $this->assertSame([0.0, 'DIBELI', 0.0], [(float) $line->refresh()->qty_received, $po->refresh()->status, $this->stock($item)]);
        // the PO can be received again
        $this->as('gudang')->postJson('/api/ri/from-po', ['purchase_order_id' => $po->id, 'divisi' => 'NA', 'no_surat_jalan' => 'SJ-RC2',
            'lines' => [['purchase_order_item_id' => $line->id, 'qty' => 5, 'photos' => [self::PNG]]]])->assertCreated();
        $this->assertSame(50.0, $this->stock($item));
    }
}
