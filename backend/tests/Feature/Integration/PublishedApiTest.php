<?php

namespace Tests\Feature\Integration;

use App\Models\Integration\ApiKey;
use App\Models\Integration\ApiLog;
use App\Models\ItemRequest;
use App\Models\PpbDraft;
use App\Services\Integration\ApiCatalog;
use Illuminate\Support\Facades\DB;

class PublishedApiTest extends IntegrationTestCase
{
    public function test_a_key_reads_what_its_scopes_open_and_nothing_else(): void
    {
        $this->item('A.1');
        $i = $this->integration(['items.read']);
        $key = $this->key($i);

        $this->call_('GET', '/items', $key)->assertOk()->assertJsonPath('data.0.code', 'A.1')->assertJsonPath('meta.total', 1);
        $this->call_('GET', '/items/A.1', $key)->assertOk()->assertJsonPath('data.name', 'BOLT');
        $this->call_('GET', '/items/NONE', $key)->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $this->call_('GET', '/inventory/stock', $key)->assertForbidden()->assertJsonPath('error.code', 'missing_scope');
        $this->call_('POST', '/requests', $key, [], ['Idempotency-Key' => 'x'])->assertForbidden();
        // a key opens nothing of the application itself
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->getJson('/api/me', ['Authorization' => "Bearer {$key}"])->assertUnauthorized();
        $this->assertSame(5, ApiLog::where('direction', 'IN')->count());
        $this->assertSame(5, (int) DB::table('api_usage_daily')->sum('requests'));
    }

    public function test_every_published_list_answers(): void
    {
        $i = $this->integration(array_keys(ApiCatalog::SCOPES));
        $key = $this->key($i);
        foreach (ApiCatalog::endpoints() as $id => $e) {
            if ($e['method'] === 'GET' && ! isset($e['one'])) {
                $this->assertSame(200, $this->call_('GET', $e['path'], $key)->status(), $id);
            }
        }
        $this->call_('GET', '/ping', $key)->assertOk()->assertJsonPath('data.integration', $i->name);
        $this->call_('GET', '/openapi.json', $key)->assertOk()->assertJsonPath('openapi', '3.1.0');
    }

    public function test_wrong_expired_revoked_and_rotated_keys(): void
    {
        $i = $this->integration(['items.read']);
        $key = $this->key($i, ['expires_in_days' => 10]);
        $row = ApiKey::firstOrFail();
        $this->assertStringNotContainsString(substr($key, 15), json_encode($row->getAttributes()));
        $this->assertStringNotContainsString(substr($key, 15), $this->getJson("/api/integrations/{$i->id}")->getContent());

        $this->call_('GET', '/items', 'swk_wrong')->assertUnauthorized()->assertJsonPath('error.code', 'invalid_key');
        $this->call_('GET', '/items', substr($key, 0, -1).(str_ends_with($key, 'a') ? 'b' : 'a'))->assertUnauthorized();

        $new = $this->postJson("/api/integrations/{$i->id}/keys/{$row->id}/rotate", ['grace_hours' => 24])->assertCreated()->json('plain_key');
        $this->call_('GET', '/items', $key)->assertOk();
        $this->call_('GET', '/items', $new)->assertOk();
        $this->travel(25)->hours();
        $this->call_('GET', '/items', $key)->assertUnauthorized()->assertJsonPath('error.code', 'key_expired');
        $this->call_('GET', '/items', $new)->assertOk();

        $this->postJson("/api/integrations/{$i->id}/keys/".ApiKey::max('id').'/revoke')->assertOk();
        $this->call_('GET', '/items', $new)->assertUnauthorized()->assertJsonPath('error.code', 'key_revoked');
    }

