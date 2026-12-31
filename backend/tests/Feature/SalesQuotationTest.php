<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemRequest;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\SalesQuotationService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Sales Quotation → Direktur approval → customer → one Sales Order → warehouse → delivery / backorder.
 * Sales Information is a reference beside it.
 */
class SalesQuotationTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private Item $pen;

    private Item $book;

    private Item $ship;

    private Customer $customer;

    private User $sales;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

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
        $this->ship = Item::factory()->create(['code' => 'JSA.001', 'description' => 'ONGKOS KIRIM', 'unit_id' => null, 'product_kind' => 'JASA', 'is_active' => true]);
        foreach ([$this->pen, $this->book] as $i) {
            app(StockLedgerService::class)->openingBalance($i->id, $wh, 50);
        }
        $this->customer = Customer::create(['name' => 'PT PELANGGAN', 'is_active' => true]);
        $this->sales = $this->actingAsRole('sales', ['name' => 'SARI']);
    }

    private function payload(array $extra = []): array
    {
        return $extra + ['customer_id' => $this->customer->id, 'quotation_date' => now()->toDateString(), 'valid_until' => now()->addDays(14)->toDateString(),
            'ppn_rate' => 11, 'payment_terms' => 'Net 30', 'delivery_terms' => 'Franco gudang pelanggan', 'delivery_method' => 'DELIVERY', 'lines' => [
                ['item_id' => $this->pen->id, 'qty' => 10, 'price' => 5000, 'discount_pct' => 10],
                ['item_id' => $this->book->id, 'qty' => 2, 'price' => 20000],
                ['item_id' => $this->ship->id, 'qty' => 1, 'unit' => 'LOT', 'price' => 15000],
            ]];
    }

    private function asSales(): void
    {
        Sanctum::actingAs($this->sales);
    }

    /** @return array{0:int, 1:string} a submitted and approved quotation */
    private function approvedQuotation(array $extra = []): array
    {
        $this->asSales();
        $q = $this->postJson('/api/sales-quotations', $this->payload($extra))->assertCreated()->json('data');
        $at = "/api/sales-quotations/{$q['id']}";
        $this->postJson("{$at}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$at}/decide", ['action' => 'APPROVE', 'note' => 'ok'])->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->asSales();

        return [$q['id'], $at];
    }

    private function accept(string $at)
    {
        return $this->postJson("{$at}/respond", ['response' => 'ACCEPTED', 'name' => 'Ibu Sinta']);
    }

    /** @return array{0:int, 1:string, 2:int, 3:string} quotation, its url, the Sales Order, its url */
    private function confirmed(): array
    {
        [$id, $at] = $this->approvedQuotation();
        $this->accept($at)->assertOk();
        $so = $this->order($id);

        return [$id, $at, $so->id, "/api/sales-orders/{$so->id}"];
    }

    /** The Sales Order of a quotation, as they were made before orders stood on their own (those run on). */
    private function order(int $id): SalesOrder
    {
        return app(SalesQuotationService::class)->confirm(SalesQuotation::findOrFail($id), $this->sales, now()->addDays(3)->toDateString());
    }

    /** A revision of an approved quotation, as they were made until 2026-12-31 (those run on). */
    private function revision(string $at, string $reason): array
    {
        $new = app(SalesQuotationService::class)->revise(SalesQuotation::findOrFail((int) basename($at)), $this->sales, $reason);

        return $this->getJson("/api/sales-quotations/{$new->id}")->assertOk()->json('data');
    }

    public function test_a_rejected_quotation_is_drafted_again(): void
    {
        $this->asSales();
        $id = $this->postJson('/api/sales-quotations', $this->payload())->assertCreated()->json('data.id');
        $at = "/api/sales-quotations/{$id}";
        $this->postJson("{$at}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$at}/decide", ['action' => 'REJECT', 'note' => 'terlalu murah'])->assertOk();
        $this->asSales();
        $this->assertTrue($this->getJson($at)->json('data.can.revise'));
        $this->postJson("{$at}/revise")->assertStatus(422); // a reason is needed
        $this->postJson("{$at}/revise", ['reason' => 'harga baru'])->assertCreated()->assertJsonPath('data.status', 'DRAFT');
    }

    public function test_the_last_price_is_the_one_quoted_to_the_same_delivery_address(): void
    {
        $line = fn (float $price) => ['lines' => [['item_id' => $this->pen->id, 'qty' => 1, 'price' => $price, 'discount_pct' => 5]]];
        $this->approvedQuotation(['delivery_address' => 'Jl. Gresik 1'] + $line(5000));
        [$second] = $this->approvedQuotation(['delivery_address' => ' jl.  gresik 1 '] + $line(5500));
        $this->approvedQuotation(['delivery_address' => 'Jl. Malang 2'] + $line(7000));
        $this->postJson('/api/sales-quotations', $this->payload(['delivery_address' => 'Jl. Gresik 1'] + $line(1)))->assertCreated(); // a draft is no price yet

        $url = "/api/sales-quotations/last-prices?customer_id={$this->customer->id}";
        $rows = collect($this->getJson($url)->assertOk()->json('data'));
        $this->assertEqualsCanonicalizing([5500, 7000], $rows->pluck('price')->all());
        $this->assertEquals(5, $rows[0]['discount_pct']);
        $this->assertEqualsCanonicalizing([5000, 7000], array_column($this->getJson("{$url}&except={$second}")->json('data'), 'price'));
        $other = Customer::create(['name' => 'PT LAIN', 'is_active' => true]);
        $this->assertSame([], $this->getJson("/api/sales-quotations/last-prices?customer_id={$other->id}")->json('data'));
        $this->actingAsRole('admin_gudang');
        $this->getJson($url)->assertForbidden();
    }

    // ------------------------------------------------------------------ SQ

    public function test_a_quotation_is_created_with_items_and_text_lines_and_checked(): void
    {
        $q = $this->postJson('/api/sales-quotations', $this->payload())->assertCreated()->json('data');
        $this->assertMatchesRegularExpression('#^SQ/[IVX]+/\d{2}/001$#', $q['number']);
        $this->assertSame(['DRAFT', 0, ['ITEM', 'ITEM', 'ITEM']], [$q['status'], $q['revision'], array_column($q['lines'], 'line_type')]);
        $this->assertEquals([45000, 40000, 15000], array_column($q['lines'], 'line_total'));
        $this->assertEquals([100000, 11000, 111000], [$q['subtotal'], $q['ppn_amount'], $q['total']]);
        $line = fn (array $l) => $this->payload(['lines' => [$l + ['item_id' => $this->pen->id, 'qty' => 1, 'price' => 1]]]);
        $this->postJson('/api/sales-quotations', $line(['qty' => 0]))->assertStatus(422);
        $this->postJson('/api/sales-quotations', $line(['price' => -1]))->assertStatus(422);
        $this->postJson('/api/sales-quotations', $line(['price' => null]))->assertStatus(422);
        $this->postJson('/api/sales-quotations', $line(['discount_pct' => 101]))->assertStatus(422);
        $this->postJson('/api/sales-quotations', $line(['unit' => 'XXX']))->assertStatus(422);
        $this->postJson('/api/sales-quotations', $line(['item_id' => 999999]))->assertStatus(422); // only the Product Master
        // the name comes from the Product Master: a line typed freely or a text line is refused
        $this->postJson('/api/sales-quotations', $this->payload(['lines' => [['line_type' => 'TEXT', 'description' => 'Ongkos kirim', 'qty' => 1, 'price' => 1]]]))
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.item_id');
        $this->postJson('/api/sales-quotations', $this->payload(['lines' => [['line_type' => 'FREE', 'description' => 'Regulator', 'qty' => 1, 'price' => 1]]]))->assertStatus(422);
        $this->postJson('/api/sales-quotations', $this->payload(['lines' => [['description' => 'Regulator', 'qty' => 1, 'price' => 1]]]))->assertStatus(422);
        // and the master's name is kept, whatever is sent
        $named = $this->postJson('/api/sales-quotations', $this->payload(['lines' => [['item_id' => $this->pen->id, 'description' => 'pena biru', 'qty' => 1, 'price' => 1]]]))->assertCreated();
        $named->assertJsonPath('data.lines.0.description', 'PULPEN');
        $this->postJson('/api/sales-quotations', $this->payload(['ppn_rate' => 5]))->assertStatus(422);
        $this->postJson('/api/sales-quotations', $this->payload(['valid_until' => now()->subDay()->toDateString()]))->assertStatus(422);
        $this->postJson('/api/sales-quotations', $this->payload(['lines' => [['item_id' => $this->pen->id, 'qty' => 1, 'price' => 1], ['item_id' => $this->pen->id, 'qty' => 1, 'price' => 2]]]))->assertStatus(422); // twice, but not at two prices
        // edited while a draft
        $this->putJson("/api/sales-quotations/{$q['id']}", $this->payload(['ppn_rate' => 0]))->assertOk()->assertJsonPath('data.total', 100000);
        $this->getJson('/api/sales-quotations?search=ongkos+pelanggan')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_the_form_keeps_business_unit_contact_billing_address_terms_and_sections(): void
    {
        $this->asSales();
        $workshop = DB::table('workshops')->insertGetId(['name' => 'WS CILEGON', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $liquid = Item::factory()->create(['code' => 'LIQ.001', 'description' => 'LIQUID NITROGEN', 'unit_id' => $this->pen->unit_id, 'is_active' => true, 'product_kind' => 'LIQUID']);
        $q = $this->postJson('/api/sales-quotations', $this->payload([
            'contact_person' => 'Budi', 'billing_address' => 'Jl. Tagihan 9', 'sender_name' => 'SARI', 'terms_conditions' => 'Harga belum termasuk ongkir', 'rfq_reference' => 'RFQ-77',
            'lines' => [['item_id' => $this->pen->id, 'qty' => 1, 'price' => 1000, 'section' => 'Area A'], ['item_id' => $liquid->id, 'qty' => 2, 'price' => 500]],
        ]))->assertCreated()->json('data');
        $this->assertSame(['Surya Inti Gas', 'Budi', 'Jl. Tagihan 9', 'SARI', 'Harga belum termasuk ongkir', 'RFQ-77'],
            [$q['business_unit'], $q['contact_person'], $q['billing_address'], $q['sender_name'], $q['terms_conditions'], $q['rfq_reference']]);
        $this->assertSame(['Area A', null], array_column($q['lines'], 'section'));
        $this->assertSame('LIQUID', $q['lines'][1]['kind']);
        $this->postJson('/api/sales-quotations', $this->payload(['business_unit' => 'PT LAIN']))->assertStatus(422);
        // an older quotation has a workshop in this field: still shown
        $old = $this->postJson('/api/sales-quotations', $this->payload())->assertCreated()->json('data.id');
        DB::table('sales_quotations')->where('id', $old)->update(['workshop_id' => $workshop]);
        $this->getJson("/api/sales-quotations/{$old}")->assertJsonPath('data.billing_address', 'WS CILEGON');
        $opts = $this->getJson("/api/sales-quotations/form-options?customer_id={$this->customer->id}")->assertOk()->json('data');
        $this->assertSame(['Budi'], $opts['contacts']);
        $this->assertSame('Harga belum termasuk ongkir', $opts['last_terms']);
        $this->assertSame(['LIQ.001'], array_column($this->getJson('/api/items/lookup?search=LIQ&kind=LIQUID')->assertOk()->json('data'), 'code'));
        $this->assertSame([], $this->getJson('/api/items/lookup?search=LIQ&kind=BARANG')->json('data'));
    }

    public function test_it_is_locked_once_submitted_and_only_the_direktur_decides(): void
    {
        $q = $this->postJson('/api/sales-quotations', $this->payload())->json('data');
        $at = "/api/sales-quotations/{$q['id']}";
        $this->postJson("{$at}/confirm")->assertStatus(422); // not before the approval
        $this->postJson("{$at}/submit", ['note' => 'pelanggan lama'])->assertOk()->assertJsonPath('data.status', 'WAITING');
        $this->putJson($at, $this->payload(['lines' => [['item_id' => $this->pen->id, 'qty' => 10, 'price' => 1]]]))->assertStatus(422);
        $this->postJson("{$at}/decide", ['action' => 'APPROVE'])->assertForbidden(); // Sales does not approve
        $this->actingAsRole('manager');
        $this->postJson("{$at}/decide", ['action' => 'APPROVE'])->assertForbidden();
        $this->getJson($at)->assertOk(); // Management reads it

        $this->actingAsRole('direktur');
        $inbox = $this->getJson('/api/approvals/purchasing')->assertOk()->json('data.sq');
        $this->assertSame([$q['number'], 111000.0], [$inbox[0]['number'], (float) $inbox[0]['total']]);
        $this->postJson("{$at}/decide", ['action' => 'REVISION'])->assertStatus(422); // what to revise is said
        $this->postJson("{$at}/decide", ['action' => 'REVISION', 'note' => 'diskon pulpen terlalu besar'])->assertOk()->assertJsonPath('data.status', 'REVISION');
        $this->asSales();
        $this->assertSame('diskon pulpen terlalu besar', $this->getJson($at)->json('data.decision.note'));
        $this->putJson($at, $this->payload(['lines' => [['item_id' => $this->pen->id, 'qty' => 10, 'price' => 5000, 'discount_pct' => 5]]]))->assertOk();
        $this->postJson("{$at}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$at}/decide", ['action' => 'REJECT'])->assertStatus(422);
        $done = $this->postJson("{$at}/decide", ['action' => 'REJECT', 'note' => 'harga di bawah modal'])->assertOk()->assertJsonPath('data.status', 'REJECTED')->json('data');
        $this->assertSame(['REJECTED', 'harga di bawah modal'], [$done['decision']['value'], $done['decision']['note']]);
        $this->postJson("{$at}/decide", ['action' => 'APPROVE'])->assertStatus(422); // decided once
        // in the History of who decided it: once, with the last decision; not in anybody else's
        $past = $this->getJson('/api/approvals/purchasing?scope=done')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['SQ', $q['number'], 'Rejected', 'harga di bawah modal'], [$past['type'], $past['number'], $past['decision'], $past['note']]);
        $this->actingAsRole('direktur');
        $this->getJson('/api/approvals/purchasing?scope=done')->assertOk()->assertExactJson(['data' => []]);
        $this->asSales();
        $this->postJson("{$at}/confirm")->assertStatus(422)->assertSeeText('ditolak');
    }

    public function test_the_warehouse_and_others_never_see_quotations_or_sales_information(): void
    {
        [, $at] = $this->approvedQuotation();
        foreach (['admin_gudang', 'karyawan', 'purchasing'] as $role) {
            $this->actingAsRole($role);
            $this->getJson($at)->assertForbidden();
            $this->getJson('/api/sales-quotations')->assertForbidden();
            $this->getJson('/api/sales-information')->assertForbidden();
            $this->postJson('/api/sales-quotations', $this->payload())->assertForbidden();
        }
        $this->actingAsRole('direktur');
        $this->postJson('/api/sales-quotations', $this->payload())->assertForbidden(); // approves, does not sell
        $this->postJson('/api/sales-information', ['kind' => 'NOTE', 'title' => 'x'])->assertForbidden();
    }

    // ------------------------------------------------------------------ closed

    public function test_agreed_by_the_direktur_and_the_customer_it_is_closed(): void
    {
        [$id, $at] = $this->approvedQuotation();
        $this->assertSame(0, $this->getJson('/api/sales-quotations?status=CLOSED')->json('meta.total'));
        $this->postJson("{$at}/confirm")->assertStatus(422)->assertSeeText('belum menyetujui');
        $q = $this->accept($at)->assertOk()->assertJsonPath('data.status', 'CLOSED')->json('data');
        $this->assertSame([false, false, false, false, true], [$q['can']['revise'], $q['can']['cancel'], $q['can']['respond'], $q['can']['confirm'], $q['can']['order']]);
        $this->postJson("{$at}/revise", ['reason' => 'x'])->assertStatus(422)->assertSeeText('tidak bisa direvisi');
        $this->postJson("{$at}/cancel", ['reason' => 'x'])->assertStatus(422)->assertSeeText('Closed');
        $this->assertSame([1, 0], [$this->getJson('/api/sales-quotations?status=CLOSED')->json('meta.total'), $this->getJson('/api/sales-quotations?status=DRAFT,APPROVED,EXPIRED')->json('meta.total')]);
        // it stays closed after its validity
        DB::table('sales_quotations')->where('id', $id)->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->getJson($at)->assertJsonPath('data.status', 'CLOSED');
        $this->assertSame(0, $this->getJson('/api/sales-quotations?status=APPROVED,EXPIRED')->json('meta.total'));
        // the order is made on its own, from Sales Orders; no PO is recorded here
        $this->assertSame(0, SalesOrder::count());
        $this->postJson("{$at}/check-po")->assertNotFound();
    }

    public function test_an_expired_or_declined_quotation_is_not_confirmed(): void
    {
        [$id, $at] = $this->approvedQuotation();
        DB::table('sales_quotations')->where('id', $id)->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->getJson($at)->assertJsonPath('data.status', 'EXPIRED');
        $this->assertSame(1, $this->getJson('/api/sales-quotations?status=EXPIRED')->json('meta.total'));
        $this->postJson("{$at}/confirm")->assertStatus(422)->assertSeeText('berlaku');

        [, $at2] = $this->approvedQuotation();
        $this->postJson("{$at2}/respond", ['response' => 'DECLINED', 'name' => 'Ibu Sinta', 'note' => 'harga kompetitor lebih murah'])->assertOk()->assertJsonPath('data.customer_response.value', 'DECLINED');
        $this->postJson("{$at2}/respond", ['response' => 'ACCEPTED', 'name' => 'Ibu Sinta'])->assertStatus(422); // once
    }

    public function test_a_changed_approved_quotation_is_never_confirmed(): void
    {
        [$id, $at] = $this->approvedQuotation();
        $this->accept($at)->assertOk();
        // a price changed behind the approval (not through the app): the fingerprint no longer matches
        DB::table('sales_quotation_lines')->where('sales_quotation_id', $id)->where('item_id', $this->pen->id)->update(['price' => 4000]);
        $this->postJson("{$at}/confirm")->assertStatus(422)->assertSeeText('berubah setelah disetujui');
    }

    // ------------------------------------------------------------------ to the Sales Order and the warehouse

    public function test_confirmed_it_makes_one_sales_order_that_inherits_it_and_moves_no_stock(): void
    {
        [$id, $at, $soId, $so] = $this->confirmed();
        $this->postJson("{$at}/confirm")->assertStatus(422); // one quotation, one Sales Order
        $this->assertSame(1, SalesOrder::count());
        $order = $this->getJson($so)->assertOk()->json('data');
        $this->assertSame(['CONFIRMED', null, 'Net 30', $id, false, false], [$order['status'], $order['customer_po'], $order['payment_terms'], $order['quotation']['id'], $order['legacy'], $order['review_required']]);
        $this->assertEquals([5000, 20000, 15000], array_column($order['lines'], 'price'));
        $this->assertEquals([111000], [$order['total']]);
        $this->assertSame(['BARANG', 'BARANG', 'JASA'], array_column($order['lines'], 'kind')); // the service: no stock
        $this->assertEquals([50, 50], [$order['lines'][0]['available'], $order['lines'][1]['available']]);
        $this->getJson($at)->assertJsonPath('data.status', 'CONFIRMED')->assertJsonPath('data.order.id', $soId);

        // the SO made no stock move; the warehouse got one Item Request, without the text line
        $this->assertEquals(50, DB::table('inventory')->where('item_id', $this->pen->id)->value('actual_qty'));
        $ir = $order['requests'][0];
        $lines = DB::table('item_request_lines')->where('item_request_id', $ir['id'])->get();
        $this->assertEqualsCanonicalizing([$this->pen->id, $this->book->id], $lines->pluck('item_id')->all());
        $this->assertSame(['Penjualan', 'PT PELANGGAN'], [ItemRequest::find($ir['id'])->npbg_tipe, ItemRequest::find($ir['id'])->npbg_pelanggan]);
        // the warehouse sees the order and what to ship, not the prices
        $this->actingAsRole('admin_gudang');
        $seen = $this->getJson($so)->assertOk()->json('data');
        $this->assertSame([null, null], [$seen['total'], $seen['lines'][0]['price']]);
    }

    public function test_it_is_delivered_in_part_through_the_ledger_and_the_rest_is_a_backorder(): void
    {
        [, , , $so] = $this->confirmed();
        $ir = $this->getJson($so)->json('data.requests.0');
        $this->actingAsRole('admin_gudang');
        $req = $this->getJson("/api/item-requests/{$ir['id']}")->json('data');
        $this->postJson("/api/item-requests/{$ir['id']}/process", ['lines' => collect($req['lines'])->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])->assertOk();
        DB::table('item_requests')->where('id', $ir['id'])->update(['status' => 'APPROVAL_MANAGER']); // verified before Ready Order existed: made ready after the approvals
        foreach (['manager', 'direktur'] as $role) {
            $this->actingAsRole($role);
            $this->postJson("/api/item-requests/{$ir['id']}/approval", ['action' => 'APPROVE'])->assertOk();
        }
        $this->actingAsRole('admin_gudang');
        $req = $this->getJson("/api/item-requests/{$ir['id']}")->assertOk()->json('data');
        $f = $req['fulfillments'][0];
        $penLine = collect($req['lines'])->firstWhere('item_id', $this->pen->id)['id'];
        // the warehouse has 4 pens ready now: the Delivery Order is fixed at 4, the rest stays open
        $quantities = collect($f['lines'])->mapWithKeys(fn ($fl) => [$fl['id'] => $fl['line_id'] === $penLine ? 4 : $fl['qty']])->all();
        $this->postJson("/api/item-requests/{$ir['id']}/fulfillments/{$f['id']}/confirm", ['quantities' => $quantities])->assertOk();
        $at = "/api/item-requests/{$ir['id']}/fulfillments/{$f['id']}/handover";
        $this->postJson($at, ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Budi (driver)'])->assertOk();
        $this->postJson($at, ['photo' => self::PNG, 'signature' => self::PNG, 'received_by' => 'Budi (driver)'])->assertStatus(422); // posted once

        // only what was handed over left, through the Stock Ledger
        $this->assertEquals(46, DB::table('inventory')->where('item_id', $this->pen->id)->value('actual_qty'));
        $this->assertEquals(48, DB::table('inventory')->where('item_id', $this->book->id)->value('actual_qty'));
        $this->asSales();
        $order = $this->getJson($so)->assertJsonPath('data.delivery', 'PARTIAL')->json('data');
        $this->assertEquals([4, 2], [$order['lines'][0]['issued'], $order['lines'][1]['issued']]);

        // the rest: when that request is done with what is left, a backorder is asked for the 6 pens only
        DB::table('item_requests')->where('id', $ir['id'])->update(['status' => 'SELESAI']);
        $this->assertTrue($this->getJson($so)->json('data.can_request'));
        $back = $this->postJson("{$so}/request-goods")->assertCreated()->json('data');
        $this->assertEquals([[$this->pen->id, 6.0]], DB::table('item_request_lines')->where('item_request_id', $back['id'])->get()->map(fn ($l) => [$l->item_id, (float) $l->qty])->all());
    }

    // ------------------------------------------------------------------ revisions

    public function test_a_revision_keeps_the_old_version_shows_the_changes_and_needs_the_direktur_again(): void
    {
        [$id, $at] = $this->approvedQuotation();
        $this->putJson($at, $this->payload())->assertStatus(422); // an approved version is never edited
        $this->postJson("{$at}/revise", ['reason' => 'pelanggan minta 12 pulpen'])->assertStatus(422)->assertSeeText('tidak bisa direvisi'); // nor revised (2026-12-31)
        $this->assertFalse($this->getJson($at)->json('data.can.revise'));
        $rev = $this->revision($at, 'pelanggan minta 12 pulpen');
        $this->assertSame([1, 'DRAFT', $id], [$rev['revision'], $rev['status'], $rev['previous_id']]);
        $this->assertStringEndsWith('Rev.1', $rev['label']);
        $this->postJson("{$at}/revise", ['reason' => 'lagi'])->assertStatus(422); // one revision at a time
        // the old version cannot be used while it is revised
        $this->accept($at)->assertStatus(422);
        $this->postJson("{$at}/confirm")->assertStatus(422);

        $new = "/api/sales-quotations/{$rev['id']}";
        $lines = $this->payload()['lines'];
        $lines[0]['qty'] = 12;
        $changed = $this->putJson($new, $this->payload(['lines' => $lines]))->assertOk()->json('data');
        $this->assertContains('PEN.001 PULPEN', array_column($changed['changes'], 'field'));
        $this->assertContains('Total', array_column($changed['changes'], 'field'));
        $this->postJson("{$new}/confirm")->assertStatus(422); // not approved yet
        $this->postJson("{$new}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$new}/decide", ['action' => 'APPROVE'])->assertOk();
        $this->asSales();
        // the old version stays as it was, superseded
        $old = $this->getJson($at)->json('data');
        $this->assertSame(['SUPERSEDED', 10.0], [$old['status'], (float) $old['lines'][0]['qty']]);
        $this->assertSame(['SUPERSEDED', 'APPROVED'], array_column($this->getJson($new)->json('data.versions'), 'status'));
        $this->assertSame(1, $this->getJson('/api/sales-quotations')->json('meta.total')); // one quotation, its latest version
        $this->accept($new)->assertOk();
        $so = ['id' => $this->order((int) basename($new))->id];
        $this->assertEquals(12, DB::table('sales_order_lines')->where('sales_order_id', $so['id'])->where('item_id', $this->pen->id)->value('qty'));
    }

    public function test_a_revision_after_the_order_holds_it_until_applied_and_keeps_its_original_reference(): void
    {
        [$id, $at, $soId, $so] = $this->confirmed();
        $ir = $this->getJson($so)->json('data.requests.0');
        $rev = $this->revision($at, 'harga buku naik');
        $new = "/api/sales-quotations/{$rev['id']}";

        // the order is held: not silently changed, the warehouse waits
        $order = $this->getJson($so)->json('data');
        $this->assertSame([true, false], [$order['review_required'], $order['can_request']]);
        $this->assertEquals(20000, $order['lines'][1]['price']);
        $this->actingAsRole('admin_gudang');
        $req = $this->getJson("/api/item-requests/{$ir['id']}")->json('data');
        $this->postJson("/api/item-requests/{$ir['id']}/process", ['lines' => collect($req['lines'])->mapWithKeys(fn ($l) => [$l['id'] => ['item_id' => $l['item_id']]])->all()])
            ->assertStatus(422)->assertSeeText('ditinjau');
        // nor may a request verified before be approved meanwhile
        DB::table('item_requests')->where('id', $ir['id'])->update(['status' => 'APPROVAL_MANAGER']);
        $this->actingAsRole('manager');
        $this->postJson("/api/item-requests/{$ir['id']}/approval", ['action' => 'APPROVE'])->assertStatus(422)->assertSeeText('ditinjau');
        DB::table('item_requests')->where('id', $ir['id'])->update(['status' => 'MENUNGGU']);
        $this->assertEquals(50, DB::table('inventory')->where('item_id', $this->pen->id)->value('actual_qty'));

        // withdrawn: the order goes on as it was
        $this->asSales();
        $this->postJson("{$new}/cancel", ['reason' => 'pelanggan setuju harga lama'])->assertOk();
        $this->assertFalse($this->getJson($so)->json('data.review_required'));

        // a second revision, approved: applied on purpose, after the warehouse request is out of the way
        $rev = $this->revision($at, 'harga buku naik');
        $new = "/api/sales-quotations/{$rev['id']}";
        $lines = $this->payload()['lines'];
        $lines[1]['price'] = 22000;
        $this->putJson($new, $this->payload(['lines' => $lines]))->assertOk();
        $this->postJson("{$new}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("{$new}/decide", ['action' => 'APPROVE'])->assertOk();
        $this->asSales();
        $this->assertTrue($this->getJson($so)->json('data.review_required'));
        $this->postJson("{$new}/cancel", ['reason' => 'x'])->assertStatus(422); // it already replaced the version in force
        $this->accept($new)->assertOk()->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.can.confirm', true); // waits to be applied to its order
        $this->postJson("{$new}/confirm")->assertStatus(422)->assertSeeText('Item Request'); // the warehouse still holds a request
        DB::table('item_requests')->where('id', $ir['id'])->update(['status' => 'DIBATALKAN']);
        $this->assertSame($soId, $this->postJson("{$new}/confirm")->assertCreated()->json('data.id')); // the same order
        $this->assertSame(1, SalesOrder::count());

        $order = $this->getJson($so)->json('data');
        $this->assertSame([false, $id, $rev['id']], [$order['review_required'], $order['quotation']['id'], $order['quotation']['current_id']]);
        $this->assertEquals(22000, $order['lines'][1]['price']);
        $this->assertSame((int) $id, (int) SalesOrder::find($soId)->sales_quotation_id); // never loses its original reference
        $this->assertEquals(20000, DB::table('sales_quotation_lines')->where('sales_quotation_id', $id)->where('item_id', $this->book->id)->value('price')); // history intact
        $this->assertCount(2, $order['requests']); // asked again for the revised order
    }

    // ------------------------------------------------------------------ no customer link

    public function test_a_quotation_has_no_customer_link(): void
    {
        [, $at] = $this->approvedQuotation();
        $this->postJson("{$at}/link")->assertNotFound();
        $q = $this->getJson($at)->assertOk()->json('data');
        $this->assertArrayNotHasKey('link', $q);
        $this->assertArrayNotHasKey('link', $q['can']);
        app('auth')->forgetGuards();
        $this->getJson('/api/public/quotations/'.str_repeat('a', 48))->assertNotFound();
    }

    // ------------------------------------------------------------------ Sales Information

    public function test_sales_information_is_a_reference_with_history_that_never_changes_a_quotation(): void
    {
        $si = $this->postJson('/api/sales-information', ['kind' => 'PRICE', 'customer_id' => $this->customer->id, 'item_id' => $this->pen->id, 'title' => 'Harga kontrak 2026',
            'price' => 4800, 'unit' => 'pcs', 'payment_terms' => 'Net 45'])->assertCreated()->json('data');
        $this->assertEquals(['PCS', 4800, 'PULPEN'], [$si['unit'], $si['price'], $si['item_name']]);
        $this->postJson('/api/sales-information', ['kind' => 'PRICE', 'title' => 'x'])->assertStatus(422); // a price needs an item and a price
        $this->postJson('/api/sales-information', ['kind' => 'NOTE', 'title' => 'x', 'customer_id' => 999999])->assertStatus(422); // the masters only
        $this->postJson('/api/sales-information', ['kind' => 'SPEC', 'item_id' => $this->book->id, 'title' => 'Spesifikasi', 'content' => 'A5, 80 gsm'])->assertCreated();

        $q = $this->postJson('/api/sales-quotations', $this->payload())->json('data');
        $this->assertEqualsCanonicalizing(['PRICE', 'SPEC'], array_column($q['references'], 'kind'));
        $this->assertSame(1, count($this->getJson("/api/sales-information/reference?customer_id={$this->customer->id}&item_ids={$this->pen->id}")->json('data')));

        $this->putJson("/api/sales-information/{$si['id']}", ['kind' => 'PRICE', 'customer_id' => $this->customer->id, 'item_id' => $this->pen->id, 'title' => 'Harga kontrak 2026', 'price' => 4500, 'unit' => 'PCS', 'payment_terms' => 'Net 45'])->assertOk();
        $history = $this->getJson("/api/sales-information/{$si['id']}")->json('data.history');
        $this->assertSame(['UPDATED', 'CREATED'], array_column($history, 'action'));
        $this->assertSame(['4800', '4500'], $history[0]['changes']['price']);
        $this->assertEquals(5000, $this->getJson("/api/sales-quotations/{$q['id']}")->json('data.lines.0.price')); // the quotation keeps its own price
    }

    public function test_an_accepted_quotation_becomes_sales_information_history_for_the_customer(): void
    {
        [$id, $at] = $this->approvedQuotation(['terms_conditions' => 'Harga franco Cilegon']);
        $this->assertSame(0, DB::table('sales_informations')->count()); // the customer has not accepted it yet
        $this->postJson("{$at}/respond", ['response' => 'ACCEPTED', 'name' => 'Ibu Sinta'])->assertOk()->assertJsonPath('data.accepted', true);
        $rows = collect($this->getJson("/api/sales-information?customer_id={$this->customer->id}")->assertOk()->json('data'))->sortBy('id')->values();
        $this->assertCount(3, $rows); // the two items and the text line
        $pen = $rows->firstWhere('item_id', $this->pen->id);
        $this->assertEquals([5000, 10, 10, 'PCS', $id], [$pen['price'], $pen['qty'], $pen['discount_pct'], $pen['unit'], $pen['sales_quotation_id']]);
        $this->assertStringContainsString('PEN.001', $pen['title']);
        $this->assertStringContainsString('Harga franco Cilegon', $pen['content']);
        $this->assertNotNull($pen['sales_quotation_label']);
        $this->assertSame(3, DB::table('sales_information_events')->where('action', 'FROM_SQ')->count());
        // the next quotation for this customer shows it as a reference
        $next = $this->postJson('/api/sales-quotations', $this->payload())->json('data');
        $this->assertContains($pen['id'], array_column($next['references'], 'id'));
    }

    public function test_an_alias_name_given_on_a_line_is_kept_in_the_items_master(): void
    {
        $lines = [['item_id' => $this->pen->id, 'alias' => 'pena  biru', 'qty' => 1, 'price' => 1], ['item_id' => $this->book->id, 'alias' => 'buku', 'qty' => 1, 'price' => 1]];
        $q = $this->postJson('/api/sales-quotations', $this->payload(['lines' => $lines]))->assertCreated()->json('data');
        // the master's own name is not an alias; the other is kept once, as a Sales name of that item
        $this->assertSame([[$this->pen->id, 'SALES', 'pena biru', $q['number']]], DB::table('item_aliases')->get(['item_id', 'kind', 'alias_description', 'source'])
            ->map(fn ($a) => [(int) $a->item_id, $a->kind, $a->alias_description, $a->source])->all());
        $this->putJson("/api/sales-quotations/{$q['id']}", $this->payload(['lines' => $lines]))->assertOk();
        $this->assertSame(1, DB::table('item_aliases')->count());
        // found by it next time
        $this->getJson('/api/items/lookup?search=pena+biru')->assertOk()->assertJsonPath('data.0.id', $this->pen->id);
        // the name of another item is refused
        $this->postJson('/api/sales-quotations', $this->payload(['lines' => [['item_id' => $this->book->id, 'alias' => 'Pena Biru', 'qty' => 1, 'price' => 1]]]))
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.alias');
        // the same on a Sales Order
        $this->postJson('/api/sales-orders', ['customer_id' => $this->customer->id, 'order_date' => now()->toDateString(), 'delivery_method' => 'PICKUP', 'ppn_rate' => 0,
            'lines' => [['item_id' => $this->book->id, 'alias' => 'buku tulis tebal', 'qty' => 1]]])->assertCreated();
        $this->assertTrue(DB::table('item_aliases')->where('item_id', $this->book->id)->where('alias_description', 'buku tulis tebal')->exists());
    }

    /** a server that sends emails (kept in memory) */
    private function mailServer(): ArrayTransport
    {
        config(['mail.mailers.test' => ['transport' => 'array'], 'mail.default' => 'test', 'stockwise.share_url' => 'https://stockwise.example.com']);

        return app('mailer')->getSymfonyTransport();
    }

    public function test_an_approved_quotation_is_emailed_to_the_customer_by_itself(): void
    {
        $mails = $this->mailServer();
        $lines = array_map(fn ($i) => ['item_id' => Item::factory()->create(['code' => "JSA.N{$i}", 'description' => "Jasa nomor {$i}", 'unit_id' => null, 'product_kind' => 'JASA', 'is_active' => true])->id,
            'qty' => 1, 'unit' => 'LOT', 'price' => 1000], range(1, 60));
        [$id, $at] = $this->approvedQuotation(['customer_email' => 'beli@pelanggan.co.id', 'customer_whatsapp' => '0812-3456-7890', 'lines' => $lines]);

        $this->assertCount(1, $mails->messages());
        $mail = $mails->messages()[0]->getOriginalMessage();
        $this->assertSame('beli@pelanggan.co.id', $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString('terlampir (PDF)', $mail->getTextBody());
        $this->assertStringNotContainsString('/quotation/', $mail->getTextBody()); // no customer link
        $this->assertNull(SalesQuotation::find($id)->link_token);
        $pdf = $mail->getAttachments()[0]->getBody();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('Jasa nomor 60', $pdf);
        $this->assertStringContainsString('/Count 2', $pdf); // 60 lines do not fit on one page
        $d = $this->getJson($at)->assertOk()->json('data');
        $this->assertSame('EMAIL_SENT', $d['sending']['email']['status']);
        $this->assertNull($d['sending']['email_blocked']);

        // WhatsApp: opened by Sales with the message ready
        $url = $this->postJson("{$at}/send", ['channel' => 'whatsapp', 'to' => '0812-3456-7890'])->assertOk()->assertJsonPath('data.sending.whatsapp.status', 'WHATSAPP_OPENED')->json('whatsapp_url');
        $this->assertStringStartsWith('https://wa.me/6281234567890?text=', $url);
        $this->assertStringNotContainsString('quotation%2F', $url);
        // again, to a corrected address: it is remembered for this customer's next quotation
        $this->postJson("{$at}/send", ['channel' => 'email', 'to' => 'bukan-email'])->assertStatus(422);
        $this->postJson("{$at}/send", ['channel' => 'email', 'to' => 'baru@pelanggan.co.id'])->assertOk()->assertJsonPath('data.customer_email', 'baru@pelanggan.co.id');
        $this->assertCount(2, $mails->messages());
        $this->getJson("/api/sales-quotations/form-options?customer_id={$this->customer->id}")->assertJsonPath('data.send_to.email', 'baru@pelanggan.co.id');
        $this->actingAsRole('admin_gudang');
        $this->postJson("{$at}/send", ['channel' => 'email', 'to' => 'a@b.co'])->assertForbidden();
    }

    public function test_the_approval_stands_when_the_email_cannot_leave(): void
    {
        // no email account: nothing is sent, and the page says why
        [, $at] = $this->approvedQuotation(['customer_email' => 'beli@pelanggan.co.id']);
        $this->assertNull($this->getJson($at)->json('data.sending.email'));
        $this->assertNotNull($this->getJson($at)->json('data.sending.email_blocked'));
        $this->postJson("{$at}/send", ['channel' => 'email', 'to' => 'beli@pelanggan.co.id'])->assertStatus(422);

        // the mail server does not answer
        config(['stockwise.share_url' => 'https://stockwise.example.com', 'mail.default' => 'down', 'mail.mailers.down' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
        [, $at] = $this->approvedQuotation(['customer_email' => 'beli@pelanggan.co.id']);
        $this->getJson($at)->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.sending.email.status', 'EMAIL_FAILED');

        // a draft is never sent
        $draft = $this->postJson('/api/sales-quotations', $this->payload(['customer_email' => 'beli@pelanggan.co.id']))->assertCreated()->json('data.id');
        $this->postJson("/api/sales-quotations/{$draft}/send", ['channel' => 'whatsapp', 'to' => '081234567890'])->assertStatus(422);
        $this->postJson('/api/sales-quotations', $this->payload(['customer_email' => 'salah']))->assertStatus(422);
    }
}
