<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemRequest;
use App\Models\ItemRequestLink;
use App\Models\Role;
use App\Models\SalesOrder;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\SalesOrderService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Sales Order → approval (Manager, Direktur) → Item Request → Delivery Order (Penjualan) → handed over → done. */
class SalesOrderTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private Item $pen;

    private Item $book;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Cache::flush();
        config(['stockwise.stockwise_ledger_since' => now()->subDay()->toDateTimeString()]);
        $pcs = Unit::factory()->create(['code' => 'PCS']);
        $wh = Warehouse::factory()->create()->id;
        $this->pen = Item::factory()->create(['code' => 'PEN.001', 'description' => 'PULPEN', 'unit_id' => $pcs->id, 'is_active' => true]);
        $this->book = Item::factory()->create(['code' => 'BUK.001', 'description' => 'BUKU', 'unit_id' => $pcs->id, 'is_active' => true]);
        foreach ([$this->pen, $this->book] as $i) {
            app(StockLedgerService::class)->openingBalance($i->id, $wh, 50);
        }
        $this->customer = Customer::create(['name' => 'PT PELANGGAN', 'is_active' => true]);
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['customer_id' => $this->customer->id, 'customer_po' => 'PO-77', 'order_date' => now()->toDateString(), 'ppn_rate' => 11, 'delivery_method' => 'COURIER', 'delivery_note' => 'JNE', 'lines' => [
            ['item_id' => $this->pen->id, 'qty' => 10, 'price' => 5000, 'discount_pct' => 10],
            ['item_id' => $this->book->id, 'qty' => '2', 'price' => 20000],
        ]];
    }

    /**
     * A Sales Order as it is made now: quotation → Direktur → the customer's PO checked → confirmed.
     *
     * @return array{0:int, 1:string, 2:User}
     */
    private function approved(array $extra = []): array
    {
        $sales = $this->actingAsRole('sales', ['name' => 'SARI']);
        $q = $this->postJson('/api/sales-quotations', $extra + ['customer_id' => $this->customer->id, 'quotation_date' => now()->toDateString(), 'valid_until' => now()->addDays(14)->toDateString(),
            'ppn_rate' => 11, 'delivery_method' => 'COURIER', 'delivery_note' => 'JNE', 'payment_terms' => 'Net 30', 'lines' => [
                ['item_id' => $this->pen->id, 'qty' => 10, 'price' => 5000, 'discount_pct' => 10],
                ['item_id' => $this->book->id, 'qty' => 2, 'price' => 20000],
            ]])->assertCreated()->json('data');
        $at = "/api/sales-quotations/{$q['id']}";
        $this->postJson("{$at}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$at}/decide", ['action' => 'APPROVE'])->assertOk();
        Sanctum::actingAs($sales);
        $this->post("{$at}/attachments", ['kind' => 'PO', 'files' => [UploadedFile::fake()->create('PO-77.pdf', 50, 'application/pdf')]], ['Accept' => 'application/json'])->assertOk();
        $lines = collect($this->getJson($at)->json('data.lines'))->mapWithKeys(fn ($l) => [$l['id'] => ['qty' => $l['qty'], 'price' => $l['price']]])->all();
        $this->postJson("{$at}/check-po", ['po_number' => 'PO-77', 'po_date' => now()->toDateString(), 'customer_matches' => true, 'terms_match' => true, 'lines' => $lines])
            ->assertOk()->assertJsonPath('data.po.status', 'VERIFIED');
        $so = $this->postJson("{$at}/confirm")->assertCreated()->json('data');

        return [$so['id'], "/api/sales-orders/{$so['id']}", $sales];
    }

    /** A Sales Order made by hand before quotations existed (the legacy path, still in the service). */
    private function legacy(User $user, array $payload): SalesOrder
    {
        return app(SalesOrderService::class)->create($user, $payload);
    }

    public function test_a_sales_order_is_no_longer_made_by_hand_and_inherits_the_quotation(): void
    {
        $this->actingAsRole('sales');
        $this->postJson('/api/sales-orders', $this->payload())->assertStatus(422)->assertSeeText('Sales Quotation');
        [, $url] = $this->approved();
        $o = $this->getJson($url)->assertOk()->json('data');
        $this->assertMatchesRegularExpression('#^SO/[IVX]+/\d{2}/001$#', $o['number']);
        $this->assertSame(['CONFIRMED', 'PO-77', 'Net 30', false], [$o['status'], $o['customer_po'], $o['payment_terms'], $o['legacy']]);
        $this->assertEquals([45000, 40000], array_column($o['lines'], 'line_total'));
        $this->assertEquals([85000, 9350, 94350], [$o['subtotal'], $o['ppn_amount'], $o['total']]);
        $this->assertNotNull($o['quotation']['id']);
        // the approved price is not edited on the order: it is not a draft, and nothing makes one
        $this->putJson($url, $this->payload(['lines' => [['item_id' => $this->pen->id, 'qty' => 10, 'price' => 1]]]))->assertStatus(422);
        $this->assertEquals(5000, DB::table('sales_order_lines')->where('item_id', $this->pen->id)->value('price'));
        $this->getJson('/api/sales-orders?search=pulpen+pelanggan')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/sales-orders?search=po-77+zzz')->assertJsonPath('meta.total', 0);
    }

    public function test_a_legacy_order_is_still_approved_by_the_manager_then_the_direktur(): void
    {
        $sales = $this->actingAsRole('sales');
        $o = $this->legacy($sales, $this->payload());
        $url = "/api/sales-orders/{$o->id}";
        $this->assertTrue($this->getJson($url)->json('data.legacy'));
        $o = ['id' => $o->id];
        $this->postJson("{$url}/request-goods")->assertStatus(422); // not before the approval
        $this->postJson("{$url}/submit", ['note' => 'pelanggan lama'])->assertOk();
        $this->putJson($url, $this->payload())->assertStatus(422);
        $this->postJson("{$url}/decide", ['action' => 'APPROVE'])->assertForbidden();
        $this->actingAsRole('manager');
        $this->assertSame('MANAGER', $this->getJson('/api/approvals/purchasing')->assertOk()->json('data.so.0.step'));
        $this->postJson("{$url}/decide", ['action' => 'RETURN', 'note' => 'diskon terlalu besar'])->assertOk()->assertJsonPath('data.status', 'DRAFT');
        Sanctum::actingAs($sales);
        $this->assertSame('diskon terlalu besar', $this->getJson($url)->json('data.approval.return_note'));
        $this->postJson("{$url}/submit")->assertOk();
        $this->actingAsRole('manager');
        $this->postJson("{$url}/decide", ['action' => 'APPROVE'])->assertOk()->assertJsonPath('data.approval.stage', 'DIREKTUR');
        $this->actingAsRole('direktur');
        $this->assertSame(1, $this->getJson('/api/approvals/count')->json('data.total'));
        $this->postJson("{$url}/decide", ['action' => 'APPROVE', 'note' => 'lanjut'])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
        // notes everybody concerned can read
        $this->postJson("/api/documents/sales_order/{$o['id']}/messages", ['kind' => 'NOTE', 'body' => 'kirim pagi'])->assertCreated();
        Sanctum::actingAs($sales);
        $this->assertSame('kirim pagi', $this->getJson("/api/documents/sales_order/{$o['id']}/feed")->assertOk()->json('data.0.body'));
        $this->actingAsRole('karyawan');
        $this->getJson($url)->assertForbidden();
    }

    public function test_its_goods_leave_through_an_item_request_whose_delivery_order_is_a_sale(): void
    {
        [$id, $url] = $this->approved();
        // asked from the warehouse when the Direktur approved it, no button pressed
        $ir = $this->getJson($url)->assertOk()->json('data.requests.0');
        $this->assertSame(['COURIER', 'JNE'], array_values(array_intersect_key($this->getJson("/api/item-requests/{$ir['id']}")->assertOk()->json('data.sale_delivery') ?? [], array_flip(['method', 'note']))));
        $request = ItemRequest::findOrFail($ir['id']);
        $this->assertSame(['Penjualan', 'PT PELANGGAN'], [$request->npbg_tipe, $request->npbg_pelanggan]);
        $this->postJson("{$url}/request-goods")->assertStatus(422); // nothing left to ask
        $this->postJson("{$url}/close")->assertStatus(422); // not delivered: a reason is needed
        $this->postJson("{$url}/cancel", ['reason' => 'x'])->assertStatus(422); // asked from the warehouse

        // the warehouse verifies it as it stands, the approvals, the Delivery Order
        $this->actingAsRole('admin_gudang');
        $req = $this->getJson("/api/item-requests/{$ir['id']}")->assertOk()->json('data');
        $this->assertSame('Penjualan', $req['npbg_tipe']);
        $this->postJson("/api/item-requests/{$ir['id']}/process", ['lines' => collect($req['lines'])->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        // approved with the Sales Order: straight to the warehouse
        $this->assertSame('DISIAPKAN', ItemRequest::find($ir['id'])->status);
        $this->assertSame(['Penjualan'], DB::table('npbg')->distinct()->pluck('tipe_npbg')->all());
        $this->assertSame(['PT PELANGGAN'], DB::table('npbg')->distinct()->pluck('pelanggan')->all());

        // handed over in full
        DB::table('item_request_lines')->where('item_request_id', $ir['id'])->update(['fulfilled_qty' => DB::raw('qty')]);
        $this->actingAsRole('sales');
        $show = $this->getJson($url)->assertOk()->assertJsonPath('data.delivery', 'FULL')->json('data');
        $this->assertEquals([10, 2], array_column($show['lines'], 'issued'));
        $this->assertNotEmpty($show['delivery_orders']);
        $this->postJson("{$url}/close")->assertOk()->assertJsonPath('data.status', 'DONE');
        $this->postJson("{$url}/cancel", ['reason' => 'x'])->assertStatus(422);
    }

    public function test_its_goods_are_shipped_to_the_customer_and_told_apart_from_other_requests(): void
    {
        [$id, $url] = $this->approved();
        DB::table('sales_orders')->where('id', $id)->update(['delivery_address' => 'Jl. Kirim 1']);
        // asked from the warehouse when the Direktur approved it, no button pressed
        $ir = $this->getJson($url)->assertOk()->json('data.requests.0');
        $number = DB::table('sales_orders')->where('id', $id)->value('number');
        // an employee's own request beside it
        $this->actingAsRole('karyawan');
        $this->postJson('/api/item-requests', ['needed_date' => '2026-12-31', 'form_type' => 'UMUM', 'lines' => [['deskripsi_barang' => 'Pulpen', 'qty' => 1, 'satuan' => 'PCS']]])->assertCreated();

        $this->actingAsRole('admin_gudang');
        $list = $this->getJson('/api/item-requests')->assertOk()->json();
        $this->assertSame(['NONE' => 1, 'SO' => 1, 'PRODUCTION' => 0], $list['meta']['origin_counts']);
        $sale = $this->getJson('/api/item-requests?origin=SO')->assertJsonPath('meta.total', 1)->json('data.0');
        $this->assertSame(['SO', $number, 'PT PELANGGAN', 'Jl. Kirim 1'], [$sale['origin']['type'], $sale['origin']['number'], $sale['origin']['customer'], $sale['origin']['address']]);
        $this->assertSame("Sales Order {$number}", $sale['source_label']);
        $this->getJson('/api/item-requests?origin=NONE')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.origin', null);
        $this->getJson('/api/item-requests?origin=PRODUCTION')->assertJsonPath('meta.total', 0);

        $req = $this->getJson("/api/item-requests/{$ir['id']}")->json('data');
        $this->postJson("/api/item-requests/{$ir['id']}/process", ['lines' => collect($req['lines'])->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        // approved with the Sales Order: straight to the warehouse
        $this->assertSame('DISIAPKAN', ItemRequest::find($ir['id'])->status);
        $this->assertSame(['Jl. Kirim 1'], DB::table('npbg')->distinct()->pluck('alamat_kirim')->all());

        $this->actingAsRole('super_admin');
        $req = $this->getJson("/api/item-requests/{$ir['id']}")->assertOk()->json('data');
        $this->assertSame('Siapkan pengiriman ke pelanggan', $req['status_label']);
        $this->assertStringContainsString('pengiriman', collect($req['timeline'])->firstWhere('key', 'SERAH_TERIMA')['label']);
        $this->assertSame(['DIKIRIM', 'VALIDASI', 'DIREKTUR', 'SERAH_TERIMA'], array_column($req['timeline'], 'key'));
        $this->assertSame(['Disetujui lewat Sales Order', 'done'], [$req['timeline'][2]['label'], $req['timeline'][2]['state']]);
        $this->assertSame(0, DB::table('item_requests')->where('status', 'like', 'APPROVAL%')->count());
        $this->assertSame([false, true], [$req['can_proxy'], $req['can_handover']]); // nobody collects it for the requester
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
        $ship = ['photo' => $png, 'signature' => $png, 'received_by' => 'Budi (driver)', 'note' => 'Vehicle / tracking no.: B 1 XY'];
        $at = "/api/item-requests/{$ir['id']}/fulfillments/{$req['fulfillments'][0]['id']}/handover";
        $this->postJson($at, $ship + ['proxy_code' => '123456'])->assertStatus(422);
        $this->assertEquals(50, DB::table('inventory')->where('item_id', $this->pen->id)->value('actual_qty')); // not left yet
        $this->postJson($at, $ship)->assertOk()->assertJsonPath('data.status', 'SELESAI');
        $this->assertEquals(40, DB::table('inventory')->where('item_id', $this->pen->id)->value('actual_qty'));
        $this->assertSame([now()->toDateString()], DB::table('npbg')->pluck('shipdate')->map(fn ($d) => substr((string) $d, 0, 10))->unique()->values()->all());
        $this->assertStringContainsString('dikirim ke PT PELANGGAN, dibawa Budi (driver)', DB::table('item_request_approvals')->where('action', 'HANDOVER')->value('note'));
        $so = $this->getJson($url)->assertJsonPath('data.delivery', 'FULL')->json('data');

        // shipped is not delivered: the customer's receipt, with the proof
        [$ship] = $so['shipments'];
        $this->assertSame(['Budi (driver)', null], [$ship['taken_by'], $ship['delivered']]);
        $to = "{$url}/shipments/{$ship['id']}/delivered";
        $ok = ['delivered_on' => now()->toDateString(), 'delivered_to' => 'Ibu Sinta', 'note' => 'lengkap', 'photo' => $png];
        $this->postJson("{$url}/close")->assertStatus(422); // not received yet: a reason is needed
        $this->postJson($to, ['photo' => null] + $ok)->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->postJson($to, ['delivered_to' => ''] + $ok)->assertStatus(422);
        $this->postJson($to, ['delivered_on' => now()->addDay()->toDateString()] + $ok)->assertStatus(422)->assertJsonValidationErrors('delivered_on');
        $this->postJson($to, ['delivered_on' => now()->subDays(3)->toDateString()] + $ok)->assertStatus(422);
        $this->postJson("{$url}/shipments/99999/delivered", $ok)->assertNotFound();
        $this->actingAsRole('karyawan');
        $this->postJson($to, $ok)->assertForbidden();
        $this->actingAsRole('admin_gudang');
        $done = $this->postJson($to, $ok)->assertOk()->assertJsonPath('data.delivery', 'DELIVERED')->json('data');
        $this->assertSame(['Ibu Sinta', 'lengkap'], [$done['shipments'][0]['delivered']['to'], $done['shipments'][0]['delivered']['note']]);
        $this->postJson($to, $ok)->assertStatus(422); // said once
        $this->get("{$url}/shipments/{$ship['id']}/photo")->assertOk();
        $this->assertEquals(40, DB::table('inventory')->where('item_id', $this->pen->id)->value('actual_qty')); // moves no stock
        $this->actingAsRole('sales');
        $this->postJson("{$url}/close")->assertOk()->assertJsonPath('data.status', 'DONE');
    }

    public function test_its_goods_are_asked_once_and_the_item_is_not_swapped(): void
    {
        [, $url] = $this->approved();
        // asked from the warehouse when the Direktur approved it, no button pressed
        $ir = $this->getJson($url)->assertOk()->json('data.requests.0');
        $this->assertFalse($this->getJson($url)->json('data.can_request'));
        $again = fn () => $this->postJson("{$url}/request-goods")->assertStatus(422);
        $again()->assertJsonValidationErrors('status');

        $other = Item::factory()->create(['code' => 'KRT.001', 'description' => 'KARET', 'unit_id' => $this->pen->unit_id, 'is_active' => true]);
        $this->actingAsRole('admin_gudang');
        $req = $this->getJson("/api/item-requests/{$ir['id']}")->json('data');
        [$pen, $book] = [collect($req['lines'])->firstWhere('item_id', $this->pen->id)['id'], collect($req['lines'])->firstWhere('item_id', $this->book->id)['id']];
        // another item, or the right one split with another, is refused: it would ship the wrong goods and ask the SO again
        $this->putJson("/api/item-requests/{$ir['id']}/lines/{$pen}/match", ['item_id' => $other->id])->assertStatus(422);
        $process = fn (array $penLine) => $this->postJson("/api/item-requests/{$ir['id']}/process", ['lines' => [$pen => $penLine, $book => ['item_id' => $this->book->id]]]);
        $process(['item_id' => $other->id])->assertStatus(422)->assertJsonValidationErrors("lines.{$pen}.item_id");
        $process(['items' => [['item_id' => $this->pen->id, 'qty' => 5], ['item_id' => $other->id, 'qty' => 5]]])->assertStatus(422);
        $this->assertSame(0, DB::table('item_request_lines')->where('item_id', $other->id)->count());
        // given less, with a reason, is fine
        $process(['items' => [['item_id' => $this->pen->id, 'qty' => 6]], 'reason' => 'sisa untuk cadangan'])->assertOk();

        // in approval, prepared, waiting: still not a second time
        foreach (['APPROVAL_MANAGER', 'DISIAPKAN', 'MENUNGGU_PENGADAAN', 'DIPENUHI_SEBAGIAN'] as $status) {
            DB::table('item_requests')->where('id', $ir['id'])->update(['status' => $status]);
            $this->actingAsRole('super_admin');
            $again();
            $this->assertFalse($this->getJson($url)->json('data.can_request'), $status);
        }
        // shipped 6 of 10 pens and done: only the 4 left may be asked
        DB::table('item_request_lines')->where('id', $pen)->update(['fulfilled_qty' => 6]);
        DB::table('item_request_lines')->where('id', $book)->update(['fulfilled_qty' => 2]);
        DB::table('item_requests')->where('id', $ir['id'])->update(['status' => 'SELESAI']);
        $this->assertTrue($this->getJson($url)->json('data.can_request'));
        $rest = $this->postJson("{$url}/request-goods")->assertCreated()->json('data');
        $this->assertEquals([[$this->pen->id, 4.0]], DB::table('item_request_lines')->where('item_request_id', $rest['id'])->get()->map(fn ($l) => [$l->item_id, (float) $l->qty])->all());
        // refused altogether: may be asked again
        DB::table('item_requests')->where('id', $rest['id'])->update(['status' => 'DITOLAK']);
        $this->postJson("{$url}/request-goods")->assertCreated();
        $again();
    }

    public function test_an_item_typed_freely_is_matched_by_the_warehouse_and_the_order_follows_it(): void
    {
        $sales = $this->actingAsRole('sales', ['name' => 'SARI']);
        // admin sales does not know the warehouse's names: a name, a quantity and a unit, without a price
        // a legacy order (made by hand): typed freely, matched by the warehouse
        $o = ['id' => $this->legacy($sales, ['customer_id' => $this->customer->id, 'order_date' => now()->toDateString(), 'delivery_method' => 'DELIVERY', 'lines' => [
            ['item_id' => $this->pen->id, 'qty' => 2],
            ['description' => 'buku tulis tebal', 'qty' => 3, 'unit' => 'pcs', 'note' => 'sampul biru'],
        ]])->id];
        $url = "/api/sales-orders/{$o['id']}";
        $this->getJson($url)->assertJsonPath('data.lines.1.free', true)->assertJsonPath('data.lines.1.item_id', null);
        $this->postJson("{$url}/submit")->assertOk();
        $this->actingAsRole('manager');
        $this->postJson("{$url}/decide", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$url}/decide", ['action' => 'APPROVE'])->assertOk();
        Sanctum::actingAs($sales);
        // asked from the warehouse when the Direktur approved it, no button pressed
        $ir = $this->getJson($url)->assertOk()->json('data.requests.0');

        $this->actingAsRole('admin_gudang');
        $lines = collect($this->getJson("/api/item-requests/{$ir['id']}")->assertOk()->json('data.lines'));
        $free = $lines->firstWhere('item_id', null);
        $this->assertSame('buku tulis tebal', $free['deskripsi_barang']);
        $pen = $lines->firstWhere('item_id', $this->pen->id)['id'];
        // the order's own item is fixed; the one typed freely is the warehouse's pick, and a pick may be changed
        $this->assertSame([true, false], [$lines->firstWhere('id', $pen)['item_fixed'], $free['item_fixed']]);
        $match = fn (int $lineId, int $itemId) => $this->putJson("/api/item-requests/{$ir['id']}/lines/{$lineId}/match", ['item_id' => $itemId]);
        $match($free['id'], $this->pen->id)->assertOk();
        $this->assertFalse(collect($this->getJson("/api/item-requests/{$ir['id']}")->json('data.lines'))->firstWhere('id', $free['id'])['item_fixed']);
        $match($free['id'], $this->book->id)->assertOk();
        $match($pen, $this->book->id)->assertStatus(422);
        $process = fn (array $l) => $this->postJson("/api/item-requests/{$ir['id']}/process", ['lines' => [$pen => ['item_id' => $this->pen->id], $free['id'] => $l]]);
        // one item of the order is one item of the master
        $process(['items' => [['item_id' => $this->book->id, 'qty' => 2], ['item_id' => $this->pen->id, 'qty' => 1]]])->assertStatus(422);
        $process(['item_id' => $this->book->id])->assertOk();

        $this->actingAsRole('sales');
        $line = $this->getJson($url)->assertOk()->json('data.lines.1');
        $this->assertSame([$this->book->id, 'BUK.001', 'buku tulis tebal', false, 3.0], [$line['item_id'], $line['item_code'], $line['description'], $line['free'], (float) $line['base_qty']]);
        DB::table('item_request_lines')->where('item_request_id', $ir['id'])->update(['fulfilled_qty' => DB::raw('qty')]);
        $this->getJson($url)->assertJsonPath('data.delivery', 'FULL');
    }

    public function test_the_old_sales_order_link_no_longer_makes_sales_orders(): void
    {
        $this->actingAsRole('admin_gudang');
        // no new Sales Order link: the customer gets a Quotation Link instead
        $this->postJson('/api/item-request-links', ['label' => 'Sales', 'form_type' => 'SO'])->assertStatus(422)->assertJsonValidationErrors('form_type');
        $this->assertNotContains('SO', array_column($this->getJson('/api/item-request-forms')->json('data'), 'type'));
        $this->assertNotContains('SO', array_column($this->getJson('/api/item-request-forms?links=1')->json('data'), 'type'));
        // a link made before still opens, but sends nothing
        $link = ItemRequestLink::create(['label' => 'Sales', 'form_type' => 'SO', 'token' => ItemRequestLink::newToken(), 'is_active' => true]);
        app('auth')->forgetGuards();
        $session = $this->postJson("/api/public/item-request/{$link->token}/login", ['username' => $this->userWith('sales')->username, 'password' => 'rahasia123'])->json('data.session');
        $this->postJson("/api/public/item-request/{$link->token}/sales-order", ['session' => $session, 'customer_id' => $this->customer->id, 'delivery_method' => 'PICKUP',
            'lines' => [['item_id' => $this->book->id, 'qty' => 2]]])->assertStatus(410);
        $this->assertSame(0, SalesOrder::count());
    }

    private function userWith(string $role): User
    {
        $u = User::factory()->create(['username' => $role.'_'.User::count(), 'password' => 'rahasia123', 'is_active' => true]);
        $u->roles()->attach(Role::where('slug', $role)->firstOrFail());

        return $u;
    }

    public function test_it_is_cancelled_with_a_reason_and_customers_are_managed(): void
    {
        // approved: its goods were asked at once, so the Item Request is cancelled first
        [, $url] = $this->approved();
        $this->postJson("{$url}/cancel", ['reason' => 'batal pesan'])->assertStatus(422)->assertSeeText('Item Request');
        // a legacy order still waiting for the approval: cancelled with a reason
        $o = ['id' => $this->legacy(User::where('name', 'SARI')->firstOrFail(), $this->payload())->id];
        $url = "/api/sales-orders/{$o['id']}";
        $this->postJson("{$url}/submit")->assertOk();
        $this->postJson("{$url}/cancel")->assertStatus(422);
        $this->postJson("{$url}/cancel", ['reason' => 'batal pesan'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $c = $this->postJson('/api/customers', ['name' => 'CV BARU', 'phone' => '0812'])->assertCreated()->json('data');
        $this->postJson('/api/customers', ['name' => 'CV BARU'])->assertStatus(422);
        $this->putJson("/api/customers/{$c['id']}", ['address' => 'Jakarta'])->assertOk();
        $this->assertSame('Jakarta', $this->getJson('/api/customers?search=baru+cv')->json('data.0.address'));
        $this->actingAsRole('purchasing');
        $this->postJson('/api/customers', ['name' => 'X'])->assertForbidden();
    }

    public function test_documents_are_uploaded_with_the_order_and_seen_only_by_who_sees_its_prices(): void
    {
        Storage::fake('local');
        [$id] = $this->approved();
        $so = ['id' => $id];
        $url = "/api/sales-orders/{$so['id']}/attachments";
        $this->post($url, ['files' => [UploadedFile::fake()->create('virus.exe', 10)]], ['Accept' => 'application/json'])->assertStatus(422);
        $files = $this->post($url, ['files' => [UploadedFile::fake()->create('PO-customer.pdf', 120, 'application/pdf')]], ['Accept' => 'application/json'])
            ->assertOk()->json('data.attachments');
        $this->assertSame('PO-customer.pdf', $files[0]['name']);
        $this->get("{$url}/{$files[0]['id']}")->assertOk();
        // the warehouse sees the order, not its documents (they may carry prices)
        $this->actingAsRole('admin_gudang');
        $this->assertSame([], $this->getJson("/api/sales-orders/{$so['id']}")->assertOk()->json('data.attachments'));
        $this->get("{$url}/{$files[0]['id']}")->assertForbidden();
        $this->actingAsRole('sales');
        $this->deleteJson("{$url}/{$files[0]['id']}")->assertOk()->assertJsonCount(0, 'data.attachments');
    }
}
