<?php

namespace Tests\Feature\Accounting;

use App\Models\AccAccount;
use App\Models\AccJournal;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemCost;
use App\Models\Npbg;
use App\Models\Ri;
use App\Models\Site;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\Accounting;
use App\Services\Accounting\StockJournal;
use App\Services\Inventory\StockLedgerService;
use App\Support\Accounting\DefaultChart;
use App\Support\SchemaCache;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Accounting step 1: opening values, moving average, the journals of stock movements, general journals, reports. */
class AccountingTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private Warehouse $a;

    private Warehouse $b;

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        SchemaCache::forget();
        Accounting::forget();
        StockJournal::forget();
        DefaultChart::install();
        $this->artisan('stockwise:seed-uom');
        $site = Site::factory()->create();
        $this->a = Warehouse::factory()->create(['site_id' => $site->id, 'code' => 'GA', 'name' => 'GA']);
        $this->b = Warehouse::factory()->create(['site_id' => $site->id, 'code' => 'GB', 'name' => 'GB']);
        foreach (['keuangan' => 'keuangan', 'gudang' => 'admin_gudang', 'direktur' => 'direktur'] as $k => $role) {
            $this->u[$k] = User::factory()->create(['is_active' => true]);
            $this->u[$k]->roles()->attach($this->role($role));
        }
    }

    protected function tearDown(): void
    {
        Accounting::forget();
        StockJournal::forget();
        parent::tearDown();
    }

    private function item(string $code, ?int $category = null): Item
    {
        return Item::factory()->create(['code' => $code, 'description' => "BARANG {$code}", 'is_active' => true, 'manage_sn' => false,
            'unit_id' => Unit::firstWhere('code', 'PCS')->id, 'category_id' => $category]);
    }

    private function ledger(): StockLedgerService
    {
        return app(StockLedgerService::class);
    }

    private function acc(string $code): int
    {
        return (int) AccAccount::where('code', $code)->value('id');
    }

    private function ri(Item $item, float $qty, float $price, string $source = 'PO'): Ri
    {
        return Ri::create(['no_ri' => 'RI/T/'.uniqid(), 'sumber' => $source, 'kode_barang' => $item->code, 'deskripsi_barang' => $item->description,
            'kuantitas' => $qty, 'satuan' => 'PCS', 'harga_satuan' => $price, 'tgl_ri' => now()->toDateString(), 'stock_qty' => $qty]);
    }

    private function npbg(Item $item, string $tipe): Npbg
    {
        return Npbg::create(['no_npbg' => 'DO/T/'.uniqid(), 'tgl_npbg' => now()->toDateString(), 'tipe_npbg' => $tipe, 'divisi' => 'WORKSHOP',
            'kode_barang' => $item->code, 'deskripsi_barang' => $item->description, 'kuantitas' => 1, 'satuan' => 'PCS']);
    }

    /** @return array<string, array{0: float, 1: float}> account code => [debit, credit] of a journal */
    private function lines(AccJournal $j): array
    {
        return $j->lines()->with('account')->get()->mapWithKeys(fn ($l) => [$l->account->code => [(float) $l->debit, (float) $l->credit]])->all();
    }

    private function startValuation(array $body = []): void
    {
        Sanctum::actingAs($this->u['keuangan']);
        $this->postJson('/api/accounting/valuation/start', $body + ['date' => now()->toDateString()])->assertOk();
        Accounting::forget();
    }

    public function test_nothing_is_valued_before_the_valuation_starts(): void
    {
        $item = $this->item('A1');
        $m = $this->ledger()->record(['type' => 'RECEIVING', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 5, 'reference' => $this->ri($item, 5, 1000)]);

        $this->assertNull(DB::table('stock_movements')->where('id', $m->id)->value('value'));
        $this->assertSame(0, AccJournal::count());
        $this->assertSame(0, ItemCost::count());
    }

    public function test_opening_values_from_the_last_po_price_and_the_journal(): void
    {
        $item = $this->item('A1');
        $none = $this->item('A2');
        $this->ledger()->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 10]);
        $this->ledger()->record(['type' => 'STOCK_IN', 'item_id' => $none->id, 'warehouse_id' => $this->a->id, 'qty' => 4]);
        $po = DB::table('purchase_orders')->insertGetId(['number' => 'PO/T/1', 'date' => now()->toDateString(), 'status' => 'APPROVED', 'subtotal' => 0, 'tax' => 0, 'total' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_order_items')->insert(['purchase_order_id' => $po, 'item_id' => $item->id, 'description_raw' => 'A1', 'qty' => 1, 'unit_price' => 2500, 'line_total' => 2500,
            'unit_id' => $item->unit_id, 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs($this->u['keuangan']);
        $preview = $this->getJson('/api/accounting/valuation/preview')->assertOk()->json('data');
        $this->assertSame(2, $preview['items']);
        $this->assertEquals(25000, $preview['total']);

        $this->startValuation(['overrides' => [$none->id => 100]]);

        $this->assertEqualsWithDelta(2500, ItemCost::find($item->id)->avg_cost, 0.001);
        $this->assertSame('MANUAL', ItemCost::find($none->id)->opening_source);
        $opening = AccJournal::where('source', 'OPENING')->sole();
        $this->assertSame(['1310' => [25400.0, 0.0], '3190' => [0.0, 25400.0]], $this->lines($opening));
        // started once
        $this->postJson('/api/accounting/valuation/start', ['date' => now()->toDateString()])->assertStatus(422);
    }

    public function test_moving_average_and_the_journal_of_each_movement(): void
    {
        $item = $this->item('B1');
        $this->ledger()->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 10]);
        $this->startValuation(['overrides' => [$item->id => 1000]]);

        // 10 in at 1.600 from a PO receipt: (10 000 + 16 000) / 20 = 1 300
        $this->ledger()->record(['type' => 'RECEIVING', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 10, 'reference' => $this->ri($item, 10, 1600), 'note' => 'RI test']);
        $this->assertEqualsWithDelta(1300, ItemCost::find($item->id)->avg_cost, 0.001);
        $this->assertSame(['1310' => [16000.0, 0.0], '2120' => [0.0, 16000.0]], $this->lines(AccJournal::where('source', 'STOCK')->latest('id')->first()));

        // handed over for own use: usage expense at the average
        $this->ledger()->record(['type' => 'STOCK_OUT', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 2, 'reference' => $this->npbg($item, 'Non Penjualan')]);
        $use = AccJournal::latest('id')->first();
        $this->assertSame(['6110' => [2600.0, 0.0], '1310' => [0.0, 2600.0]], $this->lines($use));
        $this->assertSame('WORKSHOP', $use->lines()->first()->dimension);

        // a sale: cost of sales
        $this->ledger()->record(['type' => 'STOCK_OUT', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 1, 'reference' => $this->npbg($item, 'Penjualan')]);
        $this->assertSame(['5110' => [1300.0, 0.0], '1310' => [0.0, 1300.0]], $this->lines(AccJournal::latest('id')->first()));

        // a transfer between warehouses: valued on the movement, no journal, the average stays
        $n = AccJournal::count();
        $this->ledger()->record(['type' => 'TRANSFER_OUT', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 3]);
        $this->ledger()->record(['type' => 'TRANSFER_IN', 'item_id' => $item->id, 'warehouse_id' => $this->b->id, 'qty' => 3]);
        $this->assertSame($n, AccJournal::count());
        $this->assertEqualsWithDelta(17, ItemCost::find($item->id)->qty, 0.001);

        // a count lower than the books (GA holds 14, counted 12): inventory loss
        $this->ledger()->record(['type' => 'STOCK_ADJUSTMENT', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'absolute' => 12]);
        $this->assertSame(['6910' => [2600.0, 0.0], '1310' => [0.0, 2600.0]], $this->lines(AccJournal::latest('id')->first()));

        // the last units take what is left, so the value never keeps a rounding remainder
        $this->ledger()->record(['type' => 'STOCK_OUT', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 12]);
        $this->ledger()->record(['type' => 'STOCK_OUT', 'item_id' => $item->id, 'warehouse_id' => $this->b->id, 'qty' => 3]);
        $cost = ItemCost::find($item->id);
        $this->assertEqualsWithDelta(0, $cost->qty, 0.001);
        $this->assertEqualsWithDelta(0, $cost->value, 0.001);

        // the inventory account equals the value of the stock, and the books balance
        $tb = collect($this->getJson('/api/accounting/trial-balance?from=2000-01-01')->assertOk()->json('data.rows'))->keyBy('code');
        $this->assertEqualsWithDelta(0, $tb['1310']['closing'], 0.001);
        $this->assertEqualsWithDelta($this->getJson('/api/accounting/trial-balance?from=2000-01-01')->json('data.debit'), $this->getJson('/api/accounting/trial-balance?from=2000-01-01')->json('data.credit'), 0.001);
    }

    public function test_the_category_decides_the_inventory_and_expense_accounts(): void
    {
        $parent = Category::create(['name' => 'SPAREPART', 'level' => 1, 'path' => 'SPAREPART', 'is_active' => true]);
        $child = Category::create(['name' => 'FILTER', 'parent_id' => $parent->id, 'level' => 2, 'path' => 'SPAREPART/FILTER', 'is_active' => true]);
        $item = $this->item('C1', $child->id);
        $this->ledger()->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 2]);

        Sanctum::actingAs($this->u['keuangan']);
        $this->putJson('/api/accounting/settings', ['categories' => [['category_id' => $parent->id, 'expense_account_id' => $this->acc('6120')]]])->assertOk();
        $this->startValuation(['overrides' => [$item->id => 500]]);

        $this->ledger()->record(['type' => 'STOCK_OUT', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 1, 'reference' => $this->npbg($item, 'Non Penjualan')]);
        $this->assertSame(['6120' => [500.0, 0.0], '1310' => [0.0, 500.0]], $this->lines(AccJournal::latest('id')->first()));
        // a header account cannot be chosen
        $this->putJson('/api/accounting/settings', ['roles' => ['inventory' => $this->acc('1300')]])->assertStatus(422);
    }

    public function test_opening_cost_from_the_archive_of_the_old_data(): void
    {
        if (! SchemaCache::hasColumn('accurate_itemhist', 'COSTAVR')) {
            $this->markTestSkipped('no archive table here');
        }
        $item = $this->item('E1');
        $this->ledger()->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 2]);
        foreach ([[1, '2025-01-01', 900], [2, '2025-06-01', 1100]] as [$id, $date, $avg]) {
            DB::table('accurate_itemhist')->insert(['ITEMHISTID' => $id, 'ITEMNO' => 'e1', 'TXDATE' => $date, 'COSTAVR' => $avg]);
        }

        Sanctum::actingAs($this->u['keuangan']);
        $rows = collect($this->getJson('/api/accounting/valuation/preview?sources[]=PO&sources[]=ARSIP')->assertOk()->json('data.rows'));
        $this->assertSame(['ARSIP', 1100], [$rows->firstWhere('code', 'E1')['source'], $rows->firstWhere('code', 'E1')['cost']]);
        // not asked: not read
        $rows = collect($this->getJson('/api/accounting/valuation/preview?sources[]=PO')->json('data.rows'));
        $this->assertSame('NONE', $rows->firstWhere('code', 'E1')['source']);
    }

    public function test_prices_pasted_after_the_start_make_one_revaluation_journal(): void
    {
        $x = $this->item('F1');
        $y = $this->item('F2');
        $this->ledger()->record(['type' => 'STOCK_IN', 'item_id' => $x->id, 'warehouse_id' => $this->a->id, 'qty' => 10]);
        $this->ledger()->record(['type' => 'STOCK_IN', 'item_id' => $y->id, 'warehouse_id' => $this->a->id, 'qty' => 5]);
        $this->startValuation(['sources' => [], 'overrides' => [$y->id => 1000]]);

        $r = $this->postJson('/api/accounting/inventory/revalue-bulk', ['reason' => 'daftar harga 2026', 'rows' => [
            ['code' => 'f1', 'cost' => 300], ['code' => 'F2', 'cost' => 800], ['code' => 'NOPE', 'cost' => 5],
        ]])->assertOk()->json('data');
        $this->assertSame(2, $r['changed']);
        $this->assertSame(['NOPE'], $r['unknown']);

        $j = AccJournal::where('source', 'REVALUE')->sole();
        // F1 +3 000, F2 −1 000: net +2 000 to the revaluation account
        $this->assertEqualsWithDelta(3000, $j->lines()->where('item_id', $x->id)->value('debit'), 0.001);
        $this->assertEqualsWithDelta(1000, $j->lines()->where('item_id', $y->id)->value('credit'), 0.001);
        $this->assertEqualsWithDelta(2000, $j->lines()->where('account_id', $this->acc('3190'))->value('credit'), 0.001);
        $this->assertEqualsWithDelta(800, ItemCost::find($y->id)->avg_cost, 0.001);

        Sanctum::actingAs($this->u['direktur']);
        $this->postJson('/api/accounting/inventory/revalue-bulk', ['reason' => 'x', 'rows' => [['code' => 'F1', 'cost' => 1]]])->assertForbidden();
    }

    public function test_revalue_an_item_without_an_opening_cost(): void
    {
        $item = $this->item('D1');
        $this->ledger()->record(['type' => 'STOCK_IN', 'item_id' => $item->id, 'warehouse_id' => $this->a->id, 'qty' => 4]);
        $this->startValuation(['sources' => []]);
        $this->assertSame(1, $this->getJson('/api/accounting/inventory?without_cost=1')->json('meta.total'));

        $this->postJson("/api/accounting/inventory/{$item->id}/revalue", ['cost' => 750, 'reason' => 'harga beli terakhir'])->assertOk();
        $this->assertEqualsWithDelta(3000, ItemCost::find($item->id)->value, 0.001);
        $this->assertSame(['1310' => [3000.0, 0.0], '3190' => [0.0, 3000.0]], $this->lines(AccJournal::where('source', 'REVALUE')->sole()));
    }

    public function test_general_journal_balances_and_is_reversed(): void
    {
        Sanctum::actingAs($this->u['keuangan']);
        $lines = [['account_id' => $this->acc('1120'), 'debit' => 1000000], ['account_id' => $this->acc('3110'), 'credit' => 900000]];
        $this->postJson('/api/accounting/journals', ['date' => now()->toDateString(), 'description' => 'Setoran modal', 'lines' => $lines])->assertStatus(422);

        $lines[1]['credit'] = 1000000;
        $id = $this->postJson('/api/accounting/journals', ['date' => now()->toDateString(), 'description' => 'Setoran modal', 'lines' => $lines])->assertCreated()->json('data.id');
        $this->assertStringStartsWith('JU/', AccJournal::find($id)->number);

        $back = $this->postJson("/api/accounting/journals/{$id}/reverse", ['reason' => 'salah akun'])->assertOk()->json('data');
        $this->assertSame('REVERSAL', $back['source']);
        $this->assertSame(['1120' => [0.0, 1000000.0], '3110' => [1000000.0, 0.0]], $this->lines(AccJournal::find($back['id'])));
        $this->postJson("/api/accounting/journals/{$id}/reverse", ['reason' => 'lagi'])->assertStatus(422);

        // a header account takes no line
        $this->postJson('/api/accounting/journals', ['date' => now()->toDateString(), 'description' => 'x', 'lines' => [
            ['account_id' => $this->acc('1100'), 'debit' => 5], ['account_id' => $this->acc('3110'), 'credit' => 5]]])->assertStatus(422);
    }

    public function test_who_may_see_accounting(): void
    {
        Sanctum::actingAs($this->u['gudang']);
        $this->getJson('/api/accounting/status')->assertForbidden();
        $this->getJson('/api/accounting/inventory')->assertForbidden();

        Sanctum::actingAs($this->u['direktur']);
        $this->getJson('/api/accounting/status')->assertOk()->assertJsonPath('data.ready', true);
        $this->postJson('/api/accounting/journals', [])->assertForbidden();
        $this->postJson('/api/accounting/valuation/start', [])->assertForbidden();
    }
}
