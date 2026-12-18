<?php

namespace Tests\Feature\Ri;

use App\Models\Item;
use App\Models\ItemUnitConversion;
use App\Models\Npbg;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Ri;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\SerialStock;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Serial numbers follow the stock: one per unit of the item's own unit, in or out by the last thing that happened. */
class RiSerialConversionTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private const PHOTO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private Item $item;

    private Unit $box;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $pcs = Unit::firstWhere('code', 'PCS') ?? Unit::factory()->create(['code' => 'PCS']);
        $this->box = Unit::firstWhere('code', 'BOX') ?? Unit::factory()->create(['code' => 'BOX']);
        $this->warehouse = Warehouse::factory()->create();
        $this->item = Item::factory()->create(['code' => 'CRD.01', 'description' => 'CRADLE', 'is_active' => true, 'manage_sn' => true, 'unit_id' => $pcs->id]);
        ItemUnitConversion::create(['item_id' => $this->item->id, 'unit_id' => $this->box->id, 'ratio' => 2]);
        $this->actingAsRole('super_admin');
    }

    private function ri(float $qty, string $unit, array $serials, array $extra = []): TestResponse
    {
        return $this->postJson('/api/ri', $extra + ['sumber' => 'MANUAL', 'divisi' => 'NV', 'kode_barang' => 'CRD.01', 'deskripsi_barang' => 'CRADLE', 'kuantitas' => $qty,
            'satuan' => $unit, 'serials' => $serials, 'allow_duplicate' => true, 'photos' => [self::PHOTO]]);
    }

    private function out(string $serials): void
    {
        $this->travel(1)->minutes();
        Npbg::create(['no_npbg' => 'NPBG/T/'.Npbg::count(), 'tgl_npbg' => now()->toDateString(), 'kode_barang' => 'CRD.01', 'deskripsi_barang' => 'CRADLE', 'kuantitas' => 1, 'satuan' => 'PCS', 'no_seri' => $serials]);
        $this->travel(1)->minutes();
    }

    private function inStock(): array
    {
        return array_column(app(SerialStock::class)->available('CRD.01'), 'serial');
    }

    private function refused(int $qty, array $serials): string
    {
        try {
            app(SerialStock::class)->pick('CRD.01', $qty, $serials, allowTyped: true);
        } catch (ValidationException $e) {
            return $e->getMessage();
        }
        $this->fail('accepted: '.implode(', ', $serials));
    }

    public function test_a_box_of_2_takes_2_serials_by_hand_and_from_a_po(): void
    {
        $this->ri(1, 'BOX', ['A1'])->assertStatus(422)->assertJsonValidationErrors('serials');
        $this->ri(1, 'BOX', ['A1', 'A2'])->assertCreated();
        $this->ri(1, 'PCS', ['A3'])->assertCreated();
        $this->ri(1, 'BOX', ['A4', 'A5'], ['qty_counted' => 3, 'count_manually' => true, 'conversion_note' => 'isi 3'])->assertStatus(422)->assertJsonValidationErrors('serials');

        $po = PurchaseOrder::factory()->create(['status' => 'APPROVED', 'number' => 'PO/T/1']);
        $line = PurchaseOrderItem::create(['purchase_order_id' => $po->id, 'item_id' => $this->item->id, 'description_raw' => 'CRADLE', 'qty' => 5, 'unit_id' => $this->box->id, 'unit_ratio' => 2,
            'base_unit' => 'PCS', 'unit_price' => 1, 'line_total' => 5]);
        $receive = fn (array $serials) => $this->postJson('/api/ri/from-po', ['purchase_order_id' => $po->id, 'divisi' => 'NA', 'allow_duplicate' => true,
            'lines' => [['purchase_order_item_id' => $line->id, 'qty' => 1, 'serials' => $serials, 'photos' => [self::PHOTO]]]]);
        $receive(['B1'])->assertStatus(422)->assertJsonValidationErrors('serials');
        $receive(['B1', 'B2'])->assertCreated();

        $this->assertSame(['A1', 'A2', 'A3', 'B1', 'B2'], $this->inStock());
        $this->assertSame(5.0, (float) DB::table('inventory')->where('item_id', $this->item->id)->sum('actual_qty'));
        $this->assertSame(0, app(SerialStock::class)->unrecorded('CRD.01'));
    }

    public function test_a_serial_that_came_back_is_in_stock_and_can_leave_again(): void
    {
        $this->ri(2, 'PCS', ['A1', 'A2'])->assertCreated();
        $this->out('A1');
        $this->assertSame(['A2'], $this->inStock());
        $this->ri(1, 'PCS', ['a1'])->assertCreated();
        $this->assertEqualsCanonicalizing(['A1', 'A2'], $this->inStock());
        $this->getJson("/api/items/{$this->item->id}/serials")->assertOk()->assertJsonPath('meta.in_stock', 2)->assertJsonPath('meta.out', 0);
        $this->assertSame(['A1'], app(SerialStock::class)->pick('CRD.01', 1, ['A1']));
        $this->out('A1');
        $this->assertSame(['A2'], $this->inStock());

        // typed at a serah terima, on no RI: received later, it is asked about first
        $this->out('OLD-1');
        $again = $this->ri(1, 'PCS', ['OLD-1'], ['allow_duplicate' => false, 'no_surat_jalan' => 'SJ-9'])->assertStatus(422);
        $this->assertStringContainsString('OLD-1 sudah keluar di NPBG', $again->getContent());
        $this->ri(1, 'PCS', ['OLD-1'])->assertCreated();
        $this->assertEqualsCanonicalizing(['A2', 'OLD-1'], $this->inStock());
    }

    public function test_old_units_leave_with_a_typed_serial_as_many_as_have_none_recorded(): void
    {
        app(StockLedgerService::class)->openingBalance($this->item->id, $this->warehouse->id, 2);
        $this->ri(1, 'PCS', ['B1'])->assertCreated();
        $this->getJson('/api/npbg/serials?kode_barang=CRD.01')->assertOk()->assertJsonPath('meta.unrecorded', 2);
        $pick = fn (int $qty, array $sn) => app(SerialStock::class)->pick('CRD.01', $qty, $sn, allowTyped: true);

        // the recorded one would do, but another unit leaves
        $this->assertSame(['OLD-7'], $pick(1, ['OLD-7']));
        $this->assertSame(['B1', 'OLD-7'], $pick(2, ['B1', 'OLD-7']));
        $this->assertStringContainsString('hanya 2 unit', $this->refused(3, ['X1', 'X2', 'X3']));
        $this->out('OLD-8');
        $this->assertStringContainsString('sudah keluar: old-8', $this->refused(1, ['old-8']));
        // without the handover's permission: from the list only
        $this->expectException(ValidationException::class);
        app(SerialStock::class)->pick('CRD.01', 1, ['OLD-7']);
    }

    public function test_every_unit_recorded_takes_no_typed_serial(): void
    {
        $this->ri(2, 'PCS', ['B1', 'B2'])->assertCreated();
        $this->assertStringContainsString('pilih dari daftar', $this->refused(1, ['SALAH']));
    }

    public function test_used_goods_back_are_not_serials_in_stock(): void
    {
        $this->ri(1, 'PCS', ['A1'])->assertCreated();
        $this->out('A1');
        Ri::create(['no_ri' => 'RI/B', 'sumber' => 'BEKAS', 'divisi' => 'NV', 'tgl_ri' => now()->toDateString(), 'kode_barang' => 'CRD.01', 'deskripsi_barang' => 'CRADLE BEKAS', 'kuantitas' => 2, 'satuan' => 'PCS', 'no_seri' => 'A1 ; BKS-1']);
        $this->assertSame([], $this->inStock());
    }

    public function test_a_receipt_needs_a_serial_per_unit_and_none_still_in_the_warehouse(): void
    {
        $this->ri(1, 'PCS', [])->assertStatus(422)->assertJsonValidationErrors('serials');
        $this->ri(2, 'PCS', ['A1', 'A2'])->assertCreated();
        // confirmed or not: it is still here
        $again = $this->ri(1, 'PCS', ['a1'])->assertStatus(422)->assertJsonValidationErrors('serials');
        $this->assertStringContainsString('masih ada di stok', $again->getContent());
        $this->assertSame(2.0, $this->stock());
        $this->out('A1');
        $this->ri(1, 'PCS', ['A1'])->assertCreated();
        // an item without serial numbers is received as before
        Item::factory()->create(['code' => 'BLT.01', 'description' => 'BAUT', 'is_active' => true, 'manage_sn' => false, 'unit_id' => $this->item->unit_id]);
        $this->ri(5, 'PCS', [], ['kode_barang' => 'BLT.01', 'deskripsi_barang' => 'BAUT'])->assertCreated();
    }

    private function stock(): float
    {
        return (float) DB::table('inventory')->where('item_id', $this->item->id)->sum('actual_qty');
    }

    private function makeReturn(string $noRi, int $riId, float $qty): array
    {
        return $this->postJson('/api/purchase-returns', ['no_ri' => $noRi, 'reason' => 'Rusak', 'photo' => self::PHOTO, 'lines' => [['ri_id' => $riId, 'qty' => $qty]]])->assertCreated()->json('data');
    }

    public function test_a_return_takes_the_goods_and_their_serials_out_when_it_is_sent(): void
    {
        $ri = $this->ri(2, 'BOX', ['A1', 'A2', 'A3', 'A4'])->assertCreated()->json('data');
        $this->travel(1)->minutes();
        $ret = $this->makeReturn($ri['no_ri'], $ri['id'], 1);
        $line = $ret['lines'][0];
        // one BOX of the receipt is 2 PCS of stock
        $this->assertEquals([2, 'PCS', true], [$line['stock_qty'], $line['stock_unit'], $line['manage_sn']]);
        $this->assertSame(4.0, $this->stock(), 'still here until it is sent');

        $send = fn (array $sn) => $this->postJson("/api/purchase-returns/{$ret['id']}/send", ['serials' => [$line['id'] => $sn]]);
        $send(['A1'])->assertStatus(422)->assertJsonValidationErrors("serials.{$line['id']}");
        $send(['A1', 'SALAH'])->assertStatus(422);
        $this->assertSame([4.0, 'DIBUAT'], [$this->stock(), DB::table('purchase_returns')->value('status')], 'nothing left on a refusal');
        $send(['A1', 'A3'])->assertOk()->assertJsonPath('data.status', 'DIKIRIM')->assertJsonPath('data.lines.0.serials', ['A1', 'A3']);
        $this->assertSame([2.0, ['A2', 'A4']], [$this->stock(), $this->inStock()]);
        $send(['A2', 'A4'])->assertStatus(422); // once only
        $this->assertSame(2.0, $this->stock());

        // the recount from Accurate keeps it, and the item's history and serial list say where they went
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $this->assertSame(2.0, \App\Services\Inventory\StockwiseNet::byItem()[$this->item->id]);
        $this->assertContains($ret['number'], array_column($this->getJson("/api/items/{$this->item->id}/history")->assertOk()->json('data'), 'doc_no'));
        $csv = $this->get("/api/export/item-history?item_id={$this->item->id}&format=csv")->assertOk();
        $this->assertStringContainsString($ret['number'], $csv->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $csv->streamedContent() : $csv->getContent());
        $a1 = collect($this->getJson("/api/items/{$this->item->id}/serials")->json('data'))->firstWhere('serial', 'A1');
        $this->assertSame(['OUT', $ret['number']], [$a1['status'], $a1['out_doc']]);

        // repaired and received again
        $this->travel(1)->minutes();
        $this->ri(1, 'PCS', ['A1'])->assertCreated();
        $this->assertEqualsCanonicalizing(['A1', 'A2', 'A4'], $this->inStock());
    }

    public function test_a_return_never_takes_what_is_held_or_gone_and_used_goods_take_nothing(): void
    {
        $plain = Item::factory()->create(['code' => 'BLT.01', 'description' => 'BAUT', 'is_active' => true, 'manage_sn' => false, 'unit_id' => $this->item->unit_id]);
        $ri = $this->ri(5, 'PCS', [], ['kode_barang' => 'BLT.01', 'deskripsi_barang' => 'BAUT'])->assertCreated()->json('data');
        $stock = fn () => (float) DB::table('inventory')->where('item_id', $plain->id)->sum('actual_qty');
        DB::table('inventory')->where('item_id', $plain->id)->update(['reserved_qty' => 3]);
        $ret = $this->makeReturn($ri['no_ri'], $ri['id'], 3);
        $this->postJson("/api/purchase-returns/{$ret['id']}/send")->assertStatus(422)->assertJsonValidationErrors('stock');
        $this->assertSame(5.0, $stock());
        DB::table('inventory')->where('item_id', $plain->id)->update(['reserved_qty' => 2]);
        $this->postJson("/api/purchase-returns/{$ret['id']}/send")->assertOk();
        $this->assertSame(2.0, $stock());

        $used = Ri::create(['no_ri' => 'RI/B', 'sumber' => 'BEKAS', 'divisi' => 'NV', 'tgl_ri' => now()->toDateString(), 'kode_barang' => 'BLT.01', 'deskripsi_barang' => 'BAUT BEKAS', 'kuantitas' => 2, 'satuan' => 'PCS']);
        $back = $this->makeReturn('RI/B', $used->id, 2);
        $this->postJson("/api/purchase-returns/{$back['id']}/send")->assertOk();
        $this->assertSame(2.0, $stock());
    }
}
