<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Item;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\SalesOrderService;
use App\Services\SalesQuotationService;
use App\Support\Printing\PrintCatalog;
use App\Support\SalesRows;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Order line actions of SQ and SO: subsections, notes, optional items, hidden prices and composition, duplicated items. */
class SalesLineActionsTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private Item $pen;

    private Item $book;

    private Customer $customer;

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();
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
        $this->sales = $this->actingAsRole('sales', ['name' => 'SARI']);
    }

    private function rows(array $book = []): array
    {
        return [
            ['line_type' => 'GROUP', 'description' => 'Alat tulis', 'hide_prices' => true],
            ['item_id' => $this->pen->id, 'qty' => 10, 'price' => 5000],
            ['line_type' => 'NOTE', 'description' => 'Warna biru'],
            ['line_type' => 'GROUP', 'description' => 'Tambahan'],
            $book + ['item_id' => $this->book->id, 'qty' => 2, 'price' => 20000, 'optional' => true],
            ['item_id' => $this->pen->id, 'qty' => 5, 'price' => 5000, 'hide_composition' => true],
        ];
    }

    private function sq(array $lines, ?int $id = null)
    {
        $data = ['customer_id' => $this->customer->id, 'quotation_date' => now()->toDateString(), 'valid_until' => now()->addDays(14)->toDateString(), 'ppn_rate' => 11, 'lines' => $lines];

        return $id ? $this->putJson("/api/sales-quotations/{$id}", $data) : $this->postJson('/api/sales-quotations', $data);
    }

    private function so(array $lines, ?int $id = null)
    {
        $data = ['customer_id' => $this->customer->id, 'order_date' => now()->toDateString(), 'ppn_rate' => 11, 'delivery_method' => 'PICKUP', 'lines' => $lines];

        return $id ? $this->putJson("/api/sales-orders/{$id}", $data) : $this->postJson('/api/sales-orders', $data);
    }

    private function approve(int $id): void
    {
        $this->postJson("/api/sales-quotations/{$id}/submit")->assertOk();
        $this->actingAsRole('direktur');
        $this->postJson("/api/sales-quotations/{$id}/decide", ['action' => 'APPROVE'])->assertOk();
        Sanctum::actingAs($this->sales);
    }

    public function test_only_items_that_count_are_in_the_total(): void
    {
        $q = $this->sq($this->rows())->assertCreated()->json('data');
        $this->assertSame(['GROUP', 'ITEM', 'NOTE', 'GROUP', 'ITEM', 'ITEM'], array_column($q['lines'], 'line_type'));
        $this->assertEquals([75000, 8250, 83250], [$q['subtotal'], $q['ppn_amount'], $q['total']]);
        $this->assertTrue($q['lines'][0]['hide_prices']);
        $this->assertEquals(5000, $q['lines'][1]['price']); // hidden, not lost
        $this->assertSame([true, false], [$q['lines'][4]['optional'], $q['lines'][4]['selected']]);

        $q = $this->sq($this->rows(['selected' => true]), $q['id'])->assertOk()->json('data');
        $this->assertEquals(115000, $q['subtotal']);
        $note = collect($q['activity'])->firstWhere('action', 'UPDATED')['note'];
        $this->assertStringContainsString('Total Rp 83.250,00 → Rp 127.650,00', $note);
        $this->assertStringContainsString('Opsional dipilih: BUK.001', $note);
    }

    public function test_what_is_refused(): void
    {
        $this->sq([['line_type' => 'GROUP', 'description' => 'Kosong']])->assertStatus(422)->assertJsonValidationErrors('lines');
        $this->sq([['line_type' => 'GROUP', 'description' => ' '], ...$this->rows()])->assertStatus(422);
        $this->sq([['item_id' => $this->pen->id, 'qty' => 1]])->assertStatus(422); // an item still needs its price
        // one price per item: Sales Orders take it from Sales Information
        $this->sq([['item_id' => $this->pen->id, 'qty' => 1, 'price' => 1], ['item_id' => $this->pen->id, 'qty' => 1, 'price' => 2]])->assertStatus(422)->assertJsonValidationErrors('lines.1.price');
        // nothing but options: nothing to approve
        $q = $this->sq([['item_id' => $this->pen->id, 'qty' => 1, 'price' => 1, 'optional' => true]])->assertCreated()->json('data');
        $this->postJson("/api/sales-quotations/{$q['id']}/submit")->assertStatus(422);
    }

    public function test_a_locked_quotation_only_takes_the_options_the_customer_chose(): void
    {
        $q = $this->sq($this->rows())->json('data');
        $this->approve($q['id']);
        $this->sq($this->rows(['selected' => true]), $q['id'])->assertStatus(422); // locked as before

        $at = "/api/sales-quotations/{$q['id']}/respond";
        $this->postJson($at, ['response' => 'ACCEPTED', 'name' => 'Sinta', 'options' => [$q['lines'][1]['id']]])->assertStatus(422); // not an option
        $d = $this->postJson($at, ['response' => 'ACCEPTED', 'name' => 'Sinta', 'options' => [$q['lines'][4]['id']]])->assertOk()->json('data');
        $this->assertEquals(115000, $d['subtotal']);
        $this->assertContains('OPTIONS_CHOSEN', array_column($d['activity'], 'action'));
        // the approval still holds, and Sales Information has one price per item
        $model = SalesQuotation::find($q['id']);
        $this->assertSame($model->approved_hash, app(SalesQuotationService::class)->hash($model));
        $this->assertEquals([[$this->pen->id, 15], [$this->book->id, 2]], DB::table('sales_informations')->where('sales_quotation_id', $q['id'])->orderBy('id')->get()->map(fn ($s) => [$s->item_id, (float) $s->qty])->all());
    }

    public function test_an_option_not_taken_gives_no_price_and_a_changed_row_breaks_the_approval(): void
    {
        $q = $this->sq($this->rows())->json('data');
        $this->approve($q['id']);
        $this->postJson("/api/sales-quotations/{$q['id']}/respond", ['response' => 'ACCEPTED', 'name' => 'Sinta', 'options' => []])->assertOk()->assertJsonPath('data.subtotal', 75000);
        $this->assertSame([$this->pen->id], DB::table('sales_informations')->where('sales_quotation_id', $q['id'])->pluck('item_id')->all());

        DB::table('sales_quotation_lines')->where('id', $q['lines'][2]['id'])->update(['description' => 'Warna merah']);
        $model = SalesQuotation::find($q['id']);
        $this->assertNotSame($model->approved_hash, app(SalesQuotationService::class)->hash($model));
    }

    public function test_a_revision_keeps_the_rows_and_says_what_changed(): void
    {
        $q = $this->sq($this->rows())->json('data');
        $this->approve($q['id']);
        // an approved one is locked for the user since 2026-12-31; revisions from before still work
        $this->postJson("/api/sales-quotations/{$q['id']}/revise", ['reason' => 'nego'])->assertStatus(422);
        $new = app(SalesQuotationService::class)->revise(SalesQuotation::findOrFail($q['id']), $this->sales, 'nego');
        $r = $this->getJson("/api/sales-quotations/{$new->id}")->assertOk()->json('data');
        $this->assertSame(array_column($q['lines'], 'line_type'), array_column($r['lines'], 'line_type'));
        $this->assertSame([], $r['changes']);
        $lines = $this->rows();
        $lines[2]['description'] = 'Warna hitam';
        $lines[5]['hide_composition'] = false;
        $changes = $this->sq($lines, $r['id'])->assertOk()->json('data.changes');
        $this->assertEqualsCanonicalizing(['PEN.001 PULPEN', 'Note baru', 'Note dihapus'], array_column($changes, 'field'));
    }

    public function test_the_customers_document_leaves_out_what_is_hidden(): void
    {
        $id = $this->sq($this->rows())->json('data.id');
        $doc = PrintCatalog::load('SQ', $id);
        $this->assertSame([null, 1, null, null, 2, 3], array_column($doc['lines'], 'no'));
        $this->assertEquals([50000, 25000], [$doc['lines'][0]['group_amount'], $doc['lines'][3]['group_amount']]);
        $this->assertSame(['price', 'discount', 'amount'], $doc['lines'][1]['_hide']);
        $this->assertStringContainsString('Opsional', $doc['lines'][4]['description']);
        $this->assertNull($doc['lines'][4]['amount']);

        Sanctum::actingAs($this->sales);
        $column = fn (string $f) => ['field' => $f, 'header' => $f, 'w' => 30, 'align' => 'left'];
        $layout = ['page' => ['size' => 'A4', 'orientation' => 'portrait', 'width' => 210, 'height' => 297], 'elements' => [['type' => 'table', 'x' => 10, 'y' => 10, 'w' => 190, 'h' => 200, 'rowHeight' => 7, 'headerHeight' => 7,
            'columns' => [$column('no'), $column('description'), $column('qty'), $column('price'), $column('amount'), ['field' => 'price', 'expr' => 'F{{price * 3}}', 'header' => 'x', 'w' => 10, 'align' => 'left']]]]];
        $html = \App\Support\Printing\TemplateRenderer::html($layout, \App\Http\Controllers\Api\PrintTemplateController::scope($this->sales, 'SQ', $doc), PrintCatalog::typesOf('SQ'), 'SQ');
        foreach (['Alat tulis', 'Warna biru', 'Tambahan', '50.000,00', '25.000,00'] as $seen) {
            $this->assertStringContainsString($seen, $html);
        }
        $this->assertStringNotContainsString('>5.000,00<', $html);
        $this->assertStringNotContainsString('15.000,00', $html); // not through a formula either
        $this->assertStringStartsWith('%PDF', app(\App\Services\Export\SalesQuotationPdf::class)->render(SalesQuotation::find($id)));

        // a subsection that hides its composition prints as one line
        $lines = $this->rows();
        $lines[0] = ['line_type' => 'GROUP', 'description' => 'Paket', 'hide_composition' => true];
        $doc = PrintCatalog::load('SQ', $this->sq($lines, $id)->json('data.id'));
        $this->assertSame([false, true, true, false, false, false], array_column($doc['lines'], '_skip'));
    }

    public function test_a_section_holds_its_subsections(): void
    {
        $lines = fn (array $section = [], array $group = []) => [
            ['item_id' => $this->pen->id, 'qty' => 1, 'price' => 5000],
            $section + ['line_type' => 'SECT', 'description' => 'Kantor'],
            ['item_id' => $this->pen->id, 'qty' => 2, 'price' => 5000],
            $group + ['line_type' => 'GROUP', 'description' => 'Buku'],
            ['item_id' => $this->book->id, 'qty' => 1, 'price' => 20000],
            ['line_type' => 'SECT', 'description' => 'Gudang'],
            ['item_id' => $this->book->id, 'qty' => 2, 'price' => 20000],
        ];
        $q = $this->sq($lines())->assertCreated()->json('data');
        $this->assertSame(['ITEM', 'SECT', 'ITEM', 'GROUP', 'ITEM', 'SECT', 'ITEM'], array_column($q['lines'], 'line_type'));
        $this->assertEquals(75000, $q['subtotal']);
        $doc = fn (array $l) => PrintCatalog::load('SQ', $this->sq($l, $q['id'])->assertOk()->json('data.id'))['lines'];
        $amounts = fn (array $d) => [$d[1]['group_amount'], $d[3]['group_amount'], $d[5]['group_amount']];

        $d = $doc($lines());
        $this->assertEquals([30000, 20000, 40000], $amounts($d));
        $this->assertSame([null, 'Kantor', 'Kantor', 'Gudang'], [$d[0]['section'], $d[2]['section'], $d[4]['section'], $d[6]['section']]);
        $d = $doc($lines(['hide_prices' => true]));
        $this->assertEquals([30000, null, 40000], $amounts($d));
        $this->assertSame([[], ['price', 'discount', 'amount'], ['price', 'discount', 'amount'], []], [$d[0]['_hide'], $d[2]['_hide'], $d[4]['_hide'], $d[6]['_hide']]);
        $d = $doc($lines(['hide_composition' => true]));
        $this->assertSame([false, false, true, true, true, false, false], array_column($d, '_skip'));
        $d = $doc($lines([], ['hide_composition' => true])); // ends with its section
        $this->assertSame([false, false, false, false, true, false, false], array_column($d, '_skip'));
        $this->assertStringStartsWith('%PDF', app(\App\Services\Export\SalesQuotationPdf::class)->render(SalesQuotation::find($q['id'])));

        $this->sq([['line_type' => 'SECT', 'description' => ' '], ...$lines()], $q['id'])->assertStatus(422)->assertJsonValidationErrors(['lines.0.description' => 'Isi judul section.']);
        $o = $this->so($lines())->assertCreated()->json('data');
        $this->assertSame(array_column($q['lines'], 'line_type'), array_column($o['lines'], 'line_type'));
    }

    public function test_a_sales_order_ships_what_counts_once_per_item(): void
    {
        $this->actingAsRole('super_admin');
        $o = $this->so($this->rows())->assertCreated()->json('data');
        $this->assertSame(['GROUP', 'ITEM', 'NOTE', 'GROUP', 'ITEM', 'ITEM'], array_column($o['lines'], 'line_type'));
        $this->assertEquals(0, $o['total']); // no price in Sales Information yet
        $this->assertSame([false, true, false, false, true, true], array_column($o['lines'], 'price_missing'));
        $this->postJson("/api/sales-orders/{$o['id']}/submit")->assertStatus(422);

        DB::table('sales_informations')->insert(['kind' => 'PRICE', 'customer_id' => $this->customer->id, 'item_id' => $this->pen->id, 'title' => 'Pulpen', 'price' => 5000, 'unit' => 'PCS', 'discount_pct' => 0, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        // the book has no price: it is an option not taken, so it stops nothing
        $this->postJson("/api/sales-orders/{$o['id']}/submit")->assertOk()->assertJsonPath('data.subtotal', 75000);
        $this->so($this->rows(), $o['id'])->assertStatus(422); // locked as before
        SalesOrder::whereKey($o['id'])->update(['status' => 'CONFIRMED']);
        $made = app(SalesOrderService::class)->requestGoods(SalesOrder::find($o['id']), $this->sales);
        $this->assertEquals([15], $made->lines()->pluck('qty')->map(fn ($v) => (float) $v)->all());

        $d = $this->getJson("/api/sales-orders/{$o['id']}")->assertOk()->json('data');
        $this->assertEquals([0, 10, 0, 0, 0, 5], array_column($d['lines'], 'requested'));
        $this->assertSame('NONE', $d['delivery']);
    }

    public function test_the_next_number_is_shown_and_only_taken_when_saving(): void
    {
        $next = fn (string $doc) => $this->getJson("/api/{$doc}/next-number")->assertOk()->json('data.number');
        $sq = $next('sales-quotations');
        $this->assertSame($sq, $next('sales-quotations')); // looking takes nothing
        $this->assertSame($sq, $this->sq($this->rows())->assertCreated()->json('data.number'));
        $this->assertNotSame($sq, $next('sales-quotations'));
        $so = $next('sales-orders');
        $this->assertStringStartsWith('SO/', $so);
        $this->assertSame($so, $this->so($this->rows())->assertCreated()->json('data.number'));
        $this->actingAsRole('admin_gudang');
        $this->getJson('/api/sales-quotations/next-number')->assertForbidden();
    }

    public function test_old_documents_read_as_before(): void
    {
        $q = $this->sq([['item_id' => $this->pen->id, 'qty' => 1, 'price' => 100]])->json('data');
        $this->assertSame([], SalesRows::fingerprint(SalesQuotation::find($q['id'])->rows));
        $this->assertSame([], array_filter(SalesRows::forDocument(SalesQuotation::find($q['id'])->rows)[0]['_hide']));
    }

    public function test_roles_without_the_permission_cannot_change_the_rows(): void
    {
        $id = $this->sq($this->rows())->json('data.id');
        $this->actingAsRole('admin_gudang');
        $this->sq($this->rows(), $id)->assertForbidden();
        $this->so($this->rows())->assertForbidden();
    }
}
