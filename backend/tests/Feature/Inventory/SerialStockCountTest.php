<?php

namespace Tests\Feature\Inventory;

use App\Models\Item;
use App\Models\ItemUnitConversion;
use App\Models\PurchaseReturn;
use App\Models\Ri;
use App\Models\Site;
use App\Models\StockOpnameItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\AccurateDerivedAnalysis;
use App\Services\SerialStock;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What a count or an adjustment does to serial numbers, that a count survives a refresh from Accurate's qty, that a manual
 * receipt reads its unit as written (PACK = PCK) and refuses one the master does not know, and a return's replacement goods.
 */
class SerialStockCountTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private Warehouse $wh;

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $this->artisan('stockwise:seed-uom');
        $this->wh = Warehouse::factory()->create(['site_id' => Site::factory()->create()->id]);
        foreach (['creator' => 'admin_gudang', 'poster' => 'admin_gudang', 'manager' => 'manager', 'counter' => 'anak_gudang', 'direktur' => 'direktur', 'super' => 'super_admin'] as $k => $role) {
            $this->u[$k] = User::factory()->create(['name' => ucfirst($k), 'is_active' => true]);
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
        return Item::factory()->create(['code' => $code, 'description' => "BARANG {$code}", 'is_active' => true, 'manage_sn' => $sn,
            'unit_id' => Unit::firstWhere('code', 'PCS')->id, 'accurate_qty_onhand' => 0]);
    }

    private function receive(Item $item, float $qty, array $serials = [], array $x = []): \Illuminate\Testing\TestResponse
    {
        return $this->as('super')->postJson('/api/ri', $x + ['sumber' => 'MANUAL', 'divisi' => 'NV', 'kode_barang' => $item->code, 'deskripsi_barang' => $item->description,
            'kuantitas' => $qty, 'satuan' => 'PCS', 'serials' => $serials, 'photos' => [self::PNG], 'allow_duplicate' => true]);
    }

    private function stock(Item $item): float
    {
        return (float) DB::table('inventory')->where('item_id', $item->id)->sum('actual_qty');
    }

    /** @return list<string> */
    private function inStock(Item $item): array
    {
        return array_column(app(SerialStock::class)->available($item->code), 'serial');
    }

    public function test_a_manual_receipt_reads_its_unit_as_written_and_refuses_one_the_master_does_not_know(): void
    {
        foreach (['PCK' => 10, 'PACK' => 10, 'PAK' => 10, 'BOX' => 10] as $unit => $made) {
            $item = $this->item("U.{$unit}");
            foreach (['PCK', 'BOX'] as $c) {
                ItemUnitConversion::create(['item_id' => $item->id, 'unit_id' => Unit::firstWhere('code', $c)->id, 'ratio' => 10]);
            }
            $this->receive($item, 1, [], ['satuan' => $unit])->assertCreated();
            $this->assertSame((float) $made, $this->stock($item), $unit);
        }
        $this->assertSame('PCK', Ri::where('kode_barang', 'U.PACK')->value('satuan')); // kept as the master's unit
        $item = $this->item('U.KOLI');
        $this->receive($item, 1, [], ['satuan' => 'KOLI'])->assertStatus(422)->assertJsonValidationErrors('satuan');
        $this->assertSame(0.0, $this->stock($item));
        // an item not in Master Barang is free text, as before
        $this->as('super')->postJson('/api/ri', ['sumber' => 'MANUAL', 'divisi' => 'NV', 'deskripsi_barang' => 'BARANG LAIN', 'kuantitas' => 1, 'satuan' => 'KOLI', 'photos' => [self::PNG]])->assertCreated();
    }

    public function test_an_adjustment_down_says_which_serials_are_gone_and_its_reversal_brings_them_back(): void
    {
        $item = $this->item('SN.1', true);
        $this->receive($item, 3, ['A1', 'A2', 'A3'])->assertCreated();
        $doc = fn (float $actual) => $this->as('creator')->postJson('/api/stock-adjustments', ['adjustment_date' => now()->toDateString(), 'warehouse_id' => DB::table('inventory')->where('item_id', $item->id)->value('warehouse_id'),
            'reason' => 'LOST', 'notes' => 'hilang', 'lines' => [['item_id' => $item->id, 'actual_qty' => $actual]]])->assertCreated()->json('data');
        $approve = function (int $id) {
            $this->as('creator')->postJson("/api/stock-adjustments/{$id}/submit")->assertOk();
            $this->as('manager')->postJson("/api/stock-adjustments/{$id}/approve")->assertOk();
        };
        $d = $doc(1);
        $approve($d['id']);
        $line = $d['items'][0]['id'];
        $this->assertTrue($d['items'][0]['manage_sn']);
        // every unit has its serial recorded: the two gone are named, from those in stock
        $this->as('poster')->postJson("/api/stock-adjustments/{$d['id']}/post")->assertStatus(422)->assertJsonValidationErrors("serials.{$line}");
        $this->postJson("/api/stock-adjustments/{$d['id']}/post", ['serials' => [$line => ['A1', 'X9']]])->assertStatus(422);
        $this->assertSame(3.0, $this->stock($item));
        $this->postJson("/api/stock-adjustments/{$d['id']}/post", ['serials' => [$line => ['A1', 'A2']]])->assertOk()
            ->assertJsonPath('data.status', 'POSTED')->assertJsonPath('data.items.0.serials', ['A1', 'A2']);
        $this->assertSame([1.0, ['A3']], [$this->stock($item), $this->inStock($item)]);
        $this->assertSame(0, app(SerialStock::class)->unrecorded('SN.1'));

        // the reversal: the same units back, with their serials
        $rev = $this->as('creator')->postJson("/api/stock-adjustments/{$d['id']}/reverse", ['reason' => 'ketemu'])->assertCreated()->json('data');
        $approve($rev['id']);
        $this->as('poster')->postJson("/api/stock-adjustments/{$rev['id']}/post")->assertOk();
        $this->assertSame([3.0, ['A1', 'A2', 'A3']], [$this->stock($item), $this->inStock($item)]);
    }

    public function test_units_without_a_recorded_serial_may_go_unnamed_and_one_written_off_can_be_typed_when_found(): void
    {
        $item = $this->item('SN.2', true);
        $this->receive($item, 2, ['B1', 'B2'])->assertCreated();
        // 2 more units of old stock, no serial recorded
        $this->as('super')->postJson('/api/ri', ['sumber' => 'MANUAL', 'divisi' => 'NV', 'kode_barang' => 'X', 'deskripsi_barang' => 'x', 'kuantitas' => 1, 'photos' => [self::PNG]]);
        app(\App\Services\Inventory\StockLedgerService::class)->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $this->wh->id, 'qty' => 2]);
        $whId = DB::table('inventory')->where('item_id', $item->id)->orderBy('id')->value('warehouse_id');
        $d = $this->as('creator')->postJson('/api/stock-adjustments', ['adjustment_date' => now()->toDateString(), 'warehouse_id' => $whId, 'reason' => 'LOST', 'notes' => 'x',
            'lines' => [['item_id' => $item->id, 'actual_qty' => (float) DB::table('inventory')->where(['item_id' => $item->id, 'warehouse_id' => $whId])->value('actual_qty') - 3]]])->assertCreated()->json('data');
        $this->as('creator')->postJson("/api/stock-adjustments/{$d['id']}/submit")->assertOk();
        $this->as('manager')->postJson("/api/stock-adjustments/{$d['id']}/approve")->assertOk();
        $line = $d['items'][0]['id'];
        // 3 gone, 2 of them may be the unrecorded ones: at least 1 serial
        $this->as('poster')->postJson("/api/stock-adjustments/{$d['id']}/post", ['serials' => [$line => []]])->assertStatus(422);
        $this->postJson("/api/stock-adjustments/{$d['id']}/post", ['serials' => [$line => ['B1']]])->assertOk();
        $this->assertSame([1.0, ['B2'], 0], [$this->stock($item), $this->inStock($item), app(SerialStock::class)->unrecorded('SN.2')]);
        // B1 turns up again (found, stock +1): its label can be typed at a handover, B2 is still the recorded one
        app(\App\Services\Inventory\StockLedgerService::class)->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $whId, 'qty' => 1]);
        $this->assertSame(['B1'], app(SerialStock::class)->pick('SN.2', 1, ['B1'], allowTyped: true));
    }

    public function test_an_opname_counted_short_names_the_gone_serials_and_its_result_survives_a_refresh(): void
    {
        $item = $this->item('SN.3', true);
        $plain = $this->item('OP.1');
        $this->receive($item, 3, ['C1', 'C2', 'C3'])->assertCreated();
        $this->receive($plain, 5)->assertCreated();
        $whId = DB::table('inventory')->where('item_id', $item->id)->value('warehouse_id');
        $this->as('creator');
        $id = $this->postJson('/api/stock-opnames/orders', ['scheduled_date' => now()->toDateString(), 'warehouse_id' => $whId, 'scope' => 'SELECTED', 'item_ids' => [$item->id, $plain->id]])->assertCreated()->json('data.id');
        $this->postJson("/api/stock-opnames/{$id}/confirm")->assertOk();
        $this->as('counter')->postJson("/api/stock-opnames/{$id}/start-counting")->assertOk();
        $line = fn (Item $i) => StockOpnameItem::where(['stock_opname_id' => $id, 'item_id' => $i->id])->value('id');
        $this->postJson("/api/stock-opnames/{$id}/lines/{$line($item)}/count", ['physical_qty' => 2])->assertOk();
        $this->postJson("/api/stock-opnames/{$id}/lines/{$line($plain)}/count", ['physical_qty' => 3])->assertOk();
        $this->postJson("/api/stock-opnames/{$id}/finish-counting")->assertOk();
        $this->as('creator')->postJson("/api/stock-opnames/{$id}/review-decisions", ['decisions' => [['id' => $line($item), 'decision' => 'ACCEPT', 'note' => 'x'], ['id' => $line($plain), 'decision' => 'ACCEPT', 'note' => 'x']]])->assertOk();
        $this->postJson("/api/stock-opnames/{$id}/request-approval")->assertOk();

        $this->as('direktur')->postJson("/api/stock-opnames/{$id}/approve")->assertStatus(422);
        $this->assertSame(3.0, $this->stock($item));
        $this->postJson("/api/stock-opnames/{$id}/approve", ['serials' => [$line($item) => ['C2']]])->assertOk();
        $this->assertSame([2.0, ['C1', 'C3'], 3.0], [$this->stock($item), $this->inStock($item), $this->stock($plain)]);

        // following Accurate's qty keeps what the count found
        app(AccurateDerivedAnalysis::class)->run();
        $this->assertSame([2.0, 3.0], [$this->stock($item), $this->stock($plain)]);
    }

    public function test_replacement_goods_of_a_sent_return_are_received_against_it_and_close_it(): void
    {
        $item = $this->item('RT.1');
        $ri = $this->receive($item, 5, [], ['vendor' => 'PT MAJU'])->assertCreated()->json('data');
        $this->as('super');
        $ret = $this->postJson('/api/purchase-returns', ['no_ri' => $ri['no_ri'], 'reason' => 'Rusak', 'photo' => self::PNG, 'lines' => [['ri_id' => $ri['id'], 'qty' => 3]]])->assertCreated()->json('data');
        $lineId = $ret['lines'][0]['id'];
        $replace = fn (float $qty) => $this->receive($item, $qty, [], ['purchase_return_line_id' => $lineId, 'vendor' => null]);

        $replace(1)->assertStatus(422); // not sent yet
        $this->postJson("/api/purchase-returns/{$ret['id']}/send")->assertOk();
        $this->assertSame(2.0, $this->stock($item));
        $replace(4)->assertStatus(422)->assertJsonValidationErrors('kuantitas');
        $first = $replace(2)->assertCreated()->json('data');
        $this->assertSame(['PT MAJU', 'MANUAL'], [Ri::find($first['id'])->vendor, Ri::find($first['id'])->sumber]);
        $this->getJson("/api/purchase-returns/{$ret['id']}")->assertJsonPath('data.status', 'DIKIRIM')->assertJsonPath('data.lines.0.replaced_qty', 2);
        $second = $replace(1)->assertCreated()->json('data');
        $done = PurchaseReturn::find($ret['id']);
        $this->assertSame(['SELESAI', "{$first['no_ri']}, {$second['no_ri']}", 5.0], [$done->status, $done->resolution_ref, $this->stock($item)]);
        $replace(1)->assertStatus(422);
    }
}
