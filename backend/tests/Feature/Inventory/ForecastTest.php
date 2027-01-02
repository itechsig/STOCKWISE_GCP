<?php

namespace Tests\Feature\Inventory;

use App\Models\Inventory;
use App\Models\Item;
use App\Models\ItemRequest;
use App\Models\PpbDraft;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Unit;
use App\Models\Warehouse;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Stock − what Item Requests still ask + what is being bought; the Draft Purchase Request covers what is short. */
class ForecastTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private Item $item;

    private function ask(string $no, string $status, float $qty, array $line = []): ItemRequest
    {
        $r = ItemRequest::create(['number' => $no, 'status' => $status, 'request_date' => '2027-01-02', 'requester_name' => 'BUDI', 'requester_id' => $this->actingAsRole('super_admin')->id]);
        $r->lines()->create(['item_id' => $this->item->id, 'kode_barang' => $this->item->code, 'deskripsi_barang' => 'BAUT', 'qty' => $qty, 'satuan' => 'PCS'] + $line);

        return $r;
    }

    public function test_the_forecast_and_the_draft_that_covers_it(): void
    {
        $pcs = Unit::where('code', 'PCS')->first() ?? Unit::create(['code' => 'PCS', 'name' => 'PCS']);
        $this->item = Item::factory()->create(['code' => 'BAUT.001', 'unit_id' => $pcs->id]);
        Inventory::create(['item_id' => $this->item->id, 'warehouse_id' => Warehouse::factory()->create()->id, 'actual_qty' => 20, 'reserved_qty' => 5, 'stock_known' => true]);
        $a = $this->ask('REQ/I/27/901', 'MENUNGGU', 30);
        $this->ask('REQ/I/27/902', 'DIPENUHI_SEBAGIAN', 40, ['decision' => 'NPBG', 'approved_qty' => 25, 'fulfilled_qty' => 5]); // 20 still to give
        $this->ask('REQ/I/27/903', 'DITOLAK', 99);
        $this->ask('REQ/I/27/904', 'SELESAI', 99);
        $this->ask('REQ/I/27/905', 'DIPENUHI_SEBAGIAN', 99, ['decision' => 'TOLAK']);
        $this->ask('REQ/I/27/906', 'DIPENUHI_SEBAGIAN', 99, ['decision' => 'NPBG', 'approved_qty' => 99, 'closed_at' => now()]);
        $po = PurchaseOrder::factory()->create(['number' => 'PO/PR/I/27/901', 'status' => 'SENT']);
        PurchaseOrderItem::create(['purchase_order_id' => $po->id, 'item_id' => $this->item->id, 'description_raw' => 'X', 'qty' => 12, 'qty_received' => 2]);

        // 20 − (30 + 20) + 10 = −20
        $d = $this->getJson("/api/items/{$this->item->id}/forecast")->assertOk()->json('data');
        $this->assertEquals([20, 50, 10, -20, -20], [$d['stock'], $d['asked'], $d['po'], $d['forecast'], $d['after']]);
        $this->assertEquals([['REQ/I/27/901', 30], ['REQ/I/27/902', 20]], array_map(fn ($r) => [$r['number'], $r['qty']], $d['requests']));
        $this->assertEquals([['PO/PR/I/27/901', 10, $po->id]], array_map(fn ($r) => [$r['number'], $r['qty'], $r['id']], $d['purchase_orders']));
        $this->assertEquals(-20, $this->getJson("/api/items/{$this->item->id}")->json('data.forecast_qty')); // the Product Master says the same

        // two drafts of 5: the first one is filled up to what is short; the drafts are not in the forecast itself
        foreach (['RST/I/27/901', 'RST/I/27/902'] as $no) {
            PpbDraft::create(['number' => $no, 'status' => 'DRAFT', 'source' => 'RESTOCK', 'created_by' => $a->requester_id])->lines()
                ->create(['item_id' => $this->item->id, 'kode_barang' => 'BAUT.001', 'deskripsi_barang' => 'BAUT', 'qty' => 5, 'satuan' => 'PCS']);
        }
        $rows = $this->getJson('/api/ppb-draft-lines')->assertOk()->json('data');
        $this->assertEquals([[-20, 10, 15], [-20, 10, null]], array_map(fn ($r) => [$r['forecast'], $r['in_drafts'], $r['fill_qty']], $rows));

        // sent as it stands on the page; then nothing is short any more
        $this->postJson('/api/ppb-draft-lines/submit', ['line_ids' => array_column($rows, 'id'), 'quantities' => [$rows[0]['id'] => 15, $rows[1]['id'] => 5], 'no_ppb' => 'PPB/I/27/901', 'tgl_ppb' => '2027-01-02'])->assertCreated();
        $d = $this->getJson("/api/items/{$this->item->id}/forecast")->json('data');
        $this->assertEquals([0, 20, 'WAITING'], [$d['forecast'], $d['ppb'], $d['purchase_requests'][0]['status']]);
        $this->assertSame([], $d['drafts']);

        $this->actingAsRole('karyawan');
        $this->getJson("/api/items/{$this->item->id}/forecast")->assertForbidden();
    }
}
