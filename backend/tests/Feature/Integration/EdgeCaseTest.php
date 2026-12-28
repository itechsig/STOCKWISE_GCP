<?php

namespace Tests\Feature\Integration;

use App\Models\Customer;
use App\Models\Integration\ApiLog;
use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationSync;
use App\Models\Integration\IntegrationSyncError;
use App\Models\Integration\IntegrationSyncRun;
use App\Services\Integration\IntegrationEvents;
use App\Support\SchemaCache;
use Illuminate\Support\Facades\Http;

/** Cases found while hunting for bugs (2026-12-23). */
class EdgeCaseTest extends IntegrationTestCase
{
    private function customers(Integration $i, string $rule = 'EXTERNAL_WINS', array $options = []): IntegrationSync
    {
        $e = $this->postJson("/api/integrations/{$i->id}/endpoints", ['name' => 'e'.uniqid(), 'method' => 'GET', 'path' => '/rows', 'options' => $options])->assertCreated()->json('data.id');
        $fields = array_map(fn ($f) => ['source_path' => $f, 'target_field' => $f, 'data_type' => 'string'], ['code', 'name', 'address']);
        $m = $this->postJson("/api/integrations/{$i->id}/mappings", ['name' => 'm', 'direction' => 'IN', 'entity' => 'customers', 'fields' => $fields])->assertOk()->json('data.id');

        return IntegrationSync::findOrFail($this->postJson('/api/integrations/syncs', ['integration_id' => $i->id, 'name' => 's', 'endpoint_id' => $e, 'mapping_id' => $m, 'mode' => 'FULL', 'batch_size' => 1,
            'retry_minutes' => 5, 'conflict_rule' => $rule, 'is_active' => true])->assertCreated()->json('data.id'));
    }

    public function test_an_address_from_outside_does_not_leave_the_old_columns_behind(): void
    {
        $id = $this->postJson('/api/customers', ['name' => 'PT A', 'code' => 'A', 'country' => 'Indonesia', 'province' => 'Jawa Timur', 'city' => 'Sidoarjo', 'street' => 'Jl. Lama 1', 'postal_code' => '61219'])->assertCreated()->json('data.id');
        $sync = $this->customers($this->integration());
        Http::fake(['*' => Http::response([['code' => 'A', 'name' => 'PT A', 'address' => 'Jl. Baru 9, Gresik']])]);
        $this->postJson("/api/integrations/syncs/{$sync->id}/run")->assertOk()->assertJsonPath('data.updated', 1);
        $c = Customer::find($id);
        $this->assertSame('Jl. Baru 9, Gresik', $c->address);
        $this->assertNull($c->street, 'the form would write the old street back');
        $this->assertNull($c->city);
    }

    public function test_a_conflict_keeps_the_record_as_it_came(): void
    {
        Customer::create(['name' => 'LAMA', 'code' => 'B', 'is_active' => true]);
        $sync = $this->customers($this->integration(), 'MANUAL');
        Http::fake(['*' => Http::response([['code' => 'B', 'name' => 'PT BASIC CHEMICAL', 'address' => 'Jl. 1']])]);
        $this->postJson("/api/integrations/syncs/{$sync->id}/run")->assertOk()->assertJsonPath('data.conflicts', 1);
        $this->postJson('/api/integrations/sync-errors/'.IntegrationSyncError::firstOrFail()->id.'/resolve', ['keep' => 'EXTERNAL'])->assertNoContent();
        $this->assertSame('PT BASIC CHEMICAL', Customer::where('code', 'B')->value('name'));
    }

