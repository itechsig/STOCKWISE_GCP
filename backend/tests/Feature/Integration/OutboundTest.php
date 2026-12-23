<?php

namespace Tests\Feature\Integration;

use App\Models\Integration\ApiLog;
use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationSync;
use App\Models\Integration\IntegrationSyncError;
use App\Models\Integration\WebhookDelivery;
use App\Models\Customer;
use App\Models\Item;
use App\Services\Integration\UrlGuard;
use App\Services\Integration\Webhooks;
use App\Services\Integration\Worker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class OutboundTest extends IntegrationTestCase
{
    private function fields(array $map): array
    {
        return array_map(fn ($t, $s) => ['target_field' => $t, 'data_type' => 'string'] + (is_array($s) ? $s : ['source_path' => $s]), array_keys($map), $map);
    }

    private function sync(Integration $i, array $endpoint, array $mapping, array $sync = []): IntegrationSync
    {
        $e = $this->postJson("/api/integrations/{$i->id}/endpoints", $endpoint + ['name' => 'e'.uniqid(), 'method' => 'GET', 'path' => '/rows'])->assertCreated()->json('data.id');
        $m = $this->postJson("/api/integrations/{$i->id}/mappings", $mapping + ['name' => 'm', 'direction' => 'IN', 'entity' => 'customers'])->assertOk()->json('data.id');
        $id = $this->postJson('/api/integrations/syncs', $sync + ['integration_id' => $i->id, 'name' => 's', 'endpoint_id' => $e, 'mapping_id' => $m, 'mode' => 'FULL', 'batch_size' => 2, 'retry_minutes' => 5, 'conflict_rule' => 'EXTERNAL_WINS', 'is_active' => true])->assertCreated()->json('data.id');

        return IntegrationSync::findOrFail($id);
    }

    public function test_addresses_inside_the_network_are_refused(): void
    {
        foreach (['http://localhost/x', 'http://127.0.0.1', 'http://[::1]/', 'http://169.254.169.254/latest', 'https://10.0.0.5', 'https://erp.internal', 'file:///etc/passwd', 'http://2130706433/', 'https://user:pw@example.com', 'http://0.0.0.0'] as $url) {
            $this->assertSame(422, $this->postJson('/api/integrations', ['name' => 'X'.uniqid(), 'base_url' => $url])->status(), $url);
        }
        config(['integration.internal_networks' => ['10.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16']]);
        $this->postJson('/api/integrations', ['name' => 'office', 'base_url' => 'https://erp.internal'])->assertCreated();
        $this->postJson('/api/integrations', ['name' => 'self', 'base_url' => 'http://127.0.0.1'])->assertUnprocessable();
        $this->postJson('/api/integrations', ['name' => 'meta', 'base_url' => 'http://169.254.169.254'])->assertUnprocessable();
        $i = Integration::where('name', 'office')->firstOrFail();
        // the name points elsewhere later on: refused when sending too
        UrlGuard::$resolver = fn () => ['127.0.0.1'];
        Http::fake();
        $this->postJson("/api/integrations/{$i->id}/test")->assertOk()->assertJsonPath('data.ok', false);
        Http::assertNothingSent();
        $this->postJson("/api/integrations/{$i->id}/endpoints", ['name' => 'x', 'method' => 'GET', 'path' => 'https://evil.example.com'])->assertUnprocessable();
    }

    public function test_credentials_are_encrypted_sent_and_never_shown(): void
    {
        $i = $this->integration();
        $this->putJson("/api/integrations/{$i->id}/credentials", ['auth_type' => 'BEARER', 'secret' => ['token' => 'top-secret-token-1234']])->assertOk()->assertJsonPath('data.credential.hint.token', '••••1234');
        $this->assertStringNotContainsString('top-secret', json_encode(DB::table('integration_credentials')->get()));
        $this->assertStringNotContainsString('top-secret', $this->getJson("/api/integrations/{$i->id}")->getContent());
        $this->assertStringNotContainsString('top-secret', $this->getJson("/api/integrations/{$i->id}/export")->assertOk()->getContent());
        Http::fake(['*' => Http::response(['ok' => true, 'password' => 'hidden-value'])]);
        $this->postJson("/api/integrations/{$i->id}/try", ['method' => 'GET', 'path' => '/me'])->assertOk()->assertJsonPath('data.ok', true);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer top-secret-token-1234'));
        $log = json_encode(DB::table('api_logs')->get());
        $this->assertStringNotContainsString('top-secret', $log);
        $this->assertStringNotContainsString('hidden-value', $log);
        $this->postJson("/api/integrations/{$i->id}/try", ['method' => 'POST', 'path' => '/me'])->assertUnprocessable();
        $this->postJson("/api/integrations/{$i->id}/endpoints", ['name' => 'x', 'method' => 'GET', 'path' => '/x', 'headers' => ['X-Api-Key' => 'abc']])->assertUnprocessable();
    }

    public function test_failures_and_timeouts_are_logged_and_diagnosed(): void
    {
        $i = $this->integration();
        Http::fake(['*/api/slow' => Http::failedConnection('cURL error 28: Operation timed out'), '*/api/down' => Http::response('oops', 503)]);
        $this->postJson("/api/integrations/{$i->id}/try", ['method' => 'GET', 'path' => '/slow'])->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.status', null);
        $this->postJson("/api/integrations/{$i->id}/try", ['method' => 'GET', 'path' => '/down'])->assertOk()->assertJsonPath('data.status', 503);
        $this->getJson('/api/integrations/logs?result=failed')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertNotNull($this->getJson('/api/integrations/logs/'.ApiLog::max('id'))->assertOk()->json('data.diagnosis'));
        $this->assertStringContainsString('/api/down', $this->get('/api/integrations/logs/export')->assertOk()->streamedContent());
        $this->getJson('/api/integrations/dashboard')->assertOk()->assertJsonPath('data.failed', 2)->assertJsonPath('data.integrations.0.health', 'DOWN');
    }

    public function test_pull_pages_make_update_and_skip_without_duplicates(): void
    {
        Customer::create(['name' => 'PT LAMA', 'code' => 'C1']);
        $rows = [['id' => 1, 'kode' => 'C1', 'nama' => 'PT BARU'], ['id' => 2, 'kode' => 'C2', 'nama' => 'pt dua '], ['id' => 3, 'kode' => 'C3', 'nama' => '']];
        Http::fake(fn ($r) => Http::response(['data' => ['items' => array_slice($rows, ((int) $r['page'] - 1) * 2, 2)]]));
        $s = $this->sync($this->integration(), ['options' => ['records_path' => 'data.items', 'pagination' => ['type' => 'PAGE', 'param' => 'page', 'size_param' => 'limit']]],
            ['fields' => $this->fields(['external_id' => 'id', 'code' => 'kode', 'name' => ['source_path' => 'nama', 'is_required' => true, 'transforms' => [['fn' => 'trim'], ['fn' => 'upper']]]])]);
        $this->postJson("/api/integrations/syncs/{$s->id}/run")->assertOk()->assertJsonPath('data.status', 'PARTIAL')->assertJsonPath('data.updated', 1)->assertJsonPath('data.created', 1)->assertJsonPath('data.failed', 1);
        $this->assertSame(['PT BARU', 'PT DUA'], Customer::orderBy('code')->pluck('name')->all());
        $this->postJson("/api/integrations/syncs/{$s->id}/run")->assertOk()->assertJsonPath('data.skipped', 2)->assertJsonPath('data.created', 0);
        $this->assertSame(2, Customer::count());
    }

    public function test_a_conflict_waits_for_a_person(): void
    {
        $name = 'SATU';
        Http::fake(function () use (&$name) {
            return Http::response([['kode' => 'C1', 'nama' => $name]]);
        });
        $s = $this->sync($this->integration(), [], ['fields' => $this->fields(['code' => 'kode', 'name' => 'nama'])], ['conflict_rule' => 'MANUAL']);
        $run = fn () => $this->postJson("/api/integrations/syncs/{$s->id}/run")->assertOk()->json('data');
        $this->assertSame(1, $run()['created']);
        $this->travel(1)->hours();
        Customer::firstOrFail()->update(['name' => 'DI SINI']);
        $name = 'DI SANA';
        $this->assertSame(1, $run()['conflicts']);
        $this->assertSame('DI SINI', Customer::value('name'));
        $this->postJson('/api/integrations/sync-errors/'.IntegrationSyncError::value('id').'/resolve', ['keep' => 'EXTERNAL'])->assertNoContent();
        $this->assertSame('DI SANA', Customer::value('name'));
        $this->assertSame(1, $run()['skipped']);
    }

    public function test_items_keep_their_unit_and_new_ones_start_at_zero(): void
    {
        $this->item('A.1');
        \App\Models\Unit::firstOrCreate(['code' => 'KG'], ['name' => 'KG']);
        \App\Models\Warehouse::firstOrCreate(['code' => 'G1'], ['name' => 'G1', 'site_id' => \App\Models\Site::firstOrCreate(['code' => 'S1'], ['name' => 'S1'])->id]);
        Http::fake(['*' => Http::response([['sku' => 'A.1', 'n' => 'X', 'u' => 'KG'], ['sku' => 'A.2', 'n' => 'NEW', 'u' => 'PCS']])]);
        $s = $this->sync($this->integration(), [], ['entity' => 'items', 'fields' => $this->fields(['code' => 'sku', 'name' => 'n', 'unit' => 'u'])]);
        $this->postJson("/api/integrations/syncs/{$s->id}/run")->assertOk()->assertJsonPath('data.failed', 1)->assertJsonPath('data.created', 1);
        $this->assertSame('NEW', Item::where('code', 'A.2')->value('description'));
        $this->assertSame('BOLT', Item::where('code', 'A.1')->value('description'));
    }

    public function test_push_sends_each_record_once_and_a_dead_receiver_is_tried_again(): void
    {
        $this->item('A.1');
        $this->item('A.2');
        $i = $this->integration(['items.read']);
        $s = $this->sync($i, ['method' => 'POST'], ['direction' => 'OUT', 'entity' => 'items', 'fields' => $this->fields(['product_code' => 'code', 'meta.name' => 'name'])], ['every_minutes' => 60]);
        $up = false;
        Http::fake(function () use (&$up) {
            return Http::response(['id' => 9], $up ? 201 : 503);
        });
        $this->postJson("/api/integrations/syncs/{$s->id}/run")->assertOk()->assertJsonPath('data.status', 'FAILED');
        $this->assertTrue($s->refresh()->next_run_at->lte(now()->addMinutes(5)));
        $up = true;
        $this->travel(6)->minutes();
        app(Worker::class)->run(20);
        $this->assertSame('SUCCESS', $s->runs()->first()->status);
        $this->assertSame(2, $s->runs()->first()->created);
        Http::assertSent(fn ($r) => $r['product_code'] === 'A.2' && $r['meta']['name'] === 'BOLT' && $r->hasHeader('Idempotency-Key'));
        $this->postJson("/api/integrations/syncs/{$s->id}/run")->assertOk()->assertJsonPath('data.skipped', 2);
    }

    public function test_mapping_rules(): void
    {
        $i = $this->integration();
        $base = ['name' => 'm', 'direction' => 'IN', 'entity' => 'customers'];
        $this->postJson("/api/integrations/{$i->id}/mappings", $base + ['fields' => $this->fields(['code' => 'a'])])->assertUnprocessable();
        $this->postJson("/api/integrations/{$i->id}/mappings", $base + ['fields' => $this->fields(['name' => 'a', 'stock' => 'b'])])->assertUnprocessable();
        $this->postJson("/api/integrations/{$i->id}/mappings", $base + ['fields' => $this->fields(['name' => ['source_path' => 'a', 'transforms' => [['fn' => 'eval']]]])])->assertUnprocessable();
        $this->postJson("/api/integrations/{$i->id}/mappings/preview", $base + ['sample' => ['a' => ' x '], 'fields' => $this->fields(['name' => ['source_path' => 'a', 'transforms' => [['fn' => 'trim'], ['fn' => 'upper']]], 'address' => ['static_value' => 'JKT']])])
            ->assertOk()->assertJsonPath('data.record.name', 'X')->assertJsonPath('data.record.address', 'JKT');
    }

    public function test_outgoing_webhooks_are_signed_and_retried(): void
    {
        $i = $this->integration(['items.read']);
        $this->postJson('/api/integrations/webhooks', ['integration_id' => $i->id, 'direction' => 'OUT', 'name' => 'w', 'url' => 'https://hook.example.com/x', 'events' => ['stock.updated']])->assertUnprocessable();
        $secret = $this->postJson('/api/integrations/webhooks', ['integration_id' => $i->id, 'direction' => 'OUT', 'name' => 'w', 'url' => 'https://hook.example.com/x', 'events' => ['item.created']])->assertCreated()->json('plain_secret');
        $this->assertStringNotContainsString($secret, $this->getJson('/api/integrations/webhooks')->getContent());
        $up = false;
        Http::fake(function () use (&$up) {
            return Http::response('', $up ? 200 : 500);
        });
        $this->item('A.9');
        app(Worker::class)->run(20);
        $d = WebhookDelivery::firstOrFail();
        $this->assertSame(['PENDING', 1], [$d->status, $d->attempts]);
        app(Worker::class)->run(20); // not yet its time
        $this->assertSame(1, $d->refresh()->attempts);
        $up = true;
        $this->travel(2)->minutes();
        app(Worker::class)->run(20);
        $this->assertSame(['DELIVERED', 2], [$d->refresh()->status, $d->attempts]);
        Http::assertSent(function ($r) use ($secret) {
            preg_match('/^t=(\d+),v1=(\w+)$/', $r->header('X-Stockwise-Signature')[0], $m);

            return $m[2] === hash_hmac('sha256', "{$m[1]}.{$r->body()}", $secret) && json_decode($r->body(), true)['data']['code'] === 'A.9';
        });
    }

    public function test_incoming_webhooks_check_signature_age_and_repeats(): void
    {
        $i = $this->integration();
        $m = $this->postJson("/api/integrations/{$i->id}/mappings", ['name' => 'm', 'direction' => 'IN', 'entity' => 'customers', 'fields' => $this->fields(['name' => 'nama'])])->assertOk()->json('data.id');
        $r = $this->postJson('/api/integrations/webhooks', ['integration_id' => $i->id, 'direction' => 'IN', 'name' => 'in', 'mapping_id' => $m, 'options' => ['records_path' => 'data']])->assertCreated();
        $path = parse_url($r->json('data.url'), PHP_URL_PATH);
        $secret = $r->json('plain_secret');
        $send = fn (array $p, ?int $t = null, ?string $s = null) => $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_STOCKWISE_SIGNATURE' => Webhooks::sign(json_encode($p), $s ?? $secret, $t)], json_encode($p));

        $send(['id' => 'e1', 'data' => ['nama' => 'PT A']], null, 'wrong-secret')->assertUnauthorized();
        $send(['id' => 'e1', 'data' => ['nama' => 'PT A']], time() - 3600)->assertUnauthorized();
        $this->assertSame(0, Customer::count());
        $send(['id' => 'e1', 'data' => ['nama' => 'PT A']])->assertOk()->assertJsonPath('data.status', 'ok');
        $send(['id' => 'e1', 'data' => ['nama' => 'PT B']])->assertOk()->assertJsonPath('data.status', 'duplicate');
        $this->assertSame(['PT A'], Customer::pluck('name')->all());
        $send(['id' => 'e2', 'other' => 1])->assertUnprocessable();
        $send(['id' => 'e2', 'data' => ['nama' => 'PT C']])->assertOk();
        $this->assertSame(2, Customer::count());
    }

    public function test_export_and_import_make_a_draft_copy(): void
    {
        $i = $this->integration(['items.read']);
        $this->sync($i, [], ['fields' => $this->fields(['name' => 'nama'])]);
        $file = $this->getJson("/api/integrations/{$i->id}/export")->assertOk()->json();
        $copy = $this->postJson('/api/integrations/import', ['file' => $file])->assertCreated()->json('data');
        $this->assertSame('DRAFT', $copy['status']);
        $this->assertSame([1, 1], [count($copy['endpoints']), count($copy['mappings'])]);
        $this->assertFalse(IntegrationSync::where('integration_id', $copy['id'])->firstOrFail()->is_active);
        $this->deleteJson("/api/integrations/{$i->id}")->assertNoContent();
    }
}
