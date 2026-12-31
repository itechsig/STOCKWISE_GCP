<?php

namespace Tests\Feature\Inventory;

use App\Models\Inventory;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentDoc;
use App\Models\StockAdjustmentEvent;
use App\Models\StockAdjustmentLine;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\AccurateDerivedAnalysis;
use App\Services\Inventory\StockLedgerService;
use App\Services\Inventory\StockwiseNet;
use App\Services\StockAdjustmentService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

/**
 * Stock Adjustment: approval is a rule. Nothing changes the stock but the approval by somebody else than its creator,
 * which posts it at once: once, all of it or none of it.
 */
class StockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private Warehouse $wh;

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->wh = Warehouse::factory()->create();
        Unit::factory()->create(['code' => 'PCS']);
        foreach (['creator' => 'admin_gudang', 'poster' => 'admin_gudang', 'manager' => 'manager', 'direktur' => 'direktur', 'super' => 'super_admin', 'buyer' => 'purchasing', 'staff' => 'karyawan'] as $k => $role) {
            $this->u[$k] = User::factory()->create(['name' => ucfirst($k), 'is_active' => true]);
            $this->u[$k]->roles()->attach($this->role($role));
        }
    }

    private function as(string $who): self
    {
        Sanctum::actingAs($this->u[$who]);

        return $this;
    }

    private function stocked(string $code, float $qty): Item
    {
        $item = Item::factory()->create(['code' => $code, 'is_active' => true]);
        if ($qty > 0) {
            app(StockLedgerService::class)->openingBalance($item->id, $this->wh->id, $qty);
        }

        return $item;
    }

    private function stockOf(Item $item): float
    {
        return (float) Inventory::where(['item_id' => $item->id, 'warehouse_id' => $this->wh->id])->value('actual_qty');
    }

    /** @param  array<int, float>  $actual  item id => found */
    private function body(array $actual, array $x = []): array
    {
        return $x + ['adjustment_date' => now()->toDateString(), 'warehouse_id' => $this->wh->id, 'reason' => 'DAMAGED', 'notes' => 'cek rak A',
            'lines' => collect($actual)->map(fn ($q, $id) => ['item_id' => $id, 'actual_qty' => $q])->values()->all()];
    }

    /** @param  array<int, float>  $actual */
    private function draft(array $actual, array $x = []): int
    {
        return $this->as('creator')->postJson('/api/stock-adjustments', $this->body($actual, $x))->assertCreated()->json('data.id');
    }

    private function act(int $id, string $action, array $data = []): TestResponse
    {
        return $this->postJson("/api/stock-adjustments/{$id}/{$action}", $data);
    }

    /** @param  array<int, float>  $actual */
    private function submitted(array $actual): int
    {
        $id = $this->draft($actual);
        $this->act($id, 'submit')->assertOk();

        return $id;
    }

    /**
     * One approved when approving did not post it yet (before 2026-12-31).
     *
     * @param  array<int, float>  $actual
     */
    private function approved(array $actual): int
    {
        $id = $this->submitted($actual);
        DB::table('stock_adjustment_docs')->where('id', $id)->update(['status' => 'APPROVED', 'approved_by' => $this->u['manager']->id, 'approved_at' => now()]);

        return $id;
    }

    private function adjustments(): int
    {
        return StockMovement::where('movement_type', 'STOCK_ADJUSTMENT')->count();
    }

    public function test_nothing_changes_the_stock_until_it_is_approved_and_then_at_once(): void
    {
        [$a, $b, $c] = [$this->stocked('A', 100), $this->stocked('B', 100), $this->stocked('C', 7)];
        $id = $this->draft([$a->id => 90, $b->id => 105, $c->id => 7]); // minus, plus and no difference in one document
        $d = $this->getJson("/api/stock-adjustments/{$id}")->assertOk()->json('data');
        $this->assertMatchesRegularExpression('#^ADJ/[IVX]+/\d{2}/001$#', $d['number']);
        $this->assertEquals([[100, 90, -10], [100, 105, 5], [7, 7, 0]], array_map(fn ($l) => [$l['system_qty'], $l['actual_qty'], $l['difference']], $d['items']));
        $this->assertEquals([3, 2, 5, -10, -5], [$d['lines'], $d['differ'], $d['plus_qty'], $d['minus_qty'], $d['net_qty']]);
        $unchanged = fn (string $when) => $this->assertSame([100.0, 100.0, 7.0, 0], [$this->stockOf($a), $this->stockOf($b), $this->stockOf($c), $this->adjustments()], $when);
        $unchanged('draft');

        // only an approved one is posted
        $this->as('poster')->act($id, 'post')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->as('creator')->act($id, 'submit')->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $unchanged('submitted');
        $this->putJson("/api/stock-adjustments/{$id}", $this->body([$a->id => 1]))->assertUnprocessable(); // locked while it waits
        $this->as('poster')->act($id, 'post')->assertUnprocessable();

        // it waits in the Approval module of the approver, not of its creator
        $this->as('manager')->getJson('/api/approvals/purchasing')->assertOk()->assertJsonPath('data.adj.0.id', $id)->assertJsonPath('data.adj.0.differ', 2);
        $this->getJson('/api/approvals/count')->assertJsonPath('data.total', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->u['manager']->id]);

        // approved: the stock changes, once
        $done = $this->act($id, 'approve', ['note' => 'sesuai foto'])->assertOk()->assertJsonPath('data.status', 'POSTED')->assertJsonPath('data.approved_by', 'Manager')
            ->assertJsonPath('data.posted_by', 'Manager')->assertJsonPath('data.approval_note', 'sesuai foto')->assertJsonPath('data.can.post', false)->json('data');
        $this->getJson('/api/approvals/count')->assertJsonPath('data.total', 0);
        $this->assertSame([90.0, 105.0, 7.0, 2], [$this->stockOf($a), $this->stockOf($b), $this->stockOf($c), $this->adjustments()]);
        $this->assertEquals([[100, 90], [100, 105], [null, null]], array_map(fn ($l) => [$l['stock_before'], $l['stock_after']], $done['items']));
        // the ledger, the balance and the snapshot agree; one stock_adjustments row per changed line
        $m = StockMovement::where('item_id', $a->id)->where('movement_type', 'STOCK_ADJUSTMENT')->sole();
        $this->assertEquals([-1, 10, 100, 90, $this->u['manager']->id], [$m->direction, $m->qty, $m->actual_before, $m->actual_after, $m->created_by]);
        $this->assertSame(90.0, (float) DB::table('inventory_snapshots')->where('item_id', $a->id)->whereNull('warehouse_id')->value('actual'));
        $this->assertEquals([[-10.0, $this->u['manager']->id], [5.0, $this->u['manager']->id]], StockAdjustment::orderBy('id')->get()->map(fn ($x) => [$x->difference, $x->approved_by])->all());

        // not twice
        $this->act($id, 'approve')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->as('poster')->act($id, 'post')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame([90.0, 2], [$this->stockOf($a), $this->adjustments()]);

        // every step is in the audit trail: who, from → to
        $events = StockAdjustmentEvent::where('stock_adjustment_doc_id', $id)->orderBy('id')->get()->map(fn ($e) => [$e->event, $e->from_status, $e->to_status, $e->user_name])->all();
        $this->assertSame([['CREATED', null, 'DRAFT', 'Creator'], ['POST_REFUSED', 'DRAFT', null, 'Poster'], ['SUBMITTED', 'DRAFT', 'SUBMITTED', 'Creator'], ['POST_REFUSED', 'SUBMITTED', null, 'Poster'],
            ['APPROVED', 'SUBMITTED', 'APPROVED', 'Manager'], ['POSTED', 'APPROVED', 'POSTED', 'Manager'], ['POST_REFUSED', 'POSTED', null, 'Manager'], ['POST_REFUSED', 'POSTED', null, 'Poster']], $events);
    }

    public function test_nobody_approves_or_posts_their_own_super_admin_included(): void
    {
        $a = $this->stocked('A', 10);
        // a Super Admin has every permission, but not the right to approve or post their own
        $id = $this->as('super')->postJson('/api/stock-adjustments', $this->body([$a->id => 8]))->assertCreated()->json('data.id');
        $this->act($id, 'submit')->assertOk()->assertJsonPath('data.can.decide', false);
        $this->getJson('/api/approvals/purchasing')->assertJsonPath('data.adj', []);
        $this->act($id, 'approve')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->act($id, 'reject', ['reason' => 'x'])->assertUnprocessable();
        $this->assertSame(10.0, $this->stockOf($a));
        $this->as('direktur')->act($id, 'approve')->assertOk();
        $this->assertSame(8.0, $this->stockOf($a));

        // approved before approving posted it: its approver may post it, its creator may not
        $old = $this->approved([$a->id => 9]);
        $this->as('creator')->getJson("/api/stock-adjustments/{$old}")->assertJsonPath('data.can.post', false);
        $this->act($old, 'post')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(8.0, $this->stockOf($a));
        $this->as('manager')->getJson("/api/stock-adjustments/{$old}")->assertJsonPath('data.can.post', true);
        $this->act($old, 'post')->assertOk()->assertJsonPath('data.status', 'POSTED');
        $this->assertSame(9.0, $this->stockOf($a));
    }

    public function test_permissions_per_role(): void
    {
        $a = $this->stocked('A', 10);
        $id = $this->draft([$a->id => 9]);
        $this->act($id, 'submit')->assertOk();
        // Gudang makes, but does not approve
        $this->as('poster')->act($id, 'approve')->assertForbidden();
        $this->act($id, 'reject', ['reason' => 'x'])->assertForbidden();
        // Purchasing and staff have nothing here
        foreach (['buyer', 'staff'] as $who) {
            $this->as($who)->getJson('/api/stock-adjustments')->assertForbidden();
            $this->getJson("/api/stock-adjustments/{$id}")->assertForbidden();
            $this->postJson('/api/stock-adjustments', $this->body([$a->id => 9]))->assertForbidden();
            foreach (['submit', 'approve', 'reject', 'post', 'cancel', 'reopen', 'reverse', 'accurate-recorded'] as $action) {
                $this->act($id, $action, ['reason' => 'x'])->assertForbidden();
            }
        }
        // the Manager / Direktur approve, but do not make one
        foreach (['manager', 'direktur'] as $who) {
            $this->as($who)->getJson('/api/stock-adjustments')->assertOk();
            $this->postJson('/api/stock-adjustments', $this->body([$a->id => 9]))->assertForbidden();
        }
        $this->as('manager')->act($id, 'approve')->assertOk();
        // only its creator edits or submits a draft
        $other = $this->draft([$a->id => 8]);
        $this->as('poster')->putJson("/api/stock-adjustments/{$other}", $this->body([$a->id => 7]))->assertUnprocessable();
        $this->act($other, 'submit')->assertUnprocessable();
        $this->act($other, 'cancel', ['reason' => 'x'])->assertUnprocessable();
        // no endpoint deletes one
        $this->as('super')->deleteJson("/api/stock-adjustments/{$other}")->assertStatus(405);
    }

    public function test_a_rejection_needs_a_reason_keeps_the_stock_and_can_be_fixed_and_sent_again(): void
    {
        $a = $this->stocked('A', 10);
        $id = $this->draft([$a->id => 4]);
        $this->act($id, 'submit')->assertOk();
        $this->as('direktur')->act($id, 'reject')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->act($id, 'reject', ['reason' => 'hitung ulang'])->assertOk()->assertJsonPath('data.status', 'REJECTED')->assertJsonPath('data.reject_reason', 'hitung ulang');
        $this->assertSame(10.0, $this->stockOf($a));
        $this->as('poster')->act($id, 'post')->assertUnprocessable();
        $this->as('direktur')->act($id, 'approve')->assertUnprocessable();
        $this->as('creator')->act($id, 'submit')->assertUnprocessable(); // fixed first
        $this->putJson("/api/stock-adjustments/{$id}", $this->body([$a->id => 9]))->assertOk()->assertJsonPath('data.status', 'DRAFT');
        $changes = StockAdjustmentEvent::where(['stock_adjustment_doc_id' => $id, 'event' => 'UPDATED'])->sole()->meta['changes'];
        $this->assertSame(['A' => ['10 → 4', '10 → 9']], $changes);
        $this->act($id, 'submit')->assertOk();
        $this->as('direktur')->act($id, 'approve')->assertOk();
        $this->assertSame(9.0, $this->stockOf($a));
    }

    public function test_the_stock_is_checked_again_at_the_posting_and_all_lines_post_or_none(): void
    {
        [$a, $b] = [$this->stocked('A', 100), $this->stocked('B', 50)];
        $id = $this->approved([$a->id => 90, $b->id => 60]);
        // goods of B left meanwhile: the approved figures are no longer true
        app(StockLedgerService::class)->record(['type' => 'STOCK_OUT', 'item_id' => $b->id, 'warehouse_id' => $this->wh->id, 'qty' => 5]);
        $r = $this->as('poster')->act($id, 'post')->assertUnprocessable()->assertJsonValidationErrors('posting');
        $this->assertStringContainsString('Stok B berubah dari 50 menjadi 45', $r->json('errors.posting.0'));
        $this->assertSame([100.0, 45.0, 0, 0], [$this->stockOf($a), $this->stockOf($b), $this->adjustments(), StockAdjustment::count()]);
        $this->getJson("/api/stock-adjustments/{$id}")->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.items.1.current_qty', 45);

        // back to a draft: new figures, a new approval
        $this->act($id, 'reopen', ['reason' => 'stok bergerak'])->assertOk()->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.approved_by', null);
        $this->as('creator')->act($id, 'submit')->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->putJson("/api/stock-adjustments/{$id}", $this->body([$a->id => 90, $b->id => 60]))->assertOk()->assertJsonPath('data.items.1.system_qty', 45)->assertJsonPath('data.items.1.difference', 15);
        $this->act($id, 'submit')->assertOk();
        $this->as('poster')->act($id, 'post')->assertUnprocessable();
        $this->as('manager')->act($id, 'approve')->assertOk();
        $this->assertSame([90.0, 60.0], [$this->stockOf($a), $this->stockOf($b)]);
    }

    public function test_when_the_stock_moved_it_is_not_approved_either_and_can_be_rejected_and_fixed(): void
    {
        [$a, $b] = [$this->stocked('A', 100), $this->stocked('B', 50)];
        $id = $this->submitted([$a->id => 90, $b->id => 60]);
        app(StockLedgerService::class)->record(['type' => 'STOCK_OUT', 'item_id' => $b->id, 'warehouse_id' => $this->wh->id, 'qty' => 5]);
        $r = $this->as('manager')->act($id, 'approve')->assertUnprocessable()->assertJsonValidationErrors('posting');
        $this->assertStringContainsString('Belum disetujui', $r->json('errors.posting.0'));
        $this->getJson("/api/stock-adjustments/{$id}")->assertJsonPath('data.status', 'SUBMITTED')->assertJsonPath('data.approved_by', null);
        $this->assertSame([100.0, 45.0, 0], [$this->stockOf($a), $this->stockOf($b), $this->adjustments()]);
        $this->act($id, 'reject', ['reason' => 'stok bergerak'])->assertOk();
        $this->as('creator')->putJson("/api/stock-adjustments/{$id}", $this->body([$a->id => 90, $b->id => 60]))->assertOk();
        $this->act($id, 'submit')->assertOk();
        $this->as('manager')->act($id, 'approve')->assertOk();
        $this->assertSame([90.0, 60.0], [$this->stockOf($a), $this->stockOf($b)]);
    }

    public function test_a_failure_in_the_middle_of_the_posting_rolls_everything_back(): void
    {
        [$a, $b] = [$this->stocked('A', 100), $this->stocked('B', 50)];
        $id = $this->approved([$a->id => 90, $b->id => 60]);
        // the second line fails inside the ledger
        $real = app(StockLedgerService::class);
        $this->app->instance(StockLedgerService::class, new class($real, $b->id) extends StockLedgerService
        {
            public function __construct(private StockLedgerService $real, private int $fails) {}

            public function record(array $data): StockMovement
            {
                throw_if($data['item_id'] === $this->fails, new \RuntimeException('ledger down'));

                return $this->real->record($data);
            }
        });
        $this->as('poster')->act($id, 'post')->assertUnprocessable()->assertJsonValidationErrors('posting');
        $this->assertSame([100.0, 50.0, 0, 0, 'APPROVED'], [$this->stockOf($a), $this->stockOf($b), $this->adjustments(), StockAdjustment::count(), StockAdjustmentDoc::find($id)->status]);
        $this->assertNull(StockAdjustmentLine::where('stock_adjustment_doc_id', $id)->whereNotNull('stock_after')->first());
    }

    public function test_never_negative_nor_below_what_is_reserved(): void
    {
        $a = $this->stocked('A', 10);
        $this->as('creator')->postJson('/api/stock-adjustments', $this->body([$a->id => -1]))->assertUnprocessable()->assertJsonValidationErrors('lines.0.actual_qty');
        app(StockLedgerService::class)->record(['type' => 'RESERVATION', 'item_id' => $a->id, 'warehouse_id' => $this->wh->id, 'qty' => 6, 'reserve_delta' => 6]);
        $id = $this->draft([$a->id => 4]);
        $this->assertStringContainsString('sedang dipesan', $this->act($id, 'submit')->assertUnprocessable()->json('errors.lines.0'));
        $this->putJson("/api/stock-adjustments/{$id}", $this->body([$a->id => 6]))->assertOk();
        $this->act($id, 'submit')->assertOk();
        // reserved between the sending and the approval
        app(StockLedgerService::class)->record(['type' => 'RESERVATION', 'item_id' => $a->id, 'warehouse_id' => $this->wh->id, 'qty' => 2, 'reserve_delta' => 2]);
        $this->as('manager')->act($id, 'approve')->assertUnprocessable();
        $this->assertSame(10.0, $this->stockOf($a));
    }

    public function test_an_item_in_another_pending_adjustment_or_a_running_opname_waits(): void
    {
        $a = $this->stocked('A', 10);
        $first = $this->draft([$a->id => 9]);
        $second = $this->draft([$a->id => 8]);
        $this->act($first, 'submit')->assertOk();
        $this->assertStringContainsString('belum diposting', $this->act($second, 'submit')->assertUnprocessable()->json('errors.lines.0'));
        $this->act($first, 'cancel', ['reason' => 'salah'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->act($second, 'submit')->assertOk();

        // an opname starts counting the item before it is approved
        $so = DB::table('stock_opnames')->insertGetId(['number' => 'SO/QC/1', 'warehouse_id' => $this->wh->id, 'site_id' => $this->wh->site_id, 'scheduled_date' => now()->toDateString(), 'status' => 'COUNTING', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('stock_opname_items')->insert(['stock_opname_id' => $so, 'item_id' => $a->id, 'warehouse_id' => $this->wh->id, 'system_qty' => 10, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('Stock Opname SO/QC/1', $this->as('manager')->act($second, 'approve')->assertUnprocessable()->json('errors.posting.0'));
        DB::table('stock_opnames')->where('id', $so)->update(['status' => 'CANCELLED']);
        $this->act($second, 'approve')->assertOk();
        $this->assertSame(8.0, $this->stockOf($a));
    }

    public function test_no_difference_at_all_is_not_submitted(): void
    {
        $a = $this->stocked('A', 10);
        $id = $this->draft([$a->id => 10]);
        $this->act($id, 'submit')->assertUnprocessable()->assertJsonValidationErrors('lines');
    }

    public function test_validation_of_the_form(): void
    {
        $a = $this->stocked('A', 10);
        $jasa = Item::factory()->create(['code' => 'JS', 'is_active' => true, 'product_kind' => 'JASA']);
        $this->as('creator');
        $try = fn (array $x, string $field) => $this->postJson('/api/stock-adjustments', array_replace($this->body([$a->id => 1]), $x))->assertUnprocessable()->assertJsonValidationErrors($field);
        $try(['reason' => 'HABIS'], 'reason');
        $try(['reason' => 'OTHER', 'notes' => ' '], 'notes');
        $try(['adjustment_date' => now()->addDay()->toDateString()], 'adjustment_date');
        $try(['lines' => []], 'lines');
        $try(['lines' => [['item_id' => $a->id, 'actual_qty' => 1], ['item_id' => $a->id, 'actual_qty' => 2]]], 'lines.0.item_id');
        $try(['lines' => [['item_id' => $jasa->id, 'actual_qty' => 1]]], 'lines.0.item_id');
        // the system quantity is the server's own, whatever the browser sends
        $id = $this->postJson('/api/stock-adjustments', array_replace($this->body([$a->id => 4]), ['lines' => [['item_id' => $a->id, 'actual_qty' => 4, 'system_qty' => 999, 'difference' => 1]]]))->assertCreated()->json('data.id');
        $this->assertEquals([10, -6], [StockAdjustmentLine::where('stock_adjustment_doc_id', $id)->value('system_qty'), StockAdjustmentLine::where('stock_adjustment_doc_id', $id)->value('difference')]);
        // an item the warehouse never had starts from 0
        $new = Item::factory()->create(['code' => 'NEW', 'is_active' => true]);
        $this->getJson("/api/stock-adjustments/items?warehouse_id={$this->wh->id}&search=NEW")->assertOk()->assertJsonPath('data.0.system_qty', 0);
        $id = $this->submitted([$new->id => 3]);
        $this->as('manager')->act($id, 'approve')->assertOk();
        $this->assertSame(3.0, $this->stockOf($new));
    }

    public function test_a_posted_one_is_final_and_corrected_by_a_reversal_through_the_same_approval(): void
    {
        $a = $this->stocked('A', 100);
        $id = $this->approved([$a->id => 90]);
        $this->as('poster')->act($id, 'post')->assertOk();
        $this->as('creator')->putJson("/api/stock-adjustments/{$id}", $this->body([$a->id => 1]))->assertUnprocessable();
        foreach ([['submit', 'creator'], ['cancel', 'creator'], ['reopen', 'poster'], ['approve', 'manager'], ['reject', 'manager']] as [$action, $who]) {
            $this->as($who)->act($id, $action, ['reason' => 'x'])->assertUnprocessable();
        }
        // not in code either
        $doc = StockAdjustmentDoc::find($id);
        foreach ([fn () => $doc->update(['notes' => 'x']), fn () => $doc->fresh()->delete(), fn () => $doc->lines()->first()->update(['actual_qty' => 1]), fn () => $doc->lines()->first()->delete(),
            fn () => $doc->events()->first()->update(['note' => 'x']), fn () => $doc->events()->first()->delete()] as $try) {
            try {
                $try();
                $this->fail('a posted document was changed');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        // goods moved since: the reversal takes its difference back off the stock of today
        app(StockLedgerService::class)->record(['type' => 'STOCK_OUT', 'item_id' => $a->id, 'warehouse_id' => $this->wh->id, 'qty' => 20]);
        $this->as('creator');
        $rev = $this->act($id, 'reverse', ['reason' => 'salah hitung'])->assertCreated()->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.reversal_of.id', $id)->json('data');
        $this->assertEquals([70, 80, 10], [$rev['items'][0]['system_qty'], $rev['items'][0]['actual_qty'], $rev['items'][0]['difference']]);
        $this->act($id, 'reverse', ['reason' => 'lagi'])->assertUnprocessable(); // one live reversal
        $this->assertSame(70.0, $this->stockOf($a));
        $this->act($rev['id'], 'submit')->assertOk();
        $this->as('manager')->act($rev['id'], 'approve')->assertOk();
        $this->assertSame(80.0, $this->stockOf($a));
        $this->getJson("/api/stock-adjustments/{$id}")->assertJsonPath('data.reversals.0.status', 'POSTED');
    }

    public function test_a_posted_adjustment_outlives_the_accurate_sync_until_it_is_entered_in_accurate(): void
    {
        $a = $this->stocked('A', 50);
        DB::table('items')->where('id', $a->id)->update(['accurate_qty_onhand' => 50]);
        $id = $this->approved([$a->id => 47]);
        app(AccurateDerivedAnalysis::class)->run();
        $this->assertSame(50.0, $this->stockOf($a));
        $this->as('poster')->act($id, 'post')->assertOk();
        app(AccurateDerivedAnalysis::class)->run();
        $this->assertSame([47.0, -3.0], [$this->stockOf($a), StockwiseNet::adjustments()[$a->id]]);
        // entered in Accurate: its own quantity carries it
        DB::table('items')->where('id', $a->id)->update(['accurate_qty_onhand' => 47]);
        $this->as('creator')->act($id, 'accurate-recorded')->assertOk()->assertJsonPath('data.accurate_recorded', true);
        $this->act($id, 'accurate-recorded')->assertUnprocessable();
        app(AccurateDerivedAnalysis::class)->run();
        $this->assertSame([47.0, []], [$this->stockOf($a), StockwiseNet::adjustments()]);
    }

    public function test_the_list_searches_filters_and_pages(): void
    {
        [$a, $b] = [$this->stocked('BEARING-01', 100), $this->stocked('B', 50)];
        $other = Warehouse::factory()->create();
        $one = $this->draft([$a->id => 90, $b->id => 55]);
        $two = $this->draft([$b->id => 49], ['reason' => 'LOST', 'adjustment_date' => now()->subDays(10)->toDateString()]);
        $this->act($two, 'submit')->assertOk();
        $ids = fn (string $q) => array_column($this->getJson("/api/stock-adjustments?{$q}")->assertOk()->json('data'), 'id');
        $this->assertSame([$two, $one], $ids(''));
        $this->assertSame([$one], $ids('search=bearing'));
        $this->assertSame([$two], $ids('status=SUBMITTED'));
        $this->assertSame([$two], $ids('reason=LOST'));
        $this->assertSame([$one], $ids('date_from='.now()->subDay()->toDateString()));
        $this->assertSame([$two], $ids('date_to='.now()->subDays(5)->toDateString()));
        $this->assertSame([], $ids("warehouse_id={$other->id}"));
        $row = collect($this->getJson('/api/stock-adjustments')->json('data'))->firstWhere('id', $one);
        $this->assertEquals([2, -5, 5, -10, 'Creator', 'DAMAGED'], [$row['lines_count'], $row['net_qty'], $row['plus_qty'], $row['minus_qty'], $row['created_by'], $row['reason']]);
    }

    public function test_it_can_be_discussed_in_important_request(): void
    {
        $a = $this->stocked('A', 10);
        $id = $this->draft([$a->id => 9]);
        $made = $this->postJson('/api/important-requests', ['title' => 'Bahas selisih', 'description' => 'x', 'ref_type' => 'stock_adjustment', 'ref_id' => $id])->assertCreated()->json('data');
        $this->assertSame('Stock Adjustment', $made['ref']['label']);
        $this->getJson("/api/important-requests/by-document?type=stock_adjustment&id={$id}")->assertOk()->assertJsonPath('data.0.id', $made['id']);
        $this->getJson("/api/documents/stock_adjustment/{$id}/feed")->assertOk();
    }

    public function test_the_service_alone_keeps_the_rules(): void
    {
        $a = $this->stocked('A', 10);
        $id = $this->draft([$a->id => 9]);
        $service = app(StockAdjustmentService::class);
        foreach ([fn () => $service->post(StockAdjustmentDoc::find($id), $this->u['super']), fn () => $service->approve(StockAdjustmentDoc::find($id), $this->u['super'], null)] as $try) {
            try {
                $try();
                $this->fail('a draft was posted / approved');
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertSame(10.0, $this->stockOf($a));
            }
        }
    }
}