    public function test_a_stopped_run_stays_stopped(): void
    {
        $sync = $this->customers($this->integration(), 'EXTERNAL_WINS', ['pagination' => ['type' => 'PAGE', 'param' => 'page', 'size_param' => 'size']]);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            if ($calls === 1) { // the administrator presses Stop while the worker waits for the first page
                $this->postJson('/api/integrations/runs/'.IntegrationSyncRun::firstOrFail()->id.'/stop')->assertOk();
            }

            return Http::response($calls < 4 ? [['code' => "C{$calls}", 'name' => "PT C{$calls}", 'address' => null]] : []);
        });
        $this->postJson("/api/integrations/syncs/{$sync->id}/run")->assertOk();
        $this->assertSame('FAILED', IntegrationSyncRun::firstOrFail()->status);
        $this->assertSame(1, $calls, 'no further page after the stop');
    }

    public function test_an_echoed_basic_login_is_masked(): void
    {
        $i = $this->integration();
        $this->putJson("/api/integrations/{$i->id}/credentials", ['auth_type' => 'BASIC', 'secret' => ['username' => 'erp', 'password' => 'very-secret-pw']])->assertOk();
        $code = base64_encode('erp:very-secret-pw');
        Http::fake(['*' => Http::response(['seen' => $code])]);
        $this->assertStringNotContainsString($code, $this->postJson("/api/integrations/{$i->id}/try", ['method' => 'GET', 'path' => '/me'])->assertOk()->getContent());
        $this->assertStringNotContainsString($code, json_encode(ApiLog::all()));
    }

    public function test_the_log_search_does_not_mind_capitals(): void
    {
        $this->call_('GET', '/ping', 'nonsense');
        $this->getJson('/api/integrations/logs?search=api%20key')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_the_longest_and_the_oddest_input_never_ends_in_a_server_error(): void
    {
        $key = $this->key($i = $this->integration(['items.read', 'requests.create', 'purchase_requests.create']));
        $this->item('X-1');
        $x = fn (int $n) => str_repeat('x', $n);
        $line = ['description' => $x(400), 'qty' => 999999999, 'unit' => $x(20), 'note' => $x(255)];
        $all = ['requester_name' => $x(120), 'needed_date' => now()->addDay()->toDateString(), 'note' => $x(1500), 'items' => [$line, ['item_code' => 'X-1', 'qty' => 0.001]]];
        $r = $this->call_('POST', '/requests', $key, $all + ['division' => $x(100), 'contact' => $x(50)], ['Idempotency-Key' => 'a']);
        $this->assertContains($r->status(), [201, 422], $r->getContent());
        $r = $this->call_('POST', '/purchase-requests', $key, $all + ['division' => $x(30)], ['Idempotency-Key' => 'b']);
        $this->assertContains($r->status(), [201, 422], $r->getContent());
        $r = $this->call_('POST', '/requests', $key, ['note' => "a\0b"] + $all, ['Idempotency-Key' => 'c']);
        $this->assertContains($r->status(), [201, 422], $r->getContent());
        foreach (['/items?search=%00', '/items?search=%FF', '/items/%00', '/items?updated_since=now', '/items?page=1000000&per_page=100'] as $path) {
            $this->assertLessThan(500, $this->call_('GET', $path, $key)->status(), $path);
        }
    }

    public function test_an_odd_webhook_body_is_answered(): void
    {
        $i = $this->integration();
        $w = $this->postJson('/api/integrations/webhooks', ['integration_id' => $i->id, 'direction' => 'IN', 'name' => 'in', 'secret' => 'a-fixed-secret-123', 'options' => ['scheme' => 'TOKEN', 'signature_header' => 'X-Token']])->assertCreated()->json('data.url');
        $r = $this->call('POST', parse_url($w, PHP_URL_PATH), [], [], [], ['HTTP_X_TOKEN' => 'a-fixed-secret-123', 'CONTENT_TYPE' => 'application/json'], '{"id":"1","note":"a\u0000b"}');
        $this->assertLessThan(500, $r->status(), $r->getContent());
    }

    /** The office server runs this code before the three migrations: everything of before must go on. */
    public function test_without_the_migrations_the_rest_works_as_before(): void
    {
        foreach (['2026_12_28_100000_create_payment_terms', '2026_12_26_100000_create_sales_order_delivery_updates', '2026_12_23_120000_api_integration_management', '2026_12_23_100000_sales_order_billing_and_pic', '2026_12_22_110000_customer_address_columns'] as $m) {
            (require database_path("migrations/{$m}.php"))->down();
        }
        SchemaCache::forget();
        IntegrationEvents::forget();
        $c = $this->postJson('/api/customers', ['name' => 'PT LIVE', 'address' => 'Jl. 1', 'email' => 'a@b.test', 'locations' => [['name' => 'G', 'address' => 'Jl. 2']]])->assertCreated()->json('data.id');
        $this->putJson("/api/customers/{$c}", ['phone' => '031'])->assertOk()->assertJsonPath('data.address', 'Jl. 1');
        $this->getJson('/api/customers')->assertOk()->assertJsonPath('address_ready', false);
        $item = $this->item('L-1');
        $line = ['item_id' => $item->id, 'description' => 'BOLT', 'qty' => '1.25', 'unit' => 'PCS', 'price' => '1000', 'discount_pct' => '0'];
        $q = $this->postJson('/api/sales-quotations', ['customer_id' => $c, 'quotation_date' => now()->toDateString(), 'valid_until' => now()->addDays(14)->toDateString(), 'ppn_rate' => 11, 'contact_person' => 'Budi', 'delivery_address' => 'Jl. 2',
            'lines' => [['line_type' => 'ITEM'] + $line]])->assertSuccessful()->assertJsonPath('data.lines.0.qty', 1.25)->json('data.id');
        $this->getJson("/api/sales-quotations/{$q}")->assertOk();
        $this->getJson("/api/sales-quotations/form-options?customer_id={$c}")->assertOk();
        $o = $this->postJson('/api/sales-orders', ['customer_id' => $c, 'order_date' => now()->toDateString(), 'delivery_address' => 'Jl. 2', 'delivery_method' => 'PICKUP', 'ppn_rate' => 11, 'billing_address' => 'x', 'contact_person' => 'y', 'terms_conditions' => 'z', 'lines' => [$line]])->assertSuccessful()->json('data.id');
        $this->getJson("/api/sales-orders/{$o}")->assertOk()->assertJsonPath('data.billing_ready', false);
        $this->getJson('/api/integrations/status')->assertOk()->assertJsonPath('data.ready', false);
        $this->assertSame(503, $this->getJson('/api/v1/ping')->status());
    }
}
