<?php

namespace Tests\Feature\Purchasing;

use App\Models\Item;
use App\Models\Ppb;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseOrderQuote;
use App\Models\Unit;
use App\Models\Vendor;
use App\Models\VendorPrice;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Purchase Information is decided by the Direktur: a draft goes to the Direktur, who picks a vendor per item and
 * approves (or returns it). The Price Quotation needs no approval: the PO is made from the picked price at once and
 * approved as a PO.
 */
class PiDirectorPickTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private Unit $pcs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pcs = Unit::factory()->create(['code' => 'PCS']);
    }

    private function item(string $code): Item
    {
        return Item::factory()->create(['code' => $code, 'unit_id' => $this->pcs->id, 'is_active' => true]);
    }

    public function test_a_draft_sent_waits_in_the_approval_module_of_the_direktur(): void
    {
        $buyer = $this->actingAsRole('purchasing', ['name' => 'BU BUYER']);
        $item = $this->item('APV.1');
        [$a, $b] = Vendor::factory()->count(2)->create(['is_active' => true]);
        $d = $this->postJson('/api/price-list/drafts', ['item_ids' => [$item->id], 'vendor_ids' => [$a->id, $b->id], 'note' => 'Q4'])->json('data');
        $url = "/api/price-list/drafts/{$d['id']}";
        foreach ([$a, $b] as $v) {
            $this->putJson("{$url}/cells", ['item_id' => $item->id, 'vendor_id' => $v->id, 'price' => 1000 + $v->id])->assertOk();
        }

        // a draft still with Purchasing is not there
        $direktur = $this->actingAsRole('direktur');
        $this->getJson('/api/approvals/purchasing')->assertOk()->assertJsonPath('data.pi', []);
        $live = $this->getJson('/api/live')->json('data.purchasing');

        $this->actingAs($buyer, 'sanctum');
        $this->postJson("{$url}/submit")->assertOk();

        $this->actingAs($direktur, 'sanctum');
        $this->assertNotSame($live, $this->getJson('/api/live')->json('data.purchasing'), 'open screens hear of it');
        $this->getJson('/api/approvals/purchasing')->assertOk()->assertJsonCount(1, 'data.pi')
            ->assertJsonPath('data.pi.0.number', $d['number'])->assertJsonPath('data.pi.0.submitted_by', 'BU BUYER')
            ->assertJsonPath('data.pi.0.items_count', 1)->assertJsonPath('data.pi.0.vendors_count', 2)->assertJsonPath('data.total', 1);
        $this->getJson('/api/approvals/count')->assertJsonPath('data.total', 1);
        $this->assertStringContainsString("sel=PI-{$d['id']}", str_replace('\\/', '/', (string) \Illuminate\Support\Facades\DB::table('notifications')->where('notifiable_id', $direktur->id)->value('data')));

        // the Manager does not decide it
        $this->actingAsRole('manager');
        $this->getJson('/api/approvals/purchasing')->assertOk()->assertJsonPath('data.pi', []);

        // returned: gone; sent again and approved: gone
        $this->actingAs($direktur, 'sanctum');
        $this->postJson("{$url}/return", ['note' => 'cek lagi'])->assertOk();
        $this->getJson('/api/approvals/purchasing')->assertJsonPath('data.pi', []);
        $this->actingAs($buyer, 'sanctum');
        $this->postJson("{$url}/submit")->assertOk();
        $this->actingAs($direktur, 'sanctum');
        $this->getJson('/api/approvals/purchasing')->assertJsonCount(1, 'data.pi');
        $this->putJson("{$url}/choice", ['item_id' => $item->id, 'vendor_id' => $b->id])->assertOk();
        $this->postJson("{$url}/approve")->assertOk();
        $this->getJson('/api/approvals/count')->assertJsonPath('data.total', 0);
    }

    public function test_the_draft_goes_to_the_direktur_who_picks_per_item_returns_or_approves(): void
    {
        $buyer = $this->actingAsRole('purchasing');
        [$bearing, $kabel] = [$this->item('BRG.1'), $this->item('KBL.1')];
        [$a, $b] = Vendor::factory()->count(2)->create(['is_active' => true]);
        $d = $this->postJson('/api/price-list/drafts', ['item_ids' => [$bearing->id, $kabel->id], 'vendor_ids' => [$a->id, $b->id]])->json('data');
        $url = "/api/price-list/drafts/{$d['id']}";

        $this->postJson("{$url}/submit")->assertUnprocessable(); // nothing priced yet
        $this->putJson("{$url}/cells", ['item_id' => $bearing->id, 'vendor_id' => $a->id, 'price' => 25000])->assertOk();
        $this->putJson("{$url}/cells", ['item_id' => $bearing->id, 'vendor_id' => $b->id, 'price' => 23500])->assertOk();
        $this->putJson("{$url}/cells", ['item_id' => $kabel->id, 'vendor_id' => $b->id, 'price' => 7000])->assertOk();
        // an item with one priced vendor is picked already; one with several waits for the Direktur
        $sent = $this->postJson("{$url}/submit")->assertOk()->assertJsonPath('data.status', 'WAITING')->json('data');
        $this->assertEquals([(string) $kabel->id => $b->id], (array) $sent['chosen']);
        $this->putJson("{$url}/cells", ['item_id' => $bearing->id, 'vendor_id' => $a->id, 'price' => 1])->assertUnprocessable(); // locked while waiting
        $this->putJson("{$url}/choice", ['item_id' => $bearing->id, 'vendor_id' => $a->id])->assertForbidden(); // purchasing does not pick

        $this->actingAsRole('direktur');
        $this->getJson($url)->assertOk();
        $this->postJson("{$url}/approve")->assertUnprocessable()->assertJsonValidationErrors('chosen'); // BRG.1 not picked
        // returned with a note: back with Purchasing, changeable, sent again
        $this->postJson("{$url}/return", [])->assertUnprocessable();
        $this->postJson("{$url}/return", ['note' => 'minta harga vendor A lagi'])->assertOk()->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.return_note', 'minta harga vendor A lagi');
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $buyer->id]);

        $this->actingAs($buyer);
        $this->putJson("{$url}/cells", ['item_id' => $bearing->id, 'vendor_id' => $a->id, 'price' => 23000])->assertOk();
        $this->postJson("{$url}/submit")->assertOk();

        // the Direktur picks A for BRG.1 (not the cheapest is allowed too), then B instead: one pick per item
        $this->actingAsRole('direktur');
        $this->putJson("{$url}/choice", ['item_id' => $bearing->id, 'vendor_id' => $a->id])->assertOk();
        $this->putJson("{$url}/choice", ['item_id' => $kabel->id, 'vendor_id' => $a->id])->assertUnprocessable(); // A has no price for KBL.1
        $this->assertEquals([(string) $bearing->id => $a->id, (string) $kabel->id => $b->id], (array) $this->getJson($url)->json('data.chosen'));
        $this->postJson("{$url}/approve", ['note' => 'A lebih cepat'])->assertOk()->assertJsonPath('data.status', 'DONE');

        // every price goes to the Master; the picks are the items' preferred prices
        $this->assertSame(3, VendorPrice::where('status', 'ACTIVE')->count());
        $this->assertSame([[$bearing->id, $a->id], [$kabel->id, $b->id]], VendorPrice::where('is_preferred', true)->orderBy('item_id')->get()->map(fn ($p) => [$p->item_id, $p->vendor_id])->all());

        // a next draft that picks B for BRG.1 moves the preference
        $this->actingAs($buyer);
        $d2 = $this->postJson('/api/price-list/drafts', ['item_ids' => [$bearing->id], 'vendor_ids' => [$b->id]])->json('data');
        $this->putJson("/api/price-list/drafts/{$d2['id']}/cells", ['item_id' => $bearing->id, 'vendor_id' => $b->id, 'price' => 22000])->assertOk();
        $this->postJson("/api/price-list/drafts/{$d2['id']}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/price-list/drafts/{$d2['id']}/approve")->assertOk();
        $this->assertSame([$b->id], VendorPrice::where(['item_id' => $bearing->id, 'is_preferred' => true])->pluck('vendor_id')->all());
    }

    /** an approved PPB of these items (Manager, Direktur): its Draft PO lines */
    private function approvedPpb(string $no, array $lines): Collection
    {
        $this->actingAsRole('super_admin');
        foreach ($lines as [$item, $qty]) {
            $this->postJson('/api/ppb', ['no_ppb' => $no, 'tgl_ppb' => now()->toDateString(), 'kode_barang' => $item->code, 'deskripsi_barang' => $item->code, 'kuantitas' => $qty])->assertCreated();
        }
        $id = Ppb::where('no_ppb', $no)->value('id');
        $this->actingAsRole('manager');
        $this->postJson("/api/ppb/{$id}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/ppb/{$id}/approval", ['action' => 'APPROVE'])->assertOk();

        return PurchaseOrderItem::whereIn('approved_ppb_id', Ppb::where('no_ppb', $no)->pluck('id'))->orderBy('id')->get();
    }

    /** PI approved by the Direktur with these picks: [item, vendor, price] */
    private function approvedPi(array $cells): void
    {
        $this->actingAsRole('purchasing');
        $items = collect($cells)->pluck(0)->unique('id');
        $vendors = collect($cells)->pluck(1)->unique('id');
        $d = $this->postJson('/api/price-list/drafts', ['item_ids' => $items->pluck('id')->all(), 'vendor_ids' => $vendors->pluck('id')->all()])->json('data');
        foreach ($cells as [$item, $vendor, $price]) {
            $this->putJson("/api/price-list/drafts/{$d['id']}/cells", ['item_id' => $item->id, 'vendor_id' => $vendor->id, 'price' => $price])->assertOk();
        }
        $this->postJson("/api/price-list/drafts/{$d['id']}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/price-list/drafts/{$d['id']}/approve")->assertOk();
    }

    public function test_approved_items_go_straight_to_a_po_per_vendor_priced_from_the_pi(): void
    {
        [$bearing, $kabel, $baut] = [$this->item('BRG.7'), $this->item('KBL.7'), $this->item('BAU.7')];
        [$a, $b] = Vendor::factory()->count(2)->create(['is_active' => true]);
        $lines = $this->approvedPpb('PPB/PI/007', [[$bearing, 4], [$kabel, 10], [$baut, 100]]);

        // the list says which items have a PI and which still need one
        $this->approvedPi([[$bearing, $a, 25000], [$kabel, $b, 7000]]);
        $buyer = $this->actingAsRole('purchasing');
        $rows = collect($this->getJson('/api/po-draft-lines?stage=SIAP')->assertOk()->json('data'))->keyBy('item_id');
        $this->assertSame([$a->id, 25000], [$rows[$bearing->id]['pi']['vendor_id'], (int) $rows[$bearing->id]['pi']['unit_price']]);
        $this->assertNull($rows[$baut->id]['pi']);

        // an item without a PI is refused, nothing is made
        $this->postJson('/api/po-draft-lines/create-po', ['line_ids' => $lines->pluck('id')->all()])
            ->assertUnprocessable()->assertJsonValidationErrors('line_ids');
        $this->assertSame(0, PurchaseOrder::where('status', 'DRAFT')->count());

        // a Draft PI of it shows as in progress
        $this->postJson('/api/price-list/drafts', ['item_ids' => [$baut->id], 'vendor_ids' => [$a->id]])->assertSuccessful();
        $row = collect($this->getJson('/api/po-draft-lines?stage=SIAP')->json('data'))->firstWhere('item_id', $baut->id);
        $this->assertSame('DRAFT', $row['pi_draft']['status']);

        // the two with a PI: one PO per vendor, at the PI price, submitted to the Direktur, tagged as the pick
        $pos = $this->postJson('/api/po-draft-lines/create-po', ['line_ids' => [$lines[0]->id, $lines[1]->id], 'lines' => [['id' => $lines[1]->id, 'qty' => 12]]])
            ->assertCreated()->json('data');
        $this->assertCount(2, $pos);
        $byVendor = collect($pos)->keyBy('vendor_id');
        $this->assertEquals([100000, 84000], [$byVendor[$a->id]['total'], $byVendor[$b->id]['total']]);
        $this->assertSame(['DRAFT', 'DRAFT'], PurchaseOrder::whereIn('id', collect($pos)->pluck('id'))->pluck('status')->all());
        $this->actingAsRole('direktur');
        $this->assertSame('PILIHAN', $this->getJson("/api/purchase-orders/{$byVendor[$a->id]['id']}")->assertOk()->json('data.items.0.director_pick.status'));

        // the item without a PI waits in the list
        $this->actingAs($buyer);
        $this->assertSame([$baut->id], collect($this->getJson('/api/po-draft-lines?stage=SIAP')->json('data'))->pluck('item_id')->all());
    }

    public function test_an_item_left_out_taken_out_or_cancelled_waits_in_orders_again(): void
    {
        [$bearing, $kabel, $baut] = [$this->item('BRG.9'), $this->item('KBL.9'), $this->item('BAU.9')];
        $a = Vendor::factory()->create(['is_active' => true]);
        $lines = $this->approvedPpb('PPB/PI/009', [[$bearing, 4], [$kabel, 10], [$baut, 100]]);
        $this->approvedPi([[$bearing, $a, 25000], [$kabel, $a, 7000], [$baut, $a, 500]]);
        $buyer = $this->actingAsRole('super_admin');
        $waiting = fn () => collect($this->getJson('/api/po-draft-lines')->json('data'))->mapWithKeys(fn ($r) => [$r['item_code'] => $r['qty']])->sortKeys()->all();

        // deleted from the form: not ordered, still waiting in its Purchase Request
        $po = $this->postJson('/api/po-draft-lines/create-po', ['line_ids' => [$lines[0]->id, $lines[1]->id], 'lines' => [['id' => $lines[1]->id, 'qty' => 15]]])->assertCreated()->json('data.0');
        $this->assertEquals(['BAU.9' => 100], $waiting());
        // what is ordered shows under Done, with its vendor and price
        $done = collect($this->getJson('/api/po-draft-lines?done=1')->json('data'))->firstWhere('item_code', 'BRG.9');
        $this->assertEquals(['PO', $a->name, 25000, 100000], [$done['stage'], $done['po']['vendor_name'], $done['po']['unit_price'], $done['po']['line_total']]);

        // taken out while the PO is being fixed: back to Orders with the quantity the Purchase Request asks
        $fix = fn (array $keep, array $out) => $this->putJson("/api/purchase-orders/{$po['id']}/complete", ['vendor_id' => $a->id, 'removed_line_ids' => $out,
            'lines' => array_map(fn ($id) => ['id' => $id, 'qty' => 4, 'unit_price' => 25000], $keep)]);
        $fix([$lines[0]->id], [$lines[0]->id, $lines[1]->id])->assertUnprocessable()->assertJsonValidationErrors('lines'); // a PO keeps an item
        $fix([$lines[0]->id], [$lines[1]->id])->assertOk()->assertJsonPath('data.total', 100000);
        $this->assertEquals(['BAU.9' => 100, 'KBL.9' => 10], $waiting());
        $this->assertSame(1, PurchaseOrder::where('status', 'MENUNGGU_PO')->count()); // one entry of that Purchase Request

        // cancelled: its item waits again, the cancelled PO keeps its own line
        $this->postJson("/api/purchase-orders/{$po['id']}/cancel", ['reason' => 'vendor tidak sanggup'])->assertOk();
        $this->assertEquals(['BAU.9' => 100, 'BRG.9' => 4, 'KBL.9' => 10], $waiting());
        $this->assertSame(1, PurchaseOrderItem::where('purchase_order_id', $po['id'])->count());
        app(\App\Services\PpbApprovalService::class)->scan();
        $this->assertCount(3, $waiting()); // not twice

        // and ordered again
        $ids = collect($this->getJson('/api/po-draft-lines')->json('data'))->pluck('id')->all();
        $this->assertCount(3, $ids);
        $again = $this->postJson('/api/po-draft-lines/create-po', ['line_ids' => $ids])->assertCreated()->json('data');
        $this->assertEquals([100000 + 70000 + 50000], array_column($again, 'total'));
        $this->assertSame([], $waiting());
    }

    public function test_a_po_made_directly_from_items_goes_through_the_pi_and_is_in_orders_too(): void
    {
        [$one, $two, $bare] = [$this->item('DIR.1'), $this->item('DIR.2'), $this->item('DIR.3')];
        [$a, $b] = Vendor::factory()->count(2)->create(['is_active' => true]);
        $this->approvedPi([[$one, $a, 1000], [$two, $b, 2500]]);
        $site = \App\Models\Site::query()->value('id') ?? \App\Models\Site::factory()->create()->id;
        $this->actingAsRole('purchasing');
        $post = fn (array $items, array $x = []) => $this->postJson('/api/purchase-orders', $x + ['site_id' => $site, 'date' => now()->toDateString(), 'items' => $items]);
        // no PI, not in the master, twice: refused, nothing made
        $post([['item_id' => $one->id, 'qty' => 1], ['item_id' => $bare->id, 'qty' => 1]])->assertStatus(422)->assertJsonValidationErrors('items');
        $post([['description_raw' => 'bebas', 'qty' => 1, 'unit_price' => 1]])->assertStatus(422)->assertJsonValidationErrors('items.0.item_id');
        $post([['item_id' => $one->id, 'qty' => 1], ['item_id' => $one->id, 'qty' => 2]])->assertStatus(422);
        $this->assertSame(0, PurchaseOrder::where('status', 'DRAFT')->count());
        // a price sent along is not taken: one PO per vendor of the PI, at its price
        $pos = $post([['item_id' => $one->id, 'qty' => 3, 'unit_price' => 1], ['item_id' => $two->id, 'qty' => 2]])->assertCreated()->json('data');
        $this->assertEquals([$a->id => 3000, $b->id => 5000], array_column($pos, 'total', 'vendor_id'));
        $row = collect($this->getJson('/api/po-draft-lines?done=1')->json('data'))->firstWhere('item_code', 'DIR.1');
        $this->assertSame([null, 'PO'], [$row['ppb'], $row['stage']]);
        $this->assertSame([], $this->getJson('/api/po-draft-lines')->json('data')); // nothing waits
        $this->actingAsRole('direktur');
        $id = collect($pos)->firstWhere('vendor_id', $a->id)['id'];
        $this->assertSame('PILIHAN', $this->getJson("/api/purchase-orders/{$id}")->json('data.items.0.director_pick.status'));

        // sent back for its price: the PI is changed, the PO follows it; another vendor in the PI is refused
        $this->postJson("/api/purchase-orders/{$id}/reject", ['note' => 'mahal'])->assertOk();
        $this->approvedPi([[$one, $a, 900]]);
        $this->actingAsRole('purchasing');
        $line = PurchaseOrderItem::where('purchase_order_id', $id)->value('id');
        $fix = fn (int $vendor) => $this->putJson("/api/purchase-orders/{$id}/complete", ['vendor_id' => $vendor, 'lines' => [['id' => $line, 'qty' => 3, 'unit_price' => 5]]]);
        $fix($b->id)->assertStatus(422)->assertJsonValidationErrors('lines');
        $fix($a->id)->assertOk()->assertJsonPath('data.total', 2700);
        $this->actingAsRole('direktur');
        $this->postJson("/api/purchase-orders/{$id}/reject", ['note' => 'ganti vendor'])->assertOk();
        $this->approvedPi([[$one, $b, 800]]);
        $this->actingAsRole('purchasing');
        $fix($a->id)->assertStatus(422)->assertJsonValidationErrors('lines');
        // the older quotation way round is closed too
        $lines = $this->approvedPpb('PPB/PI/010', [[$bare, 1]]);
        $this->actingAsRole('purchasing');
        $this->postJson('/api/po-draft-lines/to-quotation', ['line_ids' => [$lines[0]->id], 'vendor_ids' => [$a->id]])->assertOk();
        $this->putJson("/api/po-draft-lines/{$lines[0]->id}/quotes", ['vendor_id' => $a->id, 'unit_price' => 10])->assertOk();
        $this->postJson('/api/po-draft-lines/submit', ['line_ids' => [$lines[0]->id], 'vendor_id' => $a->id])->assertStatus(422)->assertJsonValidationErrors('lines');
    }

    public function test_a_po_for_a_picked_supplier_keeps_its_address_and_the_ship_to(): void
    {
        [$one, $two] = [$this->item('SHP.1'), $this->item('SHP.2')];
        $a = Vendor::factory()->create(['is_active' => true, 'address' => 'Jl. Lama 1']);
        $b = Vendor::factory()->create(['is_active' => true, 'address' => null]);
        $this->approvedPi([[$one, $a, 1000], [$two, $b, 2500]]);
        $lines = $this->approvedPpb('PPB/PI/020', [[$one, 2], [$two, 3]]);
        $site = \App\Models\Site::query()->value('id') ?? \App\Models\Site::factory()->create()->id;
        $bare = Vendor::factory()->create(['is_active' => true]);
        $gone = Vendor::factory()->create(['is_active' => false]);
        $this->actingAsRole('purchasing');
        $of = collect($this->getJson('/api/po-suppliers')->assertOk()->assertJsonPath('meta.ship_to_ready', true)->json('data'))->keyBy('id');
        $this->assertSame([1, 1, 'Jl. Lama 1'], [$of[$a->id]['items'], $of[$a->id]['waiting'], $of[$a->id]['address']]);
        // every active vendor of the master is a supplier, also one without a PI yet (nothing to order from it)
        $this->assertSame([0, 0], [$of[$bare->id]['items'] ?? null, $of[$bare->id]['waiting'] ?? null]);
        $this->assertArrayNotHasKey($gone->id, $of->all());
        $this->getJson("/api/po-suppliers/{$a->id}/items")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'SHP.1')->assertJsonPath('data.0.price', 1000);

        // an item of another supplier is refused, from a Purchase Request or directly
        $head = ['vendor_id' => $a->id, 'site_id' => $site, 'date' => now()->subDay()->toDateString(), 'ship_to_name' => 'Gudang Utama', 'ship_to_address' => 'Jl. Gudang 9'];
        $ids = collect($lines)->pluck('id')->all();
        $this->postJson('/api/po-draft-lines/create-po', $head + ['line_ids' => $ids])->assertStatus(422)->assertJsonValidationErrors('line_ids');
        $this->postJson('/api/purchase-orders', $head + ['items' => [['item_id' => $two->id, 'qty' => 1]]])->assertStatus(422)->assertJsonValidationErrors('items');

        // the address of the master when none is typed; the PO keeps it when the master changes
        $id = $this->postJson('/api/po-draft-lines/create-po', $head + ['line_ids' => [$ids[0]]])->assertSuccessful()->json('data.0.id');
        $a->update(['address' => 'Jl. Baru 2']);
        $this->getJson("/api/purchase-orders/{$id}")->assertJsonPath('data.supplier_address', 'Jl. Lama 1')->assertJsonPath('data.ship_to_name', 'Gudang Utama')
            ->assertJsonPath('data.ship_to_address', 'Jl. Gudang 9')->assertJsonPath('data.date', fn ($d) => str_starts_with((string) $d, now()->subDay()->toDateString()));
        // typed, and kept in the Vendor master by whom may change it
        $di = $this->postJson('/api/purchase-orders', ['vendor_id' => $b->id, 'supplier_address' => 'Jl. Ketik 3', 'save_supplier_address' => true] + $head + ['items' => [['item_id' => $two->id, 'qty' => 1]]])->assertCreated()->json('data.0.id');
        $this->assertSame('Jl. Ketik 3', PurchaseOrder::find($di)->supplier_address);
        $this->assertSame(auth()->user()->hasPermission('master.vendor.manage') ? 'Jl. Ketik 3' : null, $b->fresh()->address);
    }

    public function test_an_order_without_a_purchase_request_waits_in_orders_like_the_others(): void
    {
        [$one, $two] = [$this->item('NPR.1'), $this->item('NPR.2')];
        $a = Vendor::factory()->create(['is_active' => true]);
        $this->approvedPi([[$one, $a, 1500]]);
        $this->actingAsRole('purchasing');
        $this->postJson('/api/po-draft-lines/add', ['lines' => [['item_id' => $one->id, 'qty' => 0]]])->assertStatus(422)->assertJsonValidationErrors('lines.0.qty');
        $this->getJson('/api/po-draft-lines/people')->assertOk()->assertJsonPath('data.ready', true);
        $this->postJson('/api/po-draft-lines/add', ['needed_date' => now()->addDays(3)->toDateString(), 'notes' => 'stok bengkel', 'requester' => 'Budi Bengkel', 'divisi' => 'MAINTENANCE',
            'lines' => [['item_id' => $one->id, 'qty' => 4], ['item_id' => $two->id, 'qty' => 1]]])->assertCreated()->assertJsonPath('data.lines', 2);

        $rows = collect($this->getJson('/api/po-draft-lines')->assertOk()->json('data'))->keyBy('item_code');
        $this->assertNull($rows['NPR.1']['ppb']);
        $this->assertSame([now()->addDays(3)->toDateString(), 'stok bengkel'], [$rows['NPR.1']['direct']['needed'], $rows['NPR.1']['direct']['notes']]);
        $this->assertSame(['Budi Bengkel', 'MAINTENANCE'], [$rows['NPR.1']['direct']['requester'], $rows['NPR.1']['direct']['divisi']]);
        $this->assertNotNull($rows['NPR.1']['pi']); // the Director's pick: ready for a PO
        $this->assertNull($rows['NPR.2']['pi']);

        // a PO of it, the supplier first, like an item of a Purchase Request
        $site = \App\Models\Site::query()->value('id') ?? \App\Models\Site::factory()->create()->id;
        $po = $this->postJson('/api/po-draft-lines/create-po', ['vendor_id' => $a->id, 'site_id' => $site, 'line_ids' => [$rows['NPR.1']['id']]])->assertSuccessful()->json('data.0');
        $this->assertEquals(6000, $po['total']);
        $left = collect($this->getJson('/api/po-draft-lines')->json('data'))->pluck('item_code')->all();
        $this->assertSame(['NPR.2'], $left); // the other keeps waiting
    }

    public function test_the_po_to_approve_shows_the_last_price_update_and_the_last_three_prices(): void
    {
        $item = $this->item('BRG.8');
        [$a, $b] = Vendor::factory()->count(2)->create(['is_active' => true]);
        $lines = $this->approvedPpb('PPB/PI/008', [[$item, 4]]);
        // four approvals: three kept, the same price approved again counts as an update, another vendor's does not
        foreach ([20000, 21000, 22000, 22000] as $price) {
            $this->approvedPi([[$item, $a, $price]]);
        }
        $this->approvedPi([[$item, $b, 99000]]);
        $this->approvedPi([[$item, $a, 22000]]);
        // a change that is not of the price (lead time) is not an update
        $this->actingAsRole('purchasing');
        $vp = VendorPrice::where('vendor_id', $a->id)->sole();
        $this->putJson("/api/price-list/{$vp->id}", ['vendor_id' => $a->id, 'unit_id' => $this->pcs->id, 'price' => 22000, 'status' => 'ACTIVE', 'lead_time_days' => 9])->assertOk();
        // bought before
        $old = PurchaseOrder::factory()->create(['number' => 'PO/OLD/8', 'status' => 'RECEIVED', 'date' => '2026-10-01', 'vendor_id' => $b->id]);
        PurchaseOrderItem::create(['purchase_order_id' => $old->id, 'item_id' => $item->id, 'description_raw' => 'x', 'qty' => 1, 'unit_price' => 19000]);

        // the same last updates under the price while ordering, quoting and setting a new one
        $buyer = $this->actingAsRole('purchasing');
        $row = collect($this->getJson('/api/po-draft-lines')->json('data'))->firstWhere('item_code', 'BRG.8');
        $this->assertEquals([22000, 22000, 22000], array_column($row['pi']['updates'], 'price'));
        $ref = collect($this->getJson('/api/price-list/reference?item_ids[]='.$item->id)->json("data.{$item->id}"))->keyBy('vendor_id');
        $this->assertEquals([22000, 99000], [$ref[$a->id]['updates'][0]['price'], $ref[$b->id]['updates'][0]['price']]);
        $draft = $this->postJson('/api/price-list/drafts', ['item_ids' => [$item->id], 'vendor_ids' => [$a->id, $b->id]])->assertSuccessful()->json('data');
        $shown = $this->getJson("/api/price-list/drafts/{$draft['id']}")->assertOk()->json('data.updates');
        $this->assertEquals([3, 99000], [count($shown["{$item->id}:{$a->id}"]), $shown["{$item->id}:{$b->id}"][0]['price']]);

        $po = $this->actingAs($buyer, 'sanctum')->postJson('/api/po-draft-lines/create-po', ['line_ids' => [$lines[0]->id]])->assertCreated()->json('data.0');
        $done = collect($this->getJson('/api/po-draft-lines?done=1')->json('data'))->firstWhere('po.number', $po['number']);
        $this->assertEquals(22000, $done['po']['updates'][0]['price']);
        $this->actingAsRole('direktur');
        $line = $this->getJson("/api/purchase-orders/{$po['id']}")->assertOk()->json('data.items.0');
        $this->assertEquals([22000, 22000, 22000], array_column($line['price_updates'], 'price'));
        $this->assertSame('PCS', $line['price_updates'][0]['unit']);
        $this->assertNotNull($line['price_updates'][0]['at']);
        $this->assertEquals([['PO/OLD/8', 19000]], array_map(fn ($h) => [$h['po'], $h['unit_price']], $line['price_history']));
        // approved: the PO is still not its own history
        PurchaseOrder::whereKey($po['id'])->update(['status' => 'APPROVED']);
        $this->assertSame(['PO/OLD/8'], array_column($this->getJson("/api/purchase-orders/{$po['id']}")->json('data.items.0.price_history'), 'po'));
    }

    public function test_the_quotation_takes_the_direktur_pick_and_goes_to_a_po_without_approval(): void
    {
        $this->actingAsRole('super_admin');
        $item = $this->item('BRG.5');
        $this->postJson('/api/ppb', ['no_ppb' => 'PPB/PI/001', 'tgl_ppb' => now()->toDateString(), 'kode_barang' => $item->code, 'deskripsi_barang' => 'Bearing', 'kuantitas' => 4])->assertCreated();
        $ppb = Ppb::where('no_ppb', 'PPB/PI/001')->sole();
        $this->actingAsRole('manager');
        $this->postJson("/api/ppb/{$ppb->id}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/ppb/{$ppb->id}/approval", ['action' => 'APPROVE'])->assertOk();
        $line = PurchaseOrderItem::where('approved_ppb_id', $ppb->id)->sole();
        [$a, $b] = Vendor::factory()->count(2)->create(['is_active' => true]);

        // PI: B is cheaper, the Direktur picks A
        $this->actingAsRole('purchasing');
        $d = $this->postJson('/api/price-list/drafts', ['item_ids' => [$item->id], 'vendor_ids' => [$a->id, $b->id]])->json('data');
        $this->putJson("/api/price-list/drafts/{$d['id']}/cells", ['item_id' => $item->id, 'vendor_id' => $a->id, 'price' => 1000])->assertOk();
        $this->putJson("/api/price-list/drafts/{$d['id']}/cells", ['item_id' => $item->id, 'vendor_id' => $b->id, 'price' => 900])->assertOk();
        $this->postJson("/api/price-list/drafts/{$d['id']}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->putJson("/api/price-list/drafts/{$d['id']}/choice", ['item_id' => $item->id, 'vendor_id' => $a->id])->assertOk();
        $this->postJson("/api/price-list/drafts/{$d['id']}/approve")->assertOk();

        // to the quotation: the Direktur's vendor comes with its PI price, and the row says it is the pick
        $buyer = $this->actingAsRole('purchasing');
        $this->postJson('/api/po-draft-lines/to-quotation', ['line_ids' => [$line->id]])->assertOk();
        $quote = PurchaseOrderQuote::where('purchase_order_item_id', $line->id)->sole();
        $this->assertSame([$a->id, 'Dari Purchase Information · pilihan Direktur'], [$quote->vendor_id, $quote->note]);
        $this->assertEquals(1000, $quote->unit_price);
        $row = collect($this->getJson('/api/po-draft-lines?stage=PENAWARAN')->assertOk()->json('data'))->firstWhere('id', $line->id);
        $this->assertSame($a->id, $row['pi_pick_vendor_id']);

        // no quotation approval: the PO is made at once, approved by the Direktur as a PO, tagged as the pick
        $po = $this->postJson('/api/po-draft-lines/submit', ['line_ids' => [$line->id], 'vendor_id' => $a->id])->assertCreated()->json('data');
        $this->assertSame('DRAFT', PurchaseOrder::find($po['id'])->status);
        $this->actingAsRole('direktur');
        $lines = $this->getJson("/api/purchase-orders/{$po['id']}")->assertOk()->json('data.items');
        $this->assertSame('PILIHAN', $lines[0]['director_pick']['status']);
        $this->assertNotNull($buyer);
    }
}
