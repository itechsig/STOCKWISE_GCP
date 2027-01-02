<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemRequest;
use App\Models\ItemRequestLink;
use App\Models\PpbDraft;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\Integration\DataReader;
use App\Services\Inventory\StockLedgerService;
use App\Services\SalesOrderService;
use App\Services\SalesQuotationService;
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

    private Item $ship;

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
        // a service of the Product Master: no unit, no stock (every line of an SQ or SO comes from the master)
        $this->ship = Item::factory()->create(['code' => 'JSA.900', 'description' => 'ONGKOS KIRIM', 'unit_id' => null, 'product_kind' => 'JASA', 'is_active' => true]);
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

    public function test_an_order_keeps_its_invoicing_address_pic_and_terms(): void
    {
        $this->actingAsRole('super_admin');
        $this->postJson('/api/sales-orders', $this->payload(['delivery_address' => 'Jl. Kirim 1', 'billing_address' => 'Jl. Tagih 2', 'contact_person' => 'Budi', 'terms_conditions' => 'Franco gudang']))->assertSuccessful()
            ->assertJsonPath('data.billing_address', 'Jl. Tagih 2')->assertJsonPath('data.contact_person', 'Budi')->assertJsonPath('data.terms_conditions', 'Franco gudang')->assertJsonPath('data.delivery_address', 'Jl. Kirim 1');
    }

    /**
     * A Sales Order made from its quotation, as before orders stood on their own (those run on): quotation → Direktur →
     * the customer → confirmed.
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
        $this->postJson("{$at}/respond", ['response' => 'ACCEPTED', 'name' => 'Ibu Sinta'])->assertOk();
        DB::table('sales_quotations')->where('id', $q['id'])->update(['po_number' => 'PO-77']);
        $so = app(SalesQuotationService::class)->confirm(SalesQuotation::findOrFail($q['id']), $sales);

        return [$so->id, "/api/sales-orders/{$so->id}", $sales];
    }

    /** The verified Item Request of an order: the Manager, then the Direktur approve it; only then the warehouse prepares it. */
    private function approveRequest(int $ir, bool $checked = true): void
    {
        $this->assertSame('CEK_LAPANGAN', ItemRequest::find($ir)->status);
        if ($checked) {
            $this->readyOrder($ir)->assertOk();
        } else {
            // a request that was past the verification before Ready Order existed (2026-12-31); goods bought later go the same way
            ItemRequest::whereKey($ir)->update(['status' => 'APPROVAL_MANAGER']);
        }
        $this->assertSame('APPROVAL_MANAGER', ItemRequest::find($ir)->status);
        $this->assertSame(0, DB::table('npbg')->count());
        foreach (['manager' => 'APPROVAL_DIREKTUR', 'direktur' => 'DISIAPKAN'] as $role => $next) {
            $this->actingAsRole($role);
            $line = DB::table('item_request_lines')->where('item_request_id', $ir)->first();
            $this->postJson("/api/item-requests/{$ir}/approval", ['action' => 'APPROVE', 'quantities' => [$line->id => $line->qty + 1]])->assertStatus(422); // never more than was sold
            $this->postJson("/api/item-requests/{$ir}/approval", ['action' => 'APPROVE'])->assertOk();
            if ($next !== 'DISIAPKAN') {
                $this->assertSame($next, ItemRequest::find($ir)->status);
            }
        }
    }

    /** Ready Order: another one of the warehouse finds every item as the system says. */
    private function readyOrder(int $ir, array $extra = [])
    {
        $this->actingAsRole('admin_gudang', ['name' => 'ANDI LAPANGAN']);
        $goods = $this->getJson("/api/item-requests/{$ir}")->assertOk()->json('data.to_check');

        return $this->postJson("/api/item-requests/{$ir}/approval", ['action' => 'APPROVE', 'checked' => array_column($goods, 'line_id')] + $extra);
    }

    public function test_the_field_warehouse_checks_the_goods_before_the_approvals_and_they_are_picked_up_after_them(): void
    {
        DB::table('inventory')->where('item_id', $this->pen->id)->update(['actual_qty' => 7]); // 10 ordered: 3 are to be bought
        [, $url] = $this->approved();
        $ir = $this->getJson($url)->json('data.requests.0.id');
        $at = "/api/item-requests/{$ir}";
        $admin = $this->actingAsRole('admin_gudang', ['name' => 'ADMIN GUDANG']);
        $verify = fn () => $this->postJson("{$at}/process", ['lines' => collect($this->getJson($at)->json('data.lines'))->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        $verify();
        $r = $this->getJson($at)->assertJsonPath('data.status', 'CEK_LAPANGAN')->assertJsonPath('data.can_approve', false)->json('data');
        $this->assertEquals([['PEN.001', 7, 3], ['BUK.001', 2, 0]], array_map(fn ($g) => [$g['code'], $g['qty'], $g['short']], $r['to_check']));
        $this->assertSame(['DIKIRIM', 'VALIDASI', 'LAPANGAN', 'MANAGER', 'DIREKTUR', 'SERAH_TERIMA'], array_column($r['timeline'], 'key'));
        $lines = array_column($r['to_check'], 'line_id');
        // not by who verified it, nor counted as waiting for them; the Direktur cannot go over it
        $this->postJson("{$at}/approval", ['action' => 'APPROVE', 'checked' => $lines])->assertStatus(422);
        $this->assertSame(0, $this->getJson('/api/approvals/count')->json('data.requests'));
        $this->actingAsRole('direktur');
        $this->postJson("{$at}/approval", ['action' => 'APPROVE', 'checked' => $lines])->assertStatus(422);

        $this->actingAsRole('admin_gudang', ['name' => 'ANDI LAPANGAN']);
        $this->assertSame(1, $this->getJson('/api/approvals/count')->json('data.requests'));
        $this->postJson("{$at}/approval", ['action' => 'APPROVE', 'checked' => [$lines[0]]])->assertStatus(422)->assertSeeText('BUKU');
        $this->postJson("{$at}/approval", ['action' => 'REJECT', 'note' => 'x'])->assertStatus(422);
        // not as the system says: back to the admin, who verifies again
        $this->postJson("{$at}/approval", ['action' => 'RETURN', 'note' => 'hanya 5 pulpen'])->assertOk()->assertJsonPath('data.status', 'PERLU_PERBAIKAN');
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        $verify();
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
        $this->readyOrder($ir, ['photo' => $png])->assertOk()->assertJsonPath('data.status', 'APPROVAL_MANAGER')->assertJsonPath('data.ready_check.by', 'ANDI LAPANGAN')->assertJsonPath('data.ready_check.photo', true);
        $this->assertSame(0, DB::table('npbg')->count()); // no stock is taken before the approvals
        $this->get("{$at}/handover/ready")->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->actingAsRole('manager');
        $this->postJson("{$at}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$at}/approval", ['action' => 'APPROVE'])->assertOk();
        // approved: ready for the driver at once, with the photo and the name of the check
        $this->actingAsRole('super_admin');
        $f = $this->getJson($at)->json('data.fulfillments.0');
        $this->assertSame(['SIAP', 'ANDI LAPANGAN', true], [$f['status'], $f['ready']['by'], $f['ready']['photo']]);
        $this->assertSame('ANDI LAPANGAN', $this->getJson($url)->json('data.request_log.ready.by'));
        $o = app(DataReader::class)->page('sales_orders', [], new \App\Services\Integration\Access(['sales_orders.read', 'only:sales_orders.prepared']))->first();
        $this->assertSame(['READY_FOR_PICKUP', url("/api/v1/pickup-photos/{$f['id']}-ready")], [$o['progress'], $o['pickups'][0]['ready_photo_url']]);

        // the goods have their delivery note (SD) by themselves: one per shipment, without prices, under the same number in the DMS
        $sd = $this->getJson("/api/sales-deliveries/{$f['id']}")->assertOk()->json('data');
        $this->assertMatchesRegularExpression('#^SD/[IVX]+/\d{2}/001$#', $sd['number']);
        $this->assertSame($sd['number'], $o['pickups'][0]['delivery_note_number']);
        $this->assertSame([['id' => $f['id'], 'number' => $sd['number']]], $this->getJson($url)->json('data.sales_deliveries'));
        $this->assertSame(['READY', 'ANDI LAPANGAN', ['ready']], [$sd['status'], $sd['ready']['by'], $sd['photos']]);
        $this->assertEquals([['PEN.001', 7], ['BUK.001', 2]], array_map(fn ($l) => [$l['item_code'], $l['qty']], $sd['lines']));
        $this->assertStringNotContainsString('price', json_encode($sd));
        $this->get("/api/sales-deliveries/{$f['id']}/photo/ready")->assertOk();
        $this->get("/api/sales-deliveries/{$f['id']}/photo/delivered")->assertNotFound();
        $this->assertSame(['SURAT JALAN', $sd['number'], 'Penerima'], array_filter(['SURAT JALAN', $sd['number'], 'Penerima'], fn ($t) => str_contains($this->get("/api/print/SD/{$f['id']}")->assertOk()->getContent(), $t)));
        // the customer's name is on the paper, of the SO too
        foreach (['SD' => $f['id'], 'SO' => basename($url)] as $type => $id) {
            $this->assertMatchesRegularExpression('/: '.preg_quote(e($sd['customer_name']), '/').'/', $this->get("/api/print/{$type}/{$id}")->assertOk()->getContent());
        }
        $find = fn (string $q) => $this->getJson("/api/sales-deliveries?{$q}")->assertOk()->json('meta.total');
        $this->assertSame([1, 1, 0, 0], [$find('status=OPEN'), $find('search='.urlencode($sd['number'])), $find('status=SHIPPED'), $find('search=zzz')]);
        $this->postJson("{$at}/fulfillments/{$f['id']}/handover", ['photo' => $png, 'signature' => $png, 'received_by' => 'Budi (driver)'])->assertOk();
        $this->assertSame(['SHIPPED', 'Budi (driver)', 1], [($sd = $this->getJson("/api/sales-deliveries/{$f['id']}")->json('data'))['status'], $sd['taken_by'], $find('status=SHIPPED')]);

        // a shipment from before there were SDs gets its number with the migration
        DB::table('item_request_fulfillments')->update(['sd_number' => null]);
        $this->assertSame(1, \App\Services\SalesDeliveryService::numberExisting());
        $this->assertSame(0, \App\Services\SalesDeliveryService::numberExisting());
        $this->assertNotNull(DB::table('item_request_fulfillments')->value('sd_number'));
        $this->actingAsRole('karyawan');
        $this->getJson("/api/sales-deliveries/{$f['id']}")->assertForbidden();
    }

    public function test_goods_that_came_after_the_check_are_checked_too(): void
    {
        DB::table('inventory')->where('item_id', $this->pen->id)->update(['actual_qty' => 7]);
        [, $url] = $this->approved();
        $ir = $this->getJson($url)->json('data.requests.0.id');
        $this->actingAsRole('admin_gudang');
        $lines = $this->getJson("/api/item-requests/{$ir}")->json('data.lines');
        $this->postJson("/api/item-requests/{$ir}/process", ['lines' => collect($lines)->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        $this->readyOrder($ir)->assertOk(); // 7 were seen
        DB::table('inventory')->where('item_id', $this->pen->id)->update(['actual_qty' => 50]);
        foreach (['manager', 'direktur'] as $role) {
            $this->actingAsRole($role);
            $this->postJson("/api/item-requests/{$ir}/approval", ['action' => 'APPROVE'])->assertOk();
        }
        // 10 are given: nobody looked at 3 of them, so the driver does not come yet
        $this->actingAsRole('admin_gudang');
        $this->assertSame('DISIAPKAN', $this->getJson("/api/item-requests/{$ir}")->json('data.fulfillments.0.status'));
        $long = array_fill(1, 80, ['KODE.PANJANG', 1.0]);
        $this->assertLessThanOrEqual(500, mb_strlen($a = \App\Services\ItemRequestApprovalService::goodsNote($long)));
        $this->assertNotSame($a, \App\Services\ItemRequestApprovalService::goodsNote([80 => ['KODE.PANJANG', 2.0]] + $long));
    }

    public function test_nothing_in_stock_goes_straight_to_the_approvals(): void
    {
        DB::table('inventory')->update(['actual_qty' => 0]);
        [, $url] = $this->approved();
        $ir = $this->getJson($url)->json('data.requests.0.id');
        $this->actingAsRole('admin_gudang');
        $lines = $this->getJson("/api/item-requests/{$ir}")->json('data.lines');
        $this->postJson("/api/item-requests/{$ir}/process", ['lines' => collect($lines)->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk()->assertJsonPath('data.status', 'APPROVAL_MANAGER');
    }

    /** A Sales Order made by hand before quotations existed (the legacy path, still in the service). */
    private function legacy(User $user, array $payload): SalesOrder
    {
        return app(SalesOrderService::class)->create($user, $payload);
    }

    public function test_an_order_made_from_a_quotation_inherits_it(): void
    {
        $this->actingAsRole('sales');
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

    /** A quotation of $lines approved by the Direktur; the customer accepts it when $accept. */
    private function quoted(User $sales, array $lines, bool $accept = true, ?int $customer = null): string
    {
        Sanctum::actingAs($sales);
        $q = $this->postJson('/api/sales-quotations', ['customer_id' => $customer ?? $this->customer->id, 'quotation_date' => now()->toDateString(), 'valid_until' => now()->addDays(14)->toDateString(),
            'ppn_rate' => 11, 'lines' => $lines])->assertCreated()->json('data');
        $at = "/api/sales-quotations/{$q['id']}";
        $this->postJson("{$at}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$at}/decide", ['action' => 'APPROVE'])->assertOk();
        Sanctum::actingAs($sales);
        if ($accept) {
            $this->postJson("{$at}/respond", ['response' => 'ACCEPTED', 'name' => 'Ibu Sinta'])->assertOk();
        }

        return $at;
    }

    public function test_an_order_stands_on_its_own_and_takes_the_last_price_the_customer_accepted(): void
    {
        $sales = $this->actingAsRole('sales', ['name' => 'SARI']);
        $this->quoted($sales, [['item_id' => $this->pen->id, 'qty' => 1, 'price' => 4000]]);
        $at = $this->quoted($sales, [['item_id' => $this->pen->id, 'qty' => 10, 'price' => 5000, 'discount_pct' => 10],
            ['item_id' => $this->ship->id, 'qty' => 1, 'unit' => 'LOT', 'price' => 15000]]);
        $this->quoted($sales, [['item_id' => $this->pen->id, 'qty' => 1, 'price' => 9999]], false); // not accepted by the customer
        $other = Customer::create(['name' => 'PT LAIN', 'is_active' => true]);
        $this->quoted($sales, [['item_id' => $this->pen->id, 'qty' => 1, 'price' => 1], ['item_id' => $this->book->id, 'qty' => 1, 'price' => 1]], true, $other->id);
        // the time to accept it is over: the price agreed goes on
        DB::table('sales_informations')->update(['valid_until' => now()->subDay()->toDateString()]);
        DB::table('sales_quotations')->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->getJson($at)->assertJsonPath('data.status', 'CLOSED')->assertJsonPath('data.can.order', true);

        $prices = collect($this->getJson("/api/sales-orders/prices?customer_id={$this->customer->id}")->assertOk()->json('data'));
        $this->assertEqualsCanonicalizing([5000, 15000], $prices->pluck('price')->all());

        // the price sent is not used; an address is needed
        $body = $this->payload(['lines' => [['item_id' => $this->pen->id, 'qty' => 10, 'price' => 1], ['item_id' => $this->ship->id, 'qty' => 1], ['item_id' => $this->book->id, 'qty' => 2, 'price' => 7]]]);
        $this->postJson('/api/sales-orders', $body)->assertStatus(422)->assertJsonValidationErrors('delivery_address');
        $o = $this->postJson('/api/sales-orders', $body + ['delivery_address' => 'Jl. Gresik 2'])->assertCreated()->json('data');
        $url = "/api/sales-orders/{$o['id']}";
        $this->assertSame(['DRAFT', false, true, 'Jl. Gresik 2', null], [$o['status'], $o['legacy'], $o['price_from_si'], $o['delivery_address'], $o['quotation']]);
        $this->assertEquals([[5000, 45000, false], [15000, 15000, false], [0, 0, true]], array_map(fn ($l) => [$l['price'], $l['line_total'], $l['price_missing']], $o['lines']));
        $this->assertSame(['BARANG', 'JASA', 'BARANG'], array_column($o['lines'], 'kind')); // the service is never asked from the warehouse
        // the name comes from the Product Master: a line typed freely is refused
        $this->postJson('/api/sales-orders', $this->payload(['delivery_address' => 'Jl. Gresik 2', 'lines' => [['description' => 'buku tulis tebal', 'qty' => 1]]]))
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.item_id');
        $this->assertStringStartsWith('SQ/', $o['lines'][0]['price_source']);

        // the book has no price: a quotation first; once accepted the same draft goes on
        $this->postJson("{$url}/submit")->assertStatus(422)->assertSeeText('BUK.001');
        $book = $this->quoted($sales, [['item_id' => $this->book->id, 'qty' => 2, 'price' => 20000]], false);
        $this->postJson("{$url}/submit")->assertStatus(422);
        $this->postJson("{$book}/respond", ['response' => 'ACCEPTED', 'name' => 'Ibu Sinta'])->assertOk();
        $done = $this->postJson("{$url}/submit")->assertOk()->json('data');
        $this->assertEquals(['WAITING', 100000, 11000, 111000], [$done['status'], $done['subtotal'], $done['ppn_amount'], $done['total']]);

        $this->actingAsRole('direktur');
        $this->postJson("{$url}/decide", ['action' => 'APPROVE'])->assertOk()->assertJsonPath('data.status', 'CONFIRMED')->assertJsonCount(1, 'data.requests');
        // the warehouse sees no price, nor where it came from
        $this->actingAsRole('admin_gudang');
        $seen = $this->getJson($url)->assertOk()->json('data.lines.0');
        $this->assertSame([null, null], [$seen['price'], $seen['price_source']]);
        $this->getJson("/api/sales-orders/prices?customer_id={$this->customer->id}")->assertForbidden();
    }

    public function test_the_price_follows_the_unit_ordered_and_a_hand_typed_price_its_dates(): void
    {
        $this->actingAsRole('sales');
        $box = Unit::factory()->create(['code' => 'BOX']);
        DB::table('item_unit_conversions')->insert(['item_id' => $this->pen->id, 'unit_id' => $box->id, 'ratio' => 12]);
        $si = fn (array $x) => $this->postJson('/api/sales-information', $x + ['kind' => 'PRICE', 'title' => 'Harga', 'item_id' => $this->pen->id, 'unit' => 'PCS'])->assertCreated();
        $si(['price' => 1000, 'customer_id' => $this->customer->id]);
        $si(['price' => 900]); // for every customer: the customer's own goes first
        $si(['price' => 800, 'customer_id' => $this->customer->id, 'valid_until' => now()->subDay()->toDateString()]); // over
        $si(['price' => 2500, 'item_id' => $this->book->id]);
        $o = $this->postJson('/api/sales-orders', $this->payload(['delivery_method' => 'PICKUP', 'lines' => [['item_id' => $this->pen->id, 'qty' => 2, 'unit' => 'BOX'], ['item_id' => $this->book->id, 'qty' => 1]]]))->assertCreated()->json('data');
        $this->assertEquals([12000, 2500], array_column($o['lines'], 'price'));
        // changed while a draft: priced again
        $o = $this->putJson("/api/sales-orders/{$o['id']}", $this->payload(['delivery_method' => 'PICKUP', 'lines' => [['item_id' => $this->pen->id, 'qty' => 2, 'price' => 1]]]))->assertOk()->json('data');
        $this->assertEquals([1000, 2000], [$o['lines'][0]['price'], $o['subtotal']]);
    }

    public function test_a_service_of_the_master_has_no_unit_and_is_still_sold(): void
    {
        $this->actingAsRole('super_admin');
        $id = $this->postJson('/api/items', ['code' => 'JSA.001', 'description' => 'JASA PASANG', 'product_kind' => 'JASA', 'unit_id' => $this->pen->unit_id])->assertCreated()->json('data.id');
        $this->assertNull(Item::find($id)->unit_id);
        $this->putJson("/api/items/{$id}", ['product_kind' => 'JASA', 'unit_id' => $this->pen->unit_id])->assertOk();
        $this->assertNull(Item::find($id)->unit_id);
        $sales = $this->actingAsRole('sales');
        $this->quoted($sales, [['item_id' => $id, 'qty' => 1, 'unit' => 'kunjungan', 'price' => 300000]]);
        $o = $this->postJson('/api/sales-orders', $this->payload(['delivery_method' => 'PICKUP', 'lines' => [['item_id' => $id, 'qty' => 2]]]))->assertCreated()->json('data');
        $this->assertEquals(['KUNJUNGAN', null, 300000, 600000], [$o['lines'][0]['unit'], $o['lines'][0]['base_unit'], $o['lines'][0]['price'], $o['subtotal']]);
    }

    public function test_the_direktur_alone_approves_an_order(): void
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
        $this->assertSame([], $this->getJson('/api/approvals/purchasing')->json('data.so') ?? []);
        $this->postJson("{$url}/decide", ['action' => 'APPROVE'])->assertForbidden();
        $this->actingAsRole('direktur');
        $this->assertSame('DIREKTUR', $this->getJson('/api/approvals/purchasing')->assertOk()->json('data.so.0.step'));
        $this->postJson("{$url}/decide", ['action' => 'RETURN', 'note' => 'diskon terlalu besar'])->assertOk()->assertJsonPath('data.status', 'DRAFT');
        $this->getJson('/api/approvals/purchasing?scope=done')->assertOk()->assertJsonPath('data.0.type', 'SO')->assertJsonPath('data.0.decision', 'Sent back');
        Sanctum::actingAs($sales);
        $this->assertSame('diskon terlalu besar', $this->getJson($url)->json('data.approval.return_note'));
        $this->postJson("{$url}/submit")->assertOk()->assertJsonPath('data.approval.stage', 'DIREKTUR');
        // one sent before the Manager's step was dropped waits for the Direktur too
        DB::table('sales_orders')->where('id', $o['id'])->update(['approval_stage' => 'MANAGER']);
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
        $this->approveRequest($ir['id']);
        $this->assertSame('SIAP_DISERAHKAN', ItemRequest::find($ir['id'])->status);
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

    public function test_goods_not_in_stock_are_followed_through_the_pr_and_the_po(): void
    {
        config(['stockwise.po_requires_pi' => false]);
        DB::table('inventory')->where('item_id', $this->pen->id)->update(['actual_qty' => 0]);
        [, $url] = $this->approved();
        $this->actingAsRole('super_admin');
        $this->assertSame([], $this->getJson($url)->json('data.purchasing')); // not looked at yet
        $ir = $this->getJson($url)->json('data.requests.0.id');
        $lines = $this->getJson("/api/item-requests/{$ir}")->json('data.lines');
        $this->postJson("/api/item-requests/{$ir}/process", ['lines' => collect($lines)->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        $this->approveRequest($ir);
        $this->actingAsRole('super_admin');
        $at = function () use ($url) {
            $d = $this->getJson($url)->assertOk()->json('data');
            $this->assertCount(1, $d['purchasing']); // the books are in stock
            $this->assertSame('PULPEN', $d['purchasing'][0]['item']);
            $this->assertTrue($d['prepared']);

            return array_values(array_intersect_key($d['purchasing'][0], ['number' => 1, 'step' => 1, 'stage' => 1]));
        };
        $draft = PpbDraft::where('item_request_id', $ir)->sole();
        $this->assertSame([$draft->number, 'PR', 'Draft PR'], $at());
        $this->postJson("/api/ppb-drafts/{$draft->id}/submit", ['no_ppb' => 'PPB/SO/1', 'tgl_ppb' => now()->toDateString()])->assertOk();
        $this->assertSame(['PPB/SO/1', 'PR', 'Waiting for the Manager'], $at());
        $ppb = DB::table('ppb')->where('no_ppb', 'PPB/SO/1')->value('id');
        $this->postJson("/api/ppb/{$ppb}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->assertSame(['PPB/SO/1', 'PR', 'Waiting for the Direktur'], $at());
        $this->actingAsRole('direktur');
        $this->postJson("/api/ppb/{$ppb}/approval", ['action' => 'APPROVE'])->assertOk();
        $this->actingAsRole('super_admin');
        $this->assertSame(['PPB/SO/1', 'PO', 'PR approved, PO not made yet'], $at());

        $po = PurchaseOrder::sole();
        $line = $po->items()->sole();
        $this->putJson("/api/purchase-orders/{$po->id}/complete", ['vendor_id' => Vendor::factory()->create()->id, 'lines' => [['id' => $line->id, 'qty' => 10, 'unit_price' => 1000]]])->assertOk();
        $this->assertSame([$po->refresh()->number, 'PO', 'Waiting for PO approval'], $at());
        $this->actingAsRole('direktur');
        $this->postJson("/api/purchase-orders/{$po->id}/approve")->assertOk();
        $this->actingAsRole('super_admin');
        $this->assertSame([$po->number, 'PO', 'Waiting for the goods'], $at());
        $line->update(['qty_received' => 4]);
        $this->assertSame('Partly received', $at()[2]);
        $line->update(['qty_received' => 10]);
        $this->assertSame([$po->number, 'DONE', 'Goods received'], $at());
    }

    public function test_the_api_carries_the_delivery_method_and_a_change_of_it_moves_updated_at(): void
    {
        $sales = $this->actingAsRole('sales');
        $o = $this->legacy($sales, $this->payload());
        DB::table('sales_orders')->where('id', $o->id)->update(['updated_at' => now()->subDays(2)]);
        $since = ['updated_since' => now()->subDay()->toIso8601String()];
        $read = fn (array $f = []) => app(DataReader::class)->page('sales_orders', $f, new \App\Services\Integration\Access(['sales_orders.read']))->first();
        $this->assertSame('COURIER', $read()['delivery_method']);
        $this->assertNull($read($since));
        // delivered by us: the DMS picks the driver, a note about one is not kept
        app(SalesOrderService::class)->update($o->refresh(), $sales, $this->payload(['delivery_method' => 'DELIVERY', 'delivery_note' => 'Budi']));
        $this->assertSame(['DELIVERY', null], [$read($since)['delivery_method'], $read()['delivery_note']]);
    }

    public function test_the_api_tells_which_warehouses_its_goods_are_picked_up_from(): void
    {
        // 10 pens: 7 lie in the first warehouse, the rest in another one
        $first = DB::table('inventory')->where('item_id', $this->pen->id)->value('warehouse_id');
        $second = Warehouse::factory()->create(['code' => 'GD-B', 'address' => 'Jl. Gudang B'])->id;
        DB::table('inventory')->where('item_id', $this->pen->id)->update(['actual_qty' => 7]);
        app(StockLedgerService::class)->openingBalance($this->pen->id, $second, 5);
        [$id, $url] = $this->approved();
        DB::table('sales_orders')->where('id', $id)->update(['updated_at' => now()->subDays(2)]);
        DB::table('item_requests')->update(['updated_at' => now()->subDays(2)]);
        $read = fn (array $f = []) => app(DataReader::class)->page('sales_orders', $f, new \App\Services\Integration\Access(['sales_orders.read']))->first();
        $this->assertSame([], $read()['pickups']); // the warehouse has not looked at it yet
        $this->assertSame('IN_VERIFICATION', $read()['progress']);
        $this->assertSame(['COURIER', 'JNE'], [$read()['delivery_method'], $read()['delivery_note']]);
        $since = ['updated_since' => now()->subDay()->toIso8601String()];
        $this->assertNull($read($since));

        $ir = $this->getJson($url)->json('data.requests.0.id');
        $this->actingAsRole('super_admin');
        $lines = $this->getJson("/api/item-requests/{$ir}")->json('data.lines');
        $this->postJson("/api/item-requests/{$ir}/process", ['lines' => collect($lines)->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        $this->assertNull($read($since)['pickups'][0] ?? null); // not before the approvals
        $dms = fn (array $f = []) => app(DataReader::class)->page('sales_orders', $f, new \App\Services\Integration\Access(['sales_orders.read', 'only:sales_orders.prepared']))->first();
        $this->assertNull($dms()); // a delivery system does not get it yet
        $this->assertSame('IN_VERIFICATION', $read()['progress']);
        $this->approveRequest($ir, false);
        $this->actingAsRole('super_admin');
        $stops = fn () => collect($read($since)['pickups'])->mapWithKeys(fn ($p) => [$p['warehouse_code'] => [$p['status'], $p['warehouse_address'], $p['taken_by'], collect($p['items'])->pluck('qty', 'item_code')->all()]])->all();
        $a = DB::table('warehouses')->where('id', $first)->first();
        $this->assertEquals([$a->code => ['PREPARED', $a->address, null, ['PEN.001' => 7, 'BUK.001' => 2]], 'GD-B' => ['PREPARED', 'Jl. Gudang B', null, ['PEN.001' => 3]]], $stops());

        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
        $f = DB::table('item_request_fulfillments')->value('id');
        $this->assertSame([], $this->getJson($url)->json('data.ready'));
        $this->assertSame(['PREPARED', null], [$read()['progress'], $read()['pickups'][0]['ready_photo_url']]);
        $this->assertSame('PREPARED', $dms($since)['progress']); // now it does
        $this->assertSame(['verified', 'manager', 'director', 'prepared'], array_keys($this->getJson($url)->json('data.request_log'))); // the steps on the order's page
        // Ready to ship: the photo may be left out; the order and the DMS see it at once
        $this->postJson("/api/item-requests/{$ir}/fulfillments/{$f}/confirm", ['photo' => $png])->assertOk()->assertJsonPath('data.fulfillments.0.ready.photo', true)->assertJsonPath('data.status', 'SIAP_DISERAHKAN');
        $this->assertSame(['READY', 'READY'], array_column($read($since)['pickups'], 'status'));
        $this->assertNotNull($read($since)['pickups'][0]['ready_at']);
        $this->assertSame(['READY_FOR_PICKUP', url("/api/v1/pickup-photos/{$f}-ready"), null], [$read()['progress'], $read()['pickups'][0]['ready_photo_url'], $read()['pickups'][0]['pickup_photo_url']]);
        $may = new \App\Services\Integration\Access(['sales_orders.read']);
        $this->assertSame('ready', DataReader::pickupPhoto("{$f}-ready", $may)?->slot);
        $this->assertNull(DataReader::pickupPhoto("{$f}-pickup", $may)); // not picked up yet
        $this->assertNull(DataReader::pickupPhoto("{$f}-signature", $may));
        $this->assertNull(DataReader::pickupPhoto("{$f}-ready", new \App\Services\Integration\Access(['sales_orders.read', 'hide:sales_orders.pickups.ready_photo_url'])));
        $this->getJson($url)->assertJsonPath('data.ready.0.id', $f)->assertJsonPath('data.ready.0.photo', true);
        $this->get("{$url}/shipments/{$f}/photo?slot=ready")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->postJson("/api/item-requests/{$ir}/fulfillments/{$f}/confirm")->assertUnprocessable(); // said once
        // Pickup
        $this->postJson("/api/item-requests/{$ir}/fulfillments/{$f}/handover", ['photo' => $png, 'signature' => $png, 'received_by' => 'Budi (driver)', 'note' => 'B 1 XY'])->assertOk();
        $this->getJson($url)->assertJsonPath('data.ready', [])->assertJsonPath('data.shipments.0.ready.photo', true);
        $this->assertSame(['PICKED_UP', url("/api/v1/pickup-photos/{$f}-pickup")], [$read()['progress'], $read()['pickups'][0]['pickup_photo_url']]);
        $this->assertSame('handover', DataReader::pickupPhoto("{$f}-pickup", $may)?->slot);
        DB::table('warehouse_gate_links')->update(['owner_type' => 'X']); // goods of something else than a Sales Order
        $this->assertNull(DataReader::pickupPhoto("{$f}-pickup", $may));
        DB::table('warehouse_gate_links')->update(['owner_type' => SalesOrderService::OWNER]);
        $this->assertEquals([$a->code => ['HANDED_OVER', $a->address, 'Budi (driver)', ['PEN.001' => 7, 'BUK.001' => 2]], 'GD-B' => ['HANDED_OVER', 'Jl. Gudang B', 'Budi (driver)', ['PEN.001' => 3]]], $stops());
    }

    public function test_a_delivery_system_hears_when_the_prepared_goods_are_taken_back_and_when_they_are_being_bought(): void
    {
        [, $url] = $this->approved();
        $ir = $this->getJson($url)->json('data.requests.0.id');
        $dms = fn (array $f = []) => app(DataReader::class)->page('sales_orders', $f, new \App\Services\Integration\Access(['sales_orders.read', 'only:sales_orders.prepared']))->first();
        $this->actingAsRole('super_admin');
        $lines = $this->getJson("/api/item-requests/{$ir}")->json('data.lines');
        $this->postJson("/api/item-requests/{$ir}/process", ['lines' => collect($lines)->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        $this->approveRequest($ir, false);
        $this->actingAsRole('super_admin');
        $f = \App\Models\ItemRequestFulfillment::where('item_request_id', $ir)->sole();
        foreach (['sales_orders', 'item_requests', 'item_request_fulfillments'] as $t) {
            DB::table($t)->update(['updated_at' => now()->subDays(2)]);
        }
        DB::table('item_request_approvals')->update(['created_at' => now()->subDays(2)]);
        $since = ['updated_since' => now()->subDay()->toIso8601String()];
        $this->assertNull($dms($since));
        // nothing of it is handed over after all: the delivery order is gone, and that is news too
        $this->postJson("/api/item-requests/{$ir}/fulfillments/{$f->id}/confirm", ['quantities' => $f->lines->mapWithKeys(fn ($l) => [$l->id => 0])->all()])->assertOk();
        $this->assertNull($f->fresh());
        $this->assertSame([[], 'AT_WAREHOUSE'], [$dms($since)['pickups'], $dms()['progress']]);
        $this->assertGreaterThan(now()->subDay()->toIso8601String(), $dms()['updated_at']);
        foreach (['MENUNGGU_PENGADAAN', 'MENUNGGU_BARANG'] as $s) {
            DB::table('item_requests')->update(['status' => $s]);
            $this->assertSame('WAITING_PURCHASE', $dms()['progress']);
        }
    }

    public function test_each_item_names_its_warehouse_and_the_goods_and_the_api_follow_it(): void
    {
        $home = DB::table('inventory')->where('item_id', $this->pen->id)->value('warehouse_id');
        $other = Warehouse::factory()->create(['code' => 'GD-B', 'address' => 'Jl. Gudang B'])->id;
        $this->pen->update(['default_warehouse_id' => $home]);
        app(StockLedgerService::class)->openingBalance($this->pen->id, $other, 20); // less than at home
        DB::table('inventory')->where(['item_id' => $this->pen->id, 'warehouse_id' => $home])->update(['actual_qty' => 50]);
        $sales = $this->actingAsRole('sales');
        $this->getJson("/api/sales-orders/items/{$this->pen->id}/units")->assertOk()->assertJsonMissingPath('warehouses'); // the form does not ask it
        $at = fn ($o) => $o->lines()->where('item_id', $this->pen->id)->value('warehouse_id');
        $payload = $this->payload();
        $pen = collect($payload['lines'])->search(fn ($l) => ($l['item_id'] ?? null) === $this->pen->id);
        // nothing chosen: the master's
        $o = $this->legacy($sales, $payload);
        $this->assertSame($home, $at($o));
        $service = app(SalesOrderService::class);
        $payload['lines'][$pen]['warehouse_id'] = $other;
        $service->update($o->refresh(), $sales, $payload);
        $this->assertSame($other, $at($o));
        $line = collect(app(DataReader::class)->page('sales_orders', [], new \App\Services\Integration\Access(['sales_orders.read']))->first()['items'])->firstWhere('item_code', 'PEN.001');
        $this->assertSame(['GD-B', 'Jl. Gudang B'], [$line['warehouse_code'], $line['warehouse_address']]);
        $this->assertSame($other, SalesOrderService::pickupWarehouse($o->id, $this->pen->id));
        // a warehouse that is not used any more is refused
        Warehouse::whereKey($other)->update(['is_active' => false]);
        try {
            $service->update($o->refresh(), $sales, $payload);
            $this->fail('accepted');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Gudang PEN.001', $e->getMessage());
        }
    }

    public function test_the_goods_are_held_in_the_warehouse_the_order_names(): void
    {
        $other = Warehouse::factory()->create(['code' => 'GD-B'])->id;
        app(StockLedgerService::class)->openingBalance($this->pen->id, $other, 12); // the other one holds more
        [$id, $url] = $this->approved();
        DB::table('sales_order_lines')->where(['sales_order_id' => $id, 'item_id' => $this->pen->id])->update(['warehouse_id' => $other]);
        $ir = $this->getJson($url)->json('data.requests.0.id');
        $this->actingAsRole('super_admin');
        $lines = $this->getJson("/api/item-requests/{$ir}")->json('data.lines');
        $this->postJson("/api/item-requests/{$ir}/process", ['lines' => collect($lines)->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        $this->approveRequest($ir);
        $this->assertEquals([$other], DB::table('stock_movements')->where(['item_id' => $this->pen->id, 'movement_type' => 'RESERVATION'])->pluck('warehouse_id')->all());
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
        $this->approveRequest($ir['id'], false);
        $this->assertSame('DISIAPKAN', ItemRequest::find($ir['id'])->status);
        $this->assertSame(['Jl. Kirim 1'], DB::table('npbg')->distinct()->pluck('alamat_kirim')->all());

        $this->actingAsRole('super_admin');
        $req = $this->getJson("/api/item-requests/{$ir['id']}")->assertOk()->json('data');
        $this->assertSame('Siapkan pengiriman ke pelanggan', $req['status_label']);
        $this->assertStringContainsString('pengiriman', collect($req['timeline'])->firstWhere('key', 'SERAH_TERIMA')['label']);
        $this->assertSame(['DIKIRIM', 'VALIDASI', 'MANAGER', 'DIREKTUR', 'SERAH_TERIMA'], array_column($req['timeline'], 'key'));
        $this->assertSame(['done', 'done', 'current'], array_column(array_slice($req['timeline'], 2), 'state'));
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
        foreach (['CEK_LAPANGAN', 'APPROVAL_MANAGER', 'DISIAPKAN', 'MENUNGGU_PENGADAAN', 'DIPENUHI_SEBAGIAN'] as $status) {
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
        // an older order with a line typed freely (no longer made since 2026-12-21): matched by the warehouse
        $o = ['id' => $this->legacy($sales, ['customer_id' => $this->customer->id, 'order_date' => now()->toDateString(), 'delivery_method' => 'DELIVERY', 'lines' => [
            ['item_id' => $this->pen->id, 'qty' => 2],
            ['item_id' => $this->book->id, 'qty' => 3, 'unit' => 'PCS', 'note' => 'sampul biru'],
        ]])->id];
        DB::table('sales_order_lines')->where('sales_order_id', $o['id'])->where('item_id', $this->book->id)->update(['item_id' => null, 'item_code' => null, 'description' => 'buku tulis tebal']);
        $url = "/api/sales-orders/{$o['id']}";
        $this->getJson($url)->assertJsonPath('data.lines.1.free', true)->assertJsonPath('data.lines.1.item_id', null);
        $this->postJson("{$url}/submit")->assertOk();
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

    public function test_one_customer_has_several_locations(): void
    {
        $this->actingAsRole('sales');
        $c = $this->postJson('/api/customers', ['name' => 'PT BANYAK', 'address' => 'Jl. Pusat 1', 'locations' => [
            ['name' => 'Pabrik Gresik', 'address' => 'Jl. Gresik 2', 'contact_person' => 'Budi', 'phone' => '0812'],
            ['name' => 'Gudang Cilegon', 'address' => 'Jl. Cilegon 3'],
        ]])->assertCreated()->assertJsonCount(2, 'data.locations')->json('data');
        [$cilegon, $gresik] = $c['locations'];
        $this->assertSame(['Gudang Cilegon', 'Pabrik Gresik', 'Budi'], [$cilegon['name'], $gresik['name'], $gresik['contact_person']]);
        $url = "/api/customers/{$c['id']}";

        // found by a location; other fields saved alone leave the locations
        $this->getJson('/api/customers?search=cilegon')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'PT BANYAK')->assertJsonCount(2, 'data.0.locations');
        $this->putJson($url, ['phone' => '031'])->assertOk()->assertJsonCount(2, 'data.locations');
        // the list sent replaces the old one: one kept (changed), one removed, one new
        $after = $this->putJson($url, ['locations' => [['id' => $gresik['id'], 'name' => 'Pabrik Gresik', 'address' => 'Jl. Gresik 22'], ['name' => 'Kantor Jakarta', 'address' => 'Jl. Jakarta 4']]])->assertOk()->json('data.locations');
        $this->assertSame([['Kantor Jakarta', 'Jl. Jakarta 4'], ['Pabrik Gresik', 'Jl. Gresik 22']], array_map(fn ($l) => [$l['name'], $l['address']], $after));
        $this->assertSame($gresik['id'], $after[1]['id']);

        // another customer's location is never taken over
        $other = $this->postJson('/api/customers', ['name' => 'PT LAIN', 'locations' => [['id' => $gresik['id'], 'name' => 'Pabrik', 'address' => 'Jl. Lain']]])->assertCreated()->json('data.locations.0');
        $this->assertNotSame($gresik['id'], $other['id']);
        $this->assertSame('Jl. Gresik 22', DB::table('customer_locations')->where('id', $gresik['id'])->value('address'));

        $this->putJson($url, ['locations' => [['name' => 'A', 'address' => 'x'], ['name' => 'a', 'address' => 'y']]])->assertStatus(422);
        $this->putJson($url, ['locations' => [['name' => 'A']]])->assertStatus(422)->assertJsonValidationErrors('locations.0.address');
        $this->putJson($url, ['locations' => []])->assertOk()->assertJsonCount(0, 'data.locations');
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
