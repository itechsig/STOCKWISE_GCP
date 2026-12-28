<?php

namespace Tests\Feature\ItemRequest;

use App\Models\Item;
use App\Models\ItemRequest;
use App\Models\Npbg;
use App\Models\PpbDraft;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\Inventory\StockwiseNet;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Request Barang → admin gudang verifies (item + qty, no NPBG/PPB choice) → Manager → Direktur (may change
 * qty / send back) → the system gives from the stock (NPBG, maybe partial) and buys the rest (Draft PPB) →
 * serah terima each time; later deliveries by Gudang (NPBG lanjutan) → Selesai.
 */
class ItemRequestApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    /** 1×1 PNG */
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private Item $item;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $this->item = Item::factory()->create(['code' => 'ATK.0001', 'description' => 'KERTAS HVS A4 70 GSM', 'is_active' => true]);
        $this->warehouse = Warehouse::factory()->create();
    }

    private function stock(float $qty): void
    {
        app(StockLedgerService::class)->record(['type' => 'STOCK_IN', 'item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'qty' => $qty]);
    }

    private function onHand(): float
    {
        return (float) DB::table('inventory')->where('item_id', $this->item->id)->sum('actual_qty');
    }

    /** held for prepared NPBG, until their serah terima */
    private function held(): float
    {
        return (float) DB::table('inventory')->where('item_id', $this->item->id)->sum('reserved_qty');
    }

    /** A request of $qty that admin gudang verified (the master item, proposed qty) → waiting for the Manager. */
    private function verifiedRequest(float $qty = 10, ?float $proposed = null): array
    {
        $karyawan = $this->actingAsRole('karyawan', ['name' => 'SITI']);
        $req = $this->postJson('/api/item-requests', ['needed_date' => '2026-12-31', 'divisi' => 'HRD', 'lines' => [['deskripsi_barang' => 'kertas hvs a4', 'qty' => $qty, 'satuan' => 'RIM']]])
            ->assertCreated()->json('data');
        $this->actingAsRole('admin_gudang');
        $this->postJson("/api/item-requests/{$req['id']}/process", [
            'lines' => [$req['lines'][0]['id'] => ['item_id' => $this->item->id, 'qty' => $proposed, 'reason' => $proposed !== null && $proposed < $qty ? 'uji: diberi kurang' : null]],
            'npbg' => ['pelanggan' => 'HRD'],
        ])->assertOk()->assertJsonPath('data.status', 'APPROVAL_MANAGER')->assertJsonPath('data.status_label', 'Persetujuan Manajer');
        $this->assertSame(0, Npbg::count(), 'nothing is issued before the approval');

        return [$req['id'], $karyawan, $req['lines'][0]['id']];
    }

    private function approveBoth(int $id): array
    {
        $this->actingAsRole('manager', ['name' => 'PAK MANAGER']);
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE'])->assertOk()->assertJsonPath('data.status', 'APPROVAL_DIREKTUR');
        $this->actingAsRole('direktur');

        return $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE'])->assertOk()->json('data');
    }

    /** Gudang fixes the quantities ($handed: less than prepared) → SIAP, then the serah terima. */
    private function handover(int $id, int $fulfillmentId, array $handed = []): array
    {
        // one step: the quantities really handed over go with the serah terima
        return $this->postJson("/api/item-requests/{$id}/fulfillments/{$fulfillmentId}/handover",
            ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Siti', 'handed' => $handed, 'reasons' => array_map(fn () => 'uji kurang', $handed)])->assertOk()->json('data');
    }

    public function test_enough_stock_the_system_makes_one_npbg_of_all(): void
    {
        $this->stock(20);
        [$id, $karyawan, $lineId] = $this->verifiedRequest(10, 6);

        $this->actingAsRole('karyawan');
        $this->getJson('/api/approvals')->assertForbidden();
        $this->actingAsRole('manager');
        $shown = $this->getJson("/api/item-requests/{$id}")->assertOk()->assertJsonPath('data.can_approve', true)->json('data');
        $this->assertSame(['done', 'done', 'current', 'todo', 'todo'], array_column($shown['timeline'], 'state'));
        $this->assertSame([10.0, 6.0], [(float) $shown['lines'][0]['qty'], (float) $shown['lines'][0]['approved_qty']]);
        // the approver does not change quantities (admin revises them after "Kembalikan")
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE', 'quantities' => [$lineId => 5]])->assertStatus(422)->assertJsonValidationErrors('quantities');

        $done = $this->approveBoth($id);
        // approved → NPBG of 6 from stock; Gudang prepares and hands it over in one step
        $this->assertSame(['DISIAPKAN', 'DISIAPKAN', 'Siapkan & serah terima gudang'], [$done['status'], $done['lines'][0]['line_status'], $done['status_label']]);
        // the stock (Master Produk) stays until the serah terima: the 6 are only held for this request
        $this->assertSame([20.0, 6.0], [$this->onHand(), $this->held()], 'the stock leaves with the serah terima, not before');
        $this->actingAsRole('lapangan_gudang');
        $this->getJson('/api/approvals')->assertJsonPath('data.0.lines.0.on_hand', 20)->assertJsonPath('data.0.lines.0.available', 14);
        $this->assertSame(['HRD', 6.0], [Npbg::sole()->pelanggan, (float) Npbg::sole()->kuantitas]);
        $this->assertSame(0, PpbDraft::count());

        $this->actingAsRole('lapangan_gudang', ['name' => 'JOKO']);
        // one step at Gudang: the prepared NPBG is handed over straight away (quantities fixed in the serah terima)
        $ready = $this->getJson("/api/item-requests/{$id}")->assertOk()->assertJsonPath('data.can_handover', true)->json('data');
        $this->assertArrayNotHasKey('can_confirm', $ready);
        $this->actingAsRole('lapangan_gudang');
        $this->getJson('/api/approvals')->assertJsonPath('data.0.can_handover', true)->assertJsonPath('data.0.fulfillments.0.lines.0.qty', 6);
        $this->postJson("/api/item-requests/{$id}/fulfillments/{$ready['fulfillments'][0]['id']}/handover", ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Siti',
            'handed' => [$ready['fulfillments'][0]['lines'][0]['id'] => 0]])->assertStatus(422); // nothing handed over
        $this->postJson("/api/item-requests/{$id}/fulfillments/{$ready['fulfillments'][0]['id']}/handover", ['photo' => self::PNG, 'received_by' => 'Siti'])->assertStatus(422);
        $done = $this->handover($id, $ready['fulfillments'][0]['id']);
        $this->assertSame(['SELESAI', 'SELESAI', 6.0, 0.0], [$done['status'], $done['lines'][0]['line_status'], (float) $done['lines'][0]['fulfilled_qty'], (float) $done['lines'][0]['remaining']]);
        // the list: approved 6 / handed over 6
        $this->actingAsRole('admin_gudang');
        $this->assertEquals(['qty' => 6, 'done' => 6], array_intersect_key($this->getJson('/api/item-requests')->json('data.0.progress.0'), ['qty' => 0, 'done' => 0]));
        $this->actingAsRole('lapangan_gudang');
        $this->assertSame([14.0, 0.0], [$this->onHand(), $this->held()], 'handed over: out of the stock now');
        $this->assertSame(['done'], array_values(array_unique(array_column($done['timeline'], 'state'))));
        $this->get("/api/item-requests/{$id}/fulfillments/{$done['fulfillments'][0]['id']}/file/signature")->assertOk();

        $this->actingAs($karyawan, 'sanctum');
        $this->get("/api/item-requests/{$id}/fulfillments/{$done['fulfillments'][0]['id']}/file/handover")->assertOk();
        $this->actingAsRole('karyawan');
        $this->get("/api/item-requests/{$id}/fulfillments/{$done['fulfillments'][0]['id']}/file/handover")->assertForbidden();
    }

    public function test_the_requesters_item_name_stays_to_the_end_the_npbg_uses_the_master_item(): void
    {
        $this->stock(20);
        $karyawan = $this->actingAsRole('karyawan', ['name' => 'SITI']);
        $req = $this->postJson('/api/item-requests', ['needed_date' => '2026-12-31', 'lines' => [['deskripsi_barang' => 'kertas putih buat print', 'qty' => 4, 'satuan' => 'lembar']]])->json('data');
        $lineId = $req['lines'][0]['id'];
        $this->actingAsRole('admin_gudang');
        // picking the master item: the line takes its code and unit, its name stays what the requester wrote
        $picked = $this->putJson("/api/item-requests/{$req['id']}/lines/{$lineId}/match", ['item_id' => $this->item->id])->assertOk()->json('data.lines.0');
        $this->assertSame(['kertas putih buat print', 'ATK.0001', 'KERTAS HVS A4 70 GSM'], [$picked['deskripsi_barang'], $picked['kode_barang'], $picked['item_description']]);
        $this->assertNotEmpty($picked['recommendations'], 'recommendations still come from what was asked');
        // only an active Master Produk item goes to approval
        $this->item->update(['is_active' => false]);
        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['item_id' => $this->item->id, 'qty' => 3]]])->assertStatus(422)->assertJsonValidationErrors("lines.{$lineId}.item_id");
        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['item_id' => 999999, 'qty' => 3]]])->assertStatus(422)->assertJsonValidationErrors("lines.{$lineId}.item_id");
        $this->item->update(['is_active' => true]);
        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['item_id' => $this->item->id, 'qty' => 3, 'reason' => 'uji']]])->assertOk();
        $done = $this->approveBoth($id = $req['id'], [$lineId => 3]);
        $this->actingAsRole('lapangan_gudang');
        $f = $this->getJson("/api/item-requests/{$id}")->json('data.fulfillments.0');
        $done = $this->handover($id, $f['id']);
        $notes = collect($done['approval_log'])->pluck('note')->filter()->implode(' | ');
        $this->assertStringContainsString('kertas putih buat print', $notes);
        // the NPBG is the warehouse's document: the Master Produk item
        $this->assertSame('KERTAS HVS A4 70 GSM', Npbg::sole()->deskripsi_barang);
        // the requester follows it under their own words
        $this->actingAs($karyawan, 'sanctum');
        $token = $this->getJson("/api/item-requests/{$id}")->json('data.track_token');
        $this->getJson("/api/public/request-status?tokens={$token}")->assertJsonPath('data.0.lines.0.deskripsi_barang', 'kertas putih buat print');
    }

    public function test_lines_matched_before_are_converted_and_only_system_notes_renamed(): void
    {
        [$id, , $lineId] = $this->verifiedRequest(5);
        // as a line matched before the change: the requester's text on it, a system note and a person's note naming it
        DB::table('item_request_lines')->where('id', $lineId)->update(['deskripsi_barang' => 'kertas hvs a4', 'deskripsi_peminta' => null]);
        DB::table('item_request_approvals')->insert([
            ['item_request_id' => $id, 'stage' => 'GUDANG', 'action' => 'FULFILL', 'note' => 'NPBG X (#1): kertas hvs a4 3 RIM', 'user_name' => 'Sistem', 'created_at' => now()],
            ['item_request_id' => $id, 'stage' => 'MANAGER', 'action' => 'APPROVE', 'note' => 'kertas hvs a4 yang bagus ya', 'user_name' => 'PAK', 'created_at' => now()],
        ]);
        (require database_path('migrations/2026_10_26_090000_item_request_lines_validated_name.php'))->up();
        $line = DB::table('item_request_lines')->find($lineId);
        $this->assertSame(['KERTAS HVS A4 70 GSM', 'kertas hvs a4'], [$line->deskripsi_barang, $line->deskripsi_peminta]);
        $notes = DB::table('item_request_approvals')->where('item_request_id', $id)->pluck('note')->filter()->values()->all();
        $this->assertContains('NPBG X (#1): KERTAS HVS A4 70 GSM 3 RIM', $notes);
        $this->assertContains('kertas hvs a4 yang bagus ya', $notes);
    }

    public function test_less_than_asked_needs_a_reason_and_everyone_sees_the_admin_notes(): void
    {
        $this->stock(10);
        $this->actingAsRole('karyawan', ['name' => 'SITI']);
        $req = $this->postJson('/api/item-requests', ['needed_date' => '2026-12-31', 'divisi' => 'HRD', 'lines' => [['deskripsi_barang' => 'kertas hvs a4', 'qty' => 10, 'satuan' => 'RIM']]])->assertCreated()->json('data');
        $lineId = $req['lines'][0]['id'];
        $this->actingAsRole('admin_gudang');
        // 9 of 10 (1 kept in stock) without a reason: refused
        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['item_id' => $this->item->id, 'qty' => 9]]])
            ->assertStatus(422)->assertJsonValidationErrors("lines.{$lineId}.reason");
        $data = $this->postJson("/api/item-requests/{$req['id']}/process", [
            'lines' => [$lineId => ['item_id' => $this->item->id, 'qty' => 9, 'reason' => 'Sisa 1 untuk cadangan gudang']],
            'note' => 'Diambil di gudang lantai 1',
        ])->assertOk()->json('data');
        $this->assertSame(['Sisa 1 untuk cadangan gudang', 'Diambil di gudang lantai 1', 9.0], [$data['lines'][0]['short_reason'], $data['verify_note'], (float) $data['lines'][0]['approved_qty']]);

        // the approvers see both
        $this->actingAsRole('manager');
        $row = collect($this->getJson('/api/approvals')->assertOk()->json('data'))->firstWhere('id', $req['id']);
        $this->assertSame(['Diambil di gudang lantai 1', 'Sisa 1 untuk cadangan gudang'], [$row['verify_note'], $row['lines'][0]['short_reason']]);
        // and the requester on the status page (no account)
        $token = ItemRequest::find($req['id'])->track_token;
        $pub = $this->getJson('/api/public/request-status?tokens='.$token)->assertOk()->json('data.0');
        $this->assertSame(['Diambil di gudang lantai 1', 'Sisa 1 untuk cadangan gudang'], [$pub['verify_note'], $pub['lines'][0]['short_reason']]);
    }

    public function test_gudang_hands_over_the_whole_npbg_never_part_of_it(): void
    {
        $this->stock(20);
        [$id] = $this->verifiedRequest(6);
        $this->approveBoth($id);
        $this->actingAsRole('lapangan_gudang', ['name' => 'JOKO']);
        $f = $this->getJson("/api/item-requests/{$id}")->json('data.fulfillments.0');
        $fl = $f['lines'][0]['id'];

        // 4 of the 6 prepared, even with a reason: refused, nothing leaves the stock
        $this->postJson("/api/item-requests/{$id}/fulfillments/{$f['id']}/handover", ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Siti',
            'handed' => [$fl => 4], 'drop' => [$fl], 'reasons' => [$fl => 'Peminta cukup 4']])->assertStatus(422)->assertJsonValidationErrors("handed.{$fl}");
        $this->assertSame(20.0, $this->onHand());
        // the whole NPBG: done
        $done = $this->handover($id, $f['id']);
        $this->assertSame(['SELESAI', 6.0, 0.0], [$done['status'], (float) $done['lines'][0]['fulfilled_qty'], (float) $done['lines'][0]['remaining']]);
        $this->assertSame(14.0, $this->onHand());
        $this->assertStringContainsString('diserahkan ke Siti', collect($done['approval_log'])->firstWhere('stage', 'SERAH_TERIMA')['note']);
    }

    public function test_picked_up_by_a_representative_gudang_scans_the_requesters_one_time_code(): void
    {
        $this->stock(20);
        [$id, $karyawan] = $this->verifiedRequest(6);
        $this->approveBoth($id);

        // only the requester names a representative; they see the code + QR text, Gudang never reads it
        $this->actingAsRole('karyawan');
        $this->postJson("/api/item-requests/{$id}/proxy", ['name' => 'Budi'])->assertForbidden();
        \Laravel\Sanctum\Sanctum::actingAs($karyawan);
        // the representative comes from data pekerja (active), suggested while typing
        foreach (['Andi', 'Budi Santoso', 'Budiman'] as $n) {
            \App\Models\Employee::create(['name' => $n, 'is_active' => true]);
        }
        \App\Models\Employee::create(['name' => 'Budi Lama', 'is_active' => false]);
        $this->assertSame(['Budi Santoso', 'Budiman'], array_column($this->getJson("/api/item-requests/{$id}/proxy-people?q=bud")->assertOk()->json('data'), 'name'));
        $this->postJson("/api/item-requests/{$id}/proxy", ['name' => 'Orang Asing'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson("/api/item-requests/{$id}/proxy", ['name' => 'Budi Lama'])->assertStatus(422);
        $old = $this->postJson("/api/item-requests/{$id}/proxy", ['name' => 'Andi'])->assertOk()->json('data.proxy');
        $proxy = $this->postJson("/api/item-requests/{$id}/proxy", ['name' => '  Budi   Santoso '])->assertOk()->json('data.proxy');
        $this->assertSame('Budi Santoso', $proxy['name']);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $proxy['code']);
        $this->assertSame('STOCKWISE-WAKIL:'.$proxy['code'], $proxy['qr']);

        $this->actingAsRole('lapangan_gudang', ['name' => 'JOKO']);
        $data = $this->getJson("/api/item-requests/{$id}")->assertOk()->json('data');
        $this->assertSame('Budi Santoso', $data['proxy']['name']);
        $this->assertArrayNotHasKey('code', $data['proxy'], 'Gudang scans the code, never reads it');
        $this->assertSame('Budi Santoso', $this->getJson('/api/approvals')->json('data.0.proxy.name'));
        $f = $data['fulfillments'][0];
        $body = fn (string $code) => ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'x', 'proxy_code' => $code];

        // the replaced code, a wrong one: refused, nothing leaves the stock
        if ($old['code'] !== $proxy['code']) {
            $this->postJson("/api/item-requests/{$id}/fulfillments/{$f['id']}/handover", $body($old['code']))->assertStatus(422)->assertJsonValidationErrors('proxy_code');
        }
        $this->postJson("/api/item-requests/{$id}/fulfillments/{$f['id']}/handover", $body('000000' === $proxy['code'] ? '111111' : '000000'))->assertStatus(422);
        $this->assertSame(20.0, $this->onHand());

        // the scanned QR: handed over to the representative, the code used up
        $done = $this->postJson("/api/item-requests/{$id}/fulfillments/{$f['id']}/handover", $body($proxy['qr']))->assertOk()->json('data');
        $this->assertSame('SELESAI', $done['status']);
        $this->assertSame('Budi Santoso (wakil SITI)', $done['fulfillments'][0]['received_by']);
        $this->assertStringContainsString('kode wakil terverifikasi', collect($done['approval_log'])->firstWhere('stage', 'SERAH_TERIMA')['note']);
        $this->assertNull($done['proxy'], 'used once');
        $this->assertSame(14.0, $this->onHand());

        // done: no representative any more (the requester's status page says so too)
        \Laravel\Sanctum\Sanctum::actingAs($karyawan);
        $this->postJson("/api/item-requests/{$id}/proxy", ['name' => 'Citra'])->assertStatus(422);
        $token = \App\Models\ItemRequest::find($id)->track_token;
        $this->assertFalse($this->getJson("/api/public/request-status?tokens={$token}")->json('data.0.can_proxy'));
    }

    public function test_the_status_page_names_a_representative_and_can_take_it_back(): void
    {
        $this->stock(20);
        [$id] = $this->verifiedRequest(6);
        $token = \App\Models\ItemRequest::find($id)->track_token;
        \App\Models\Employee::create(['name' => 'Budi', 'is_active' => true]);
        $this->getJson('/api/public/request-status/proxy-people?token='.str_repeat('x', 32).'&q=bud')->assertNotFound();
        $this->assertSame([['name' => 'Budi', 'divisi' => null]], $this->getJson("/api/public/request-status/proxy-people?token={$token}&q=BUD")->assertOk()->json('data'));
        $this->postJson('/api/public/request-status/proxy', ['token' => $token, 'name' => 'Zaki'])->assertStatus(422);
        $this->postJson('/api/public/request-status/proxy', ['token' => 'x', 'name' => 'Budi'])->assertStatus(422);
        $made = $this->postJson('/api/public/request-status/proxy', ['token' => $token, 'name' => 'Budi'])->assertOk()->json('data');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $made['code']);
        $this->assertSame($made['code'], $this->getJson("/api/public/request-status?tokens={$token}")->json('data.0.proxy.code'));
        $this->deleteJson("/api/public/request-status/proxy?token={$token}")->assertOk();
        $this->assertNull($this->getJson("/api/public/request-status?tokens={$token}")->json('data.0.proxy'));
    }

    public function test_one_requested_item_met_by_two_master_items_the_shortage_goes_to_draft_ppb(): void
    {
        // "buku" 10: buku Sidu has 6 in stock, buku Sinar none — verification is only which item and how many
        $this->stock(6); // the setUp item = buku Sidu here
        $sinar = Item::factory()->create(['code' => 'ATK.0002', 'description' => 'BUKU SINAR', 'is_active' => true]);
        $this->actingAsRole('karyawan', ['name' => 'SITI']);
        $req = $this->postJson('/api/item-requests', ['needed_date' => '2026-12-31', 'divisi' => 'HRD', 'lines' => [['deskripsi_barang' => 'buku', 'qty' => 10, 'satuan' => 'PCS']]])->assertCreated()->json('data');
        $lineId = $req['lines'][0]['id'];
        $this->actingAsRole('admin_gudang');
        // more than asked in total: refused; the same item twice: refused
        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['items' => [['item_id' => $this->item->id, 'qty' => 8], ['item_id' => $sinar->id, 'qty' => 4]]]]])
            ->assertStatus(422);
        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['items' => [['item_id' => $sinar->id, 'qty' => 5], ['item_id' => $sinar->id, 'qty' => 5]]]]])
            ->assertStatus(422);
        // Sidu 8 (more than its stock of 6 — allowed: the rest is bought) + Sinar 2
        $data = $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['items' => [['item_id' => $this->item->id, 'qty' => 8], ['item_id' => $sinar->id, 'qty' => 2]]]]])
            ->assertOk()->assertJsonPath('data.status', 'APPROVAL_MANAGER')->json('data');
        // the approvers see who in the warehouse picked them
        $this->actingAsRole('manager');
        $this->assertSame('ADMIN', $this->getJson('/api/approvals')->assertOk()->json('data.0.verified_step.stage'));
        // two lines, both still "buku" in the requester's words, the master item beside it
        $this->assertSame([['buku', 'ATK.0001', 8.0], ['buku', 'ATK.0002', 2.0]],
            array_map(fn ($l) => [$l['deskripsi_peminta'], $l['kode_barang'], (float) $l['approved_qty']], $data['lines']));
        $this->assertSame(10.0, array_sum(array_map(fn ($l) => (float) $l['qty'], $data['lines'])), 'still 10 asked in all');

        // after approval the stock decides: Sidu 6 from stock (NPBG) + 2 bought, Sinar 2 bought — in the Draft PPB
        $ready = $this->approveBoth($req['id']);
        $this->assertSame(6.0, (float) Npbg::sole()->kuantitas);
        $this->assertEqualsCanonicalizing([['ATK.0001', 2.0], ['ATK.0002', 2.0]],
            PpbDraft::where('item_request_id', $req['id'])->sole()->lines()->get()->map(fn ($l) => [$l->kode_barang, (float) $l->qty])->all());
        $this->assertSame('DISIAPKAN', $ready['status']);
    }

    public function test_short_stock_partial_npbg_and_the_rest_to_draft_ppb_then_npbg_lanjutan(): void
    {
        $this->stock(4);
        [$id, , $lineId] = $this->verifiedRequest(10);
        $ready = $this->approveBoth($id);
        // 4 from stock (NPBG), 6 to buy (Draft PPB)
        $this->assertSame('DISIAPKAN', $ready['status']);
        $this->assertSame(4.0, (float) Npbg::sole()->kuantitas);
        $this->assertEquals(6, PpbDraft::where('item_request_id', $id)->sole()->lines()->sole()->qty);
        $this->assertSame([4.0, 4.0], [$this->onHand(), $this->held()], 'held, still in stock');
        // the Item table: 4 given from stock (NPBG), 6 bought (PPB, still a draft)
        $this->assertSame([4.0, 6.0, 'Draft PPB'], [(float) $ready['lines'][0]['npbg']['qty'], (float) $ready['lines'][0]['ppb']['qty'], $ready['lines'][0]['ppb']['stage']]);
        // clear labels: part from stock (NPBG partial), the rest being bought
        $this->assertSame('Siapkan & serah terima gudang · NPBG partial & menunggu pengadaan', $ready['status_label']);
        $this->assertSame('Siapkan & serah terima gudang · NPBG partial & menunggu pengadaan', $ready['lines'][0]['line_status_label']);

        $this->actingAsRole('lapangan_gudang');
        // the 4 from stock handed over whole (never part of them); the 6 wait for the purchase
        $after = $this->handover($id, $ready['fulfillments'][0]['id']);
        $this->assertSame(0.0, $this->onHand());
        $this->assertEquals(4, Npbg::sole()->kuantitas);
        $this->assertSame([4.0, 6.0], [(float) $after['lines'][0]['fulfilled_qty'], (float) $after['lines'][0]['remaining']]);
        $this->postJson("/api/item-requests/{$id}/fulfillments", ['lines' => [['line_id' => $lineId, 'qty' => 1]]])->assertStatus(422); // nothing in stock
        $this->assertSame(['MENUNGGU_PENGADAAN', 'MENUNGGU_PENGADAAN'], [$after['status'], $after['lines'][0]['line_status']]);
        $this->assertSame('NPBG partial & menunggu pengadaan', $after['status_label']);

        // a manual RI brings goods: given at once (NPBG lanjutan), ready for the serah terima
        $this->actingAsRole('admin_gudang');
        $this->postJson('/api/ri', ['divisi' => 'ATK', 'kode_barang' => 'ATK.0001', 'deskripsi_barang' => 'KERTAS', 'kuantitas' => 10, 'photos' => [self::PNG]])->assertCreated();
        $this->assertSame([10.0, 6.0, 'DISIAPKAN', 2], [$this->onHand(), $this->held(), ItemRequest::find($id)->status, Npbg::count()]);
        $this->assertSame(4.0, (float) DB::table('inventory_snapshots')->where('item_id', $this->item->id)->value('available'), 'the stock shown follows at once');

        $this->actingAsRole('lapangan_gudang');
        $shown = $this->getJson("/api/item-requests/{$id}")->assertOk()->json('data');
        $this->assertSame(4.0, (float) $shown['lines'][0]['available'], 'the Stok column of the Item table is live');
        $f3 = $shown['fulfillments'][1];
        $this->assertEquals(6, $f3['lines'][0]['qty']);
        $this->assertSame(2, $f3['seq']);
        $this->assertStringContainsString('NPBG lanjutan #2', Npbg::orderByDesc('id')->first()->keterangan);
        $done = $this->handover($id, $f3['id']);
        $this->assertSame(['SELESAI', 10.0], [$done['status'], (float) $done['lines'][0]['fulfilled_qty']]);
        $this->assertSame([$this->item->id => 0.0], StockwiseNet::byItem());
    }

    public function test_no_stock_everything_to_draft_ppb_and_the_rest_can_be_closed(): void
    {
        [$id] = $this->verifiedRequest(5);
        $done = $this->approveBoth($id);
        $this->assertSame(['MENUNGGU_PENGADAAN', 0], [$done['status'], Npbg::count()]);
        $this->assertSame('Menunggu pengadaan (PPB)', $done['status_label']);
        $this->assertEquals(5, PpbDraft::where('item_request_id', $id)->sole()->lines()->sole()->qty);
        $this->assertSame(['done', 'done', 'done', 'done', 'current'], array_column($done['timeline'], 'state'));

        $this->actingAsRole('lapangan_gudang');
        $this->postJson("/api/item-requests/{$id}/close", ['reason' => ''])->assertStatus(422);
        $done = $this->postJson("/api/item-requests/{$id}/close", ['reason' => 'Tidak dibutuhkan lagi'])->assertOk()->json('data');
        $this->assertSame(['SELESAI', 'DITUTUP', 'Tidak dibutuhkan lagi'], [$done['status'], $done['lines'][0]['line_status'], $done['lines'][0]['closed_reason']]);
        $this->assertSame('DIBATALKAN', PpbDraft::where('item_request_id', $id)->value('status'), 'its unsubmitted draft is not bought any more');
    }

    public function test_not_in_the_master_it_is_added_first_then_a_service_is_bought(): void
    {
        $this->actingAsRole('karyawan');
        $req = $this->postJson('/api/item-requests', ['needed_date' => '2026-12-31', 'lines' => [['deskripsi_barang' => 'service ac ruang meeting', 'qty' => 1]]])->json('data');
        $lineId = $req['lines'][0]['id'];
        $this->actingAsRole('admin_gudang');
        // not in the master: cannot be verified
        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['item_id' => null]]])
            ->assertStatus(422)->assertJsonValidationErrors("lines.{$lineId}.item_id");
        // added to Master Produk as Jasa (a new Barang starts at stock 0 — checked below)
        $jasa = $this->postJson('/api/items', ['code' => 'JS.0001', 'description' => 'SERVICE AC', 'product_kind' => 'JASA'])->assertCreated()->json('data');
        $barang = $this->postJson('/api/items', ['code' => 'BR.0001', 'description' => 'FILTER AC', 'product_kind' => 'BARANG'])->assertCreated()->json('data');
        $this->assertSame([0, 1], [DB::table('inventory')->where('item_id', $jasa['id'])->count(), DB::table('inventory')->where('item_id', $barang['id'])->count()]);
        $this->assertSame(0.0, (float) DB::table('inventory')->where('item_id', $barang['id'])->value('actual_qty'));

        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => ['item_id' => $jasa['id']]]])->assertOk()->assertJsonPath('data.status', 'APPROVAL_MANAGER');
        $this->assertSame('MENUNGGU_PENGADAAN', $this->approveBoth($req['id'])['status']);
        $this->assertSame([0, 'SERVICE AC'], [Npbg::count(), PpbDraft::sole()->lines()->sole()->deskripsi_barang]);
    }

    public function test_manager_and_direktur_cannot_change_quantities(): void
    {
        $this->stock(30);
        [$id, , $lineId] = $this->verifiedRequest(10, 8);
        $this->actingAsRole('manager');
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE', 'note' => 'x', 'quantities' => [$lineId => 15]])->assertStatus(422)->assertJsonValidationErrors('quantities');
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE', 'quantities' => [$lineId => 15]])->assertStatus(422)->assertJsonValidationErrors('quantities');
        $done = $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE'])->assertOk()->json('data');
        $this->assertEquals(8, $done['lines'][0]['approved_qty'], 'what admin verified');
    }

    public function test_the_approver_note_and_quantity_are_told_to_everyone(): void
    {
        $this->stock(30);
        [$id, $karyawan, $lineId] = $this->verifiedRequest(10);
        $admin = \App\Models\User::whereHas('roles', fn ($q) => $q->where('slug', 'admin_gudang'))->latest('id')->first();
        $this->actingAsRole('manager', ['name' => 'PAK MANAGER']);
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE', 'note' => 'Cukup 7 dulu, sisanya bulan depan'])->assertOk();
        $shown = $this->getJson("/api/item-requests/{$id}")->json('data');
        $this->assertStringContainsString('Cukup 7 dulu', $shown['timeline'][2]['note']);
        // admin gudang and the requester are told
        foreach ([$admin->id, $karyawan->id] as $uid) {
            $this->assertTrue(DB::table('notifications')->where('notifiable_id', $uid)->where('data', 'like', '%Cukup 7 dulu%')->exists());
        }
    }

    public function test_the_picked_master_item_is_saved_at_once(): void
    {
        $this->stock(7);
        $this->actingAsRole('karyawan');
        $req = $this->postJson('/api/item-requests', ['needed_date' => '2026-12-31', 'lines' => [['deskripsi_barang' => 'kertas', 'qty' => 2]]])->json('data');
        $lineId = $req['lines'][0]['id'];
        $this->putJson("/api/item-requests/{$req['id']}/lines/{$lineId}/match", ['item_id' => $this->item->id])->assertForbidden();

        $this->actingAsRole('admin_gudang');
        $shown = $this->putJson("/api/item-requests/{$req['id']}/lines/{$lineId}/match", ['item_id' => $this->item->id])->assertOk()->json('data');
        // the Item table shows the master item and its stock; still waiting for verification
        $this->assertSame(['KERTAS HVS A4 70 GSM', 'ATK.0001', null, 'MENUNGGU'], [$shown['lines'][0]['item_description'], $shown['lines'][0]['kode_barang'], $shown['lines'][0]['decision'], $shown['status']]);
        // verified without naming the item again: the saved one is used
        $this->postJson("/api/item-requests/{$req['id']}/process", ['lines' => [$lineId => []]])->assertOk()->assertJsonPath('data.status', 'APPROVAL_MANAGER');
        $this->putJson("/api/item-requests/{$req['id']}/lines/{$lineId}/match", ['item_id' => $this->item->id])->assertStatus(422);
    }

    public function test_return_for_revision_then_the_admin_verifies_again(): void
    {
        [$id, , $lineId] = $this->verifiedRequest(10);
        $this->actingAsRole('manager');
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'RETURN'])->assertStatus(422); // needs a reason
        $back = $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'RETURN', 'note' => 'Cek ulang jumlahnya'])->assertOk()
            ->assertJsonPath('data.status', 'PERLU_PERBAIKAN')->json('data');
        $this->assertNull($back['lines'][0]['decision']);
        $this->assertSame('Cek ulang jumlahnya', $back['timeline'][1]['note']);

        $this->actingAsRole('admin_gudang');
        $this->postJson("/api/item-requests/{$id}/process", ['lines' => [$lineId => ['item_id' => $this->item->id, 'qty' => 12]]])->assertStatus(422); // more than asked
        $again = $this->postJson("/api/item-requests/{$id}/process", ['lines' => [$lineId => ['item_id' => $this->item->id, 'qty' => 5, 'reason' => 'uji']]])
            ->assertOk()->assertJsonPath('data.status', 'APPROVAL_MANAGER')->json('data');
        $this->assertEquals(5, $again['lines'][0]['approved_qty']);
    }

    public function test_the_direktur_can_approve_over_the_managers_head(): void
    {
        $this->stock(20);
        $direktur = $this->actingAsRole('direktur', ['name' => 'BU DIREKTUR']);
        $manager = $this->actingAsRole('manager', ['name' => 'PAK MANAGER']);
        [$id] = $this->verifiedRequest();
        // at the Manager step the Direktur is told too: they may approve it straight away
        $this->assertContains('Request masuk (menunggu Manajer)', $direktur->notifications()->get()->pluck('data.title')->all());
        $this->actingAs($direktur, 'sanctum');
        $row = $this->getJson('/api/approvals')->assertOk()->assertJsonPath('meta.total', 1)->json('data.0');
        $this->assertSame([true, 'DIREKTUR'], [$row['can_approve'], $row['approve_as']]);

        $done = $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE'])->assertOk()->json('data');
        $this->assertSame('DISIAPKAN', $done['status']);
        $log = collect($done['approval_log'])->reverse()->values();
        $this->assertSame([['ADMIN', 'VALIDASI'], ['MANAGER', 'APPROVE'], ['DIREKTUR', 'APPROVE'], ['GUDANG', 'FULFILL']], $log->map(fn ($a) => [$a['stage'], $a['action']])->all());
        $this->assertStringContainsString('bypass', $log[1]['note']);
        $this->assertSame('Sistem', $log[3]['user_name']);
        $this->assertSame(['done', 'done', 'done', 'done', 'current'], array_column($done['timeline'], 'state'));
        // clear in the flow: the Manager step was approved automatically, and the Manager knows it
        $this->assertSame(['Persetujuan Manajer (otomatis, bypass Direktur)', 'bypass Direktur'], [$done['timeline'][2]['label'], $done['timeline'][2]['by']]);
        $this->assertStringContainsString('Direktur BU DIREKTUR langsung approve', $log[1]['note']);
        $this->assertContains("{$done['number']} disetujui langsung oleh Direktur", $manager->notifications()->get()->pluck('data.title')->all());

        $this->actingAs($manager, 'sanctum');
        $this->getJson('/api/approvals')->assertJsonPath('meta.total', 0);
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE'])->assertStatus(422);
    }

    public function test_a_rejection_needs_a_reason_and_ends_the_request(): void
    {
        [$id] = $this->verifiedRequest();
        $this->actingAsRole('manager');
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'REJECT'])->assertStatus(422);
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'REJECT', 'note' => 'Stok untuk proyek'])->assertOk()
            ->assertJsonPath('data.status', 'DITOLAK');
        $timeline = $this->getJson("/api/item-requests/{$id}")->json('data.timeline');
        $this->assertSame(['done', 'done', 'rejected', 'skipped', 'skipped'], array_column($timeline, 'state'));
        $this->assertSame('Stok untuk proyek', $timeline[2]['note']);
        $this->postJson("/api/item-requests/{$id}/approval", ['action' => 'APPROVE'])->assertStatus(422);
        $this->assertSame([0, 0], [Npbg::count(), PpbDraft::count()]);
    }

    public function test_requester_checks_status_without_an_account(): void
    {
        $this->actingAsRole('admin_gudang');
        $link = $this->postJson('/api/item-request-links', ['label' => 'Umum', 'form_type' => 'ATK'])->assertCreated()->json('data');
        $this->app['auth']->forgetGuards();

        $sent = $this->postJson("/api/public/item-request/{$link['token']}", ['needed_date' => '2026-12-31', 'session' => $this->linkSession($link['token'], 'Rina Ayu'), 'lines' => [['deskripsi_barang' => 'pulpen', 'qty' => 3]]])
            ->assertCreated()->json('data');
        $rows = $this->getJson('/api/public/request-status?tokens='.$sent['track_token'].',bogus!,'.str_repeat('x', 32))->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame([$sent['number'], 'MENUNGGU', 'Menunggu admin', 'pulpen'], [$rows[0]['number'], $rows[0]['status'], $rows[0]['status_label'], $rows[0]['lines'][0]['deskripsi_barang']]);
        $this->assertSame(['done', 'current', 'todo', 'todo', 'todo'], array_column($rows[0]['timeline'], 'state'));
        $this->assertArrayNotHasKey('requester_contact', $rows[0]);

        $this->postJson('/api/public/request-status/lookup', ['name' => '  rina   AYU '])->assertOk()->assertJsonPath('data.tokens', [$sent['track_token']]);
        $this->postJson('/api/public/request-status/lookup', ['name' => 'Rin'])->assertNotFound();
    }

    public function test_the_dates_of_the_request_and_of_its_handover_are_typed(): void
    {
        $day = fn (int $ago) => now('Asia/Jakarta')->subDays($ago)->toDateString();
        $this->stock(20);
        [$id] = $this->verifiedRequest(10);
        // today unless another day is typed
        $this->getJson("/api/item-requests/{$id}")->assertJsonPath('data.request_date', $day(0));
        ItemRequest::whereKey($id)->update(['request_date' => $day(5)]);
        $this->getJson('/api/item-requests?date_from='.$day(5).'&date_to='.$day(5))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/item-requests?date_from='.$day(0))->assertOk()->assertJsonCount(0, 'data');

        $f = $this->approveBoth($id)['fulfillments'][0];
        $this->actingAsRole('admin_gudang');
        $send = fn (string $date) => $this->postJson("/api/item-requests/{$id}/fulfillments/{$f['id']}/handover", ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Siti', 'date' => $date]);
        $send($day(-1))->assertStatus(422)->assertJsonValidationErrors('date'); // tomorrow
        $send($day(6))->assertStatus(422)->assertJsonValidationErrors('date'); // before it was asked
        $done = $send($day(2))->assertOk()->json('data.fulfillments.0');
        $this->assertSame($day(2), \Illuminate\Support\Carbon::parse($done['handed_at'])->timezone('Asia/Jakarta')->toDateString());
        $this->assertSame($day(2), Npbg::firstOrFail()->tgl_npbg->toDateString(), 'the Delivery Order is not dated after its handover');
    }

    public function test_a_request_date_is_never_later_than_today(): void
    {
        $this->actingAsRole('karyawan');
        $body = ['needed_date' => '2027-12-31', 'lines' => [['deskripsi_barang' => 'kertas', 'qty' => 1, 'satuan' => 'RIM']]];
        $this->postJson('/api/item-requests', $body + ['request_date' => now('Asia/Jakarta')->addDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('request_date');
        $day = now('Asia/Jakarta')->subDays(3)->toDateString();
        $this->postJson('/api/item-requests', $body + ['request_date' => $day])->assertCreated()->assertJsonPath('data.request_date', $day);
    }

    public function test_requests_work_while_the_date_column_is_not_there(): void
    {
        \Illuminate\Support\Facades\Schema::table('item_requests', fn ($t) => $t->dropColumn('request_date'));
        \App\Support\SchemaCache::forget();
        try {
            $this->actingAsRole('karyawan');
            $this->postJson('/api/item-requests', ['needed_date' => '2027-12-31', 'lines' => [['deskripsi_barang' => 'kertas', 'qty' => 1, 'satuan' => 'RIM']]])
                ->assertCreated()->assertJsonPath('data.request_date', \App\Support\DocDate::today());
            $this->getJson('/api/item-requests?date_from=2020-01-01')->assertOk()->assertJsonCount(1, 'data');
        } finally {
            \App\Support\SchemaCache::forget();
        }
    }
}
