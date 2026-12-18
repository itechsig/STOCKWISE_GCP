<?php

namespace Tests\Feature\ItemRequest;

use App\Models\Item;
use App\Models\Npbg;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\SerialStock;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** An item with serial numbers is handed over (its NPBG leaves) only with the serials of those units, from stock. */
class ItemRequestSerialHandoverTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public function test_serials_are_picked_while_verifying_held_and_handed_over(): void
    {
        Cache::flush();
        Storage::fake('local');
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $item = Item::factory()->create(['code' => 'REG.01', 'description' => 'REGULATOR O2', 'is_active' => true, 'manage_sn' => true]);
        $wh = Warehouse::factory()->create();
        app(StockLedgerService::class)->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $wh->id, 'qty' => 3]); // every unit has its serial recorded
        if (DB::getDriverName() === 'mysql') {
            $this->markTestSkipped('makes the Accurate serial tables inside the test transaction: MySQL commits on DDL (runs on PostgreSQL)');
        }
        Schema::create('accurate_serialnumbers', function (Blueprint $t) {
            $t->integer('SNID'); $t->string('SERIALNUMBER'); $t->string('ITEMNO'); $t->date('EXPIREDDATE')->nullable(); $t->integer('SNTYPE')->nullable();
        });
        Schema::create('accurate_snhistory', function (Blueprint $t) {
            $t->integer('ITEMHISTID'); $t->integer('SNID'); $t->decimal('QUANTITY', 18, 4); $t->integer('SNSIGN');
        });
        foreach ([1, 2, 3] as $i) {
            DB::table('accurate_serialnumbers')->insert(['SNID' => $i, 'SERIALNUMBER' => "RG-00{$i}", 'ITEMNO' => 'REG.01', 'SNTYPE' => 1]);
            DB::table('accurate_snhistory')->insert(['ITEMHISTID' => 1, 'SNID' => $i, 'QUANTITY' => 1, 'SNSIGN' => 1]);
        }

        $this->actingAsRole('karyawan', ['name' => 'SITI']);
        $req = $this->postJson('/api/item-requests', ['needed_date' => '2026-12-31', 'divisi' => 'HRD', 'lines' => [['deskripsi_barang' => 'regulator', 'qty' => 2, 'satuan' => 'PCS']]])->assertCreated()->json('data');
        $this->actingAsRole('admin_gudang');
        $process = "/api/item-requests/{$req['id']}/process";
        $lineId = $req['lines'][0]['id'];
        $npbg = ['pelanggan' => 'HRD'];
        // verifying an item with serial numbers: its serials are picked here, one per unit, from stock
        $this->postJson($process, ['lines' => [$lineId => ['item_id' => $item->id]], 'npbg' => $npbg])->assertStatus(422)->assertJsonValidationErrors("lines.{$lineId}.serials");
        $this->postJson($process, ['lines' => [$lineId => ['item_id' => $item->id, 'serials' => ['RG-001', 'RG-404']]], 'npbg' => $npbg])->assertStatus(422);
        $this->postJson($process, ['lines' => [$lineId => ['items' => [['item_id' => $item->id, 'qty' => 2, 'serials' => ['RG-001', 'RG-003']]]]], 'npbg' => $npbg])
            ->assertOk()->assertJsonPath('data.lines.0.serials', ['RG-001', 'RG-003']);
        // held for this request: no other request or NPBG sees them in stock
        $this->assertSame(['RG-002'], array_column(app(SerialStock::class)->available('REG.01'), 'serial'));
        $this->assertSame(['RG-001', 'RG-002', 'RG-003'], array_column(app(SerialStock::class)->available('REG.01', null, $req['id']), 'serial'));
        // the item's serial list: where each one is
        $this->actingAsRole('super_admin');
        $list = $this->getJson("/api/items/{$item->id}/serials")->assertOk()->assertJsonPath('meta.in_stock', 1)->assertJsonPath('meta.held', 2)->json('data');
        $this->assertSame([['RG-002', 'IN_STOCK'], ['RG-001', 'HELD'], ['RG-003', 'HELD']], array_map(fn ($r) => [$r['serial'], $r['status']], $list));
        $this->assertSame($req['number'], $list[1]['request']['number']);
        $this->actingAsRole('manager');
        $this->postJson("/api/item-requests/{$req['id']}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/item-requests/{$req['id']}/approval", ['action' => 'APPROVE'])->assertOk();

        $this->actingAsRole('lapangan_gudang');
        $f = $this->getJson("/api/item-requests/{$req['id']}")->assertOk()->json('data.fulfillments.0');
        $fl = $f['lines'][0];
        // the handover starts with the serials picked while verifying
        $this->assertSame(['REG.01', true, ['RG-001', 'RG-003']], [$fl['kode_barang'], $fl['manage_sn'], $fl['serials']]);
        $this->getJson('/api/approvals')->assertOk()->assertJsonPath('data.0.fulfillments.0.lines.0.manage_sn', true);

        $url = "/api/item-requests/{$req['id']}/fulfillments/{$f['id']}/handover";
        $body = ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Siti'];
        $this->postJson($url, $body + ['serials' => [$fl['id'] => ['RG-001', 'RG-404']]])->assertStatus(422)->assertJsonValidationErrors("serials.{$fl['id']}");
        $this->assertSame('DISIAPKAN', DB::table('item_request_fulfillments')->value('status'), 'nothing handed over on a refusal');

        // nothing sent: the serials picked while verifying go out
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.status', 'SELESAI');
        $this->assertSame('RG-001 ; RG-003', Npbg::sole()->no_seri);
        $this->assertSame(['RG-002'], array_column(app(SerialStock::class)->available('REG.01'), 'serial'));
        $this->actingAsRole('super_admin');
        $out = collect($this->getJson("/api/items/{$item->id}/serials")->assertOk()->assertJsonPath('meta.out', 2)->json('data'))->firstWhere('serial', 'RG-001');
        $this->assertSame(['OUT', Npbg::sole()->no_npbg], [$out['status'], $out['out_doc']]);
    }

    public function test_two_lines_of_one_item_take_no_unknown_serial_when_all_are_recorded(): void
    {
        Cache::flush();
        Storage::fake('local');
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $item = Item::factory()->create(['code' => 'CRD.02', 'description' => 'CRADLE', 'is_active' => true, 'manage_sn' => true]);
        $wh = Warehouse::factory()->create();
        app(StockLedgerService::class)->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $wh->id, 'qty' => 3]);
        \App\Models\Ri::create(['no_ri' => 'RI/T/1', 'sumber' => 'MANUAL', 'divisi' => 'NV', 'tgl_ri' => now()->toDateString(), 'kode_barang' => 'CRD.02', 'deskripsi_barang' => 'CRADLE', 'kuantitas' => 3, 'satuan' => 'PCS', 'no_seri' => 'S1 ; S2 ; S3']);
        $this->travel(1)->minutes();

        $this->actingAsRole('karyawan', ['name' => 'SITI']);
        $asked = fn (string $name) => ['deskripsi_barang' => $name, 'qty' => 1, 'satuan' => 'PCS'];
        $req = $this->postJson('/api/item-requests', ['needed_date' => now()->addDays(7)->toDateString(), 'divisi' => 'HRD', 'lines' => [$asked('cradle'), $asked('cradle cadangan')]])->assertCreated()->json('data');
        $this->actingAsRole('admin_gudang');
        $this->postJson("/api/item-requests/{$req['id']}/process", ['npbg' => ['pelanggan' => 'HRD'], 'lines' => [
            $req['lines'][0]['id'] => ['item_id' => $item->id, 'serials' => ['S1']], $req['lines'][1]['id'] => ['item_id' => $item->id, 'serials' => ['S2']]]])->assertOk();
        foreach (['manager', 'direktur'] as $role) {
            $this->actingAsRole($role);
            $this->postJson("/api/item-requests/{$req['id']}/approval", ['action' => 'APPROVE'])->assertOk();
        }
        $this->actingAsRole('lapangan_gudang');
        $f = $this->getJson("/api/item-requests/{$req['id']}")->assertOk()->json('data.fulfillments.0');
        [$a, $b] = array_column($f['lines'], 'id');
        $hand = fn (string $x, string $y) => $this->postJson("/api/item-requests/{$req['id']}/fulfillments/{$f['id']}/handover",
            ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Siti', 'serials' => [$a => [$x], $b => [$y]]]);
        $hand('S1', 'SALAH')->assertStatus(422)->assertJsonValidationErrors("serials.{$b}");
        $hand('S1', 's1')->assertStatus(422)->assertJsonValidationErrors("serials.{$b}");
        $hand('S1', 'S3')->assertOk()->assertJsonPath('data.status', 'SELESAI');
        $this->assertSame(['S2'], array_column(app(SerialStock::class)->available('CRD.02'), 'serial'));
    }

    public function test_old_stock_without_recorded_serials_goes_out_with_those_typed_from_the_label(): void
    {
        Cache::flush();
        Storage::fake('local');
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $item = Item::factory()->create(['code' => 'CRD.01', 'description' => 'CRADLE', 'is_active' => true, 'manage_sn' => true]);
        $wh = Warehouse::factory()->create();
        app(StockLedgerService::class)->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $wh->id, 'qty' => 5]);

        $handover = function (array $tries, array $serials) use ($item) {
            $this->actingAsRole('karyawan', ['name' => 'SITI']);
            $req = $this->postJson('/api/item-requests', ['needed_date' => now()->addDays(7)->toDateString(), 'divisi' => 'HRD', 'lines' => [['deskripsi_barang' => 'cradle', 'qty' => 2, 'satuan' => 'PCS']]])->assertCreated()->json('data');
            $this->actingAsRole('admin_gudang');
            $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$req['lines'][0]['id'] => ['item_id' => $item->id]], 'npbg' => ['pelanggan' => 'HRD'], 'allow_duplicate' => true])->assertOk();
            foreach (['manager', 'direktur'] as $role) {
                $this->actingAsRole($role);
                $this->postJson("/api/item-requests/{$req['id']}/approval", ['action' => 'APPROVE'])->assertOk();
            }
            $this->actingAsRole('lapangan_gudang');
            $f = $this->getJson("/api/item-requests/{$req['id']}")->assertOk()->json('data.fulfillments.0');
            $fl = $f['lines'][0]['id'];
            $url = "/api/item-requests/{$req['id']}/fulfillments/{$f['id']}/handover";
            $body = ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Siti'];
            foreach ($tries as $bad) {
                $this->postJson($url, $body + ['serials' => [$fl => $bad]])->assertStatus(422)->assertJsonValidationErrors("serials.{$fl}");
            }
            $this->postJson($url, $body + ['serials' => [$fl => $serials]])->assertOk()->assertJsonPath('data.status', 'SELESAI');
        };

        // one per unit, each once, no separator inside
        $handover([[], ['C-1'], ['C-1', 'c-1'], ['C-1', 'C;2']], ['C-1', 'C-2']);
        $this->assertSame('C-1 ; C-2', Npbg::sole()->no_seri);
        // one that went out cannot go out again
        $handover([['c-2', 'C-3']], ['C-3', 'C-4']);
        $this->assertSame('C-3 ; C-4', Npbg::latest('id')->first()->no_seri);
    }
}