    public function test_inactive_integration_ip_rules_switched_off_endpoint_and_rate_limit(): void
    {
        $i = $this->integration(['items.read']);
        $key = $this->key($i);
        $this->putJson("/api/integrations/{$i->id}/access", ['scopes' => ['items.read'], 'ip_rules' => [['cidr' => '10.9.0.0/16', 'action' => 'ALLOW']]])->assertOk();
        $this->call_('GET', '/items', $key)->assertForbidden()->assertJsonPath('error.code', 'ip_not_allowed');
        $this->putJson("/api/integrations/{$i->id}/access", ['scopes' => ['items.read'], 'ip_rules' => [['cidr' => 'abc', 'action' => 'ALLOW']]])->assertUnprocessable();
        $this->putJson("/api/integrations/{$i->id}/access", ['scopes' => ['items.read'], 'ip_rules' => [['cidr' => '127.0.0.1', 'action' => 'ALLOW']]])->assertOk();
        $this->call_('GET', '/items', $key)->assertOk();

        $this->putJson('/api/integrations/published/items.index', ['is_enabled' => false])->assertOk();
        $this->call_('GET', '/items', $key)->assertNotFound()->assertJsonPath('error.code', 'endpoint_disabled');
        $this->putJson('/api/integrations/published/items.index', ['is_enabled' => true, 'rate_limit' => 3])->assertOk();
        $this->call_('GET', '/items', $key)->assertOk()->assertHeader('X-RateLimit-Limit', '3');
        $this->call_('GET', '/items', $key)->assertOk();
        $this->call_('GET', '/items', $key)->assertStatus(429)->assertHeader('Retry-After');

        $this->postJson("/api/integrations/{$i->id}/status", ['status' => 'INACTIVE'])->assertOk();
        $this->call_('GET', '/items', $key)->assertForbidden()->assertJsonPath('error.code', 'integration_inactive');
    }

    public function test_a_request_is_made_once_per_idempotency_key(): void
    {
        $this->item('A.1');
        $key = $this->key($this->integration(['requests.create', 'purchase_requests.create']));
        $body = ['requester_name' => 'Budi', 'needed_date' => '2030-01-15', 'items' => [['item_code' => 'A.1', 'qty' => 2]]];

        $this->call_('POST', '/requests', $key, $body)->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
        $first = $this->call_('POST', '/requests', $key, $body, ['Idempotency-Key' => 'k1'])->assertCreated();
        $this->call_('POST', '/requests', $key, $body, ['Idempotency-Key' => 'k1'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.number', $first->json('data.number'));
        $this->call_('POST', '/requests', $key, ['requester_name' => 'Ani'] + $body, ['Idempotency-Key' => 'k1'])->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');
        $this->assertSame(1, ItemRequest::count());

        // refused: may be corrected and sent again with the same key
        $this->call_('POST', '/requests', $key, ['items' => [['item_code' => 'NOPE', 'qty' => 1]]] + $body, ['Idempotency-Key' => 'k2'])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
        $this->call_('POST', '/requests', $key, $body, ['Idempotency-Key' => 'k2'])->assertCreated();

        $this->call_('POST', '/purchase-requests', $key, ['items' => [['item_code' => 'A.1', 'qty' => 5]]], ['Idempotency-Key' => 'k3'])->assertCreated();
        $this->assertSame('API', PpbDraft::firstOrFail()->source);
        $this->getJson('/api/ppb-draft-lines')->assertOk();
    }

    public function test_unknown_filters_are_refused_and_secrets_stay_out_of_the_log(): void
    {
        $key = $this->key($this->integration(['items.read']));
        $this->call_('GET', '/items?serach=x', $key)->assertUnprocessable();
        $this->call_('GET', '/items?api_key=supersecretvalue', $key)->assertUnprocessable();
        $this->assertStringNotContainsString('supersecretvalue', json_encode(DB::table('api_logs')->get()));
        $this->assertStringNotContainsString($key, json_encode(DB::table('api_logs')->get()));
    }

    public function test_only_the_super_admin_manages_it_and_shared_docs_need_their_signature(): void
    {
        $i = $this->integration(['items.read']);
        $url = $this->postJson("/api/integrations/{$i->id}/docs-link", ['days' => 3])->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $docs = "/api/public/api-docs/{$i->uuid}";
        $paths = $this->getJson("{$docs}?".http_build_query($q))->assertOk()->json('paths');
        $this->assertArrayHasKey('/items', $paths);
        $this->assertArrayNotHasKey('/inventory/stock', $paths);
        $this->getJson("{$docs}?".http_build_query(['expires' => $q['expires'] + 999] + $q))->assertForbidden();
        $this->travel(4)->days();
        $this->getJson("{$docs}?".http_build_query($q))->assertForbidden();

        $this->actingAsRole('manager');
        $this->getJson('/api/integrations')->assertForbidden();
        $this->getJson('/api/integrations/logs')->assertForbidden();
        $this->postJson("/api/integrations/{$i->id}/keys", ['name' => 'x'])->assertForbidden();
    }
}
