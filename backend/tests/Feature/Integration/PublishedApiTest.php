<?php

namespace Tests\Feature\Integration;

use App\Models\Integration\ApiKey;
use App\Models\Integration\ApiLog;
use App\Models\ItemRequest;
use App\Models\PpbDraft;
use App\Models\Vendor;
use App\Services\Integration\Access;
use App\Services\Integration\ApiCatalog;
use App\Services\Integration\DataReader;
use App\Support\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

    public function test_employees_are_shared_and_their_phone_numbers_only_where_allowed(): void
    {
        $d = \App\Models\Department::create(['name' => 'HELPER']);
        \App\Models\Employee::create(['name' => 'ROSA INDAH', 'department_id' => $d->id, 'education' => 'S1', 'phone_wa' => '0812-0000-0001']);
        $read = fn ($i) => $this->call_('GET', '/organization/employees?search=rosa', $this->key($i))->assertOk()->json('data.0');
        $all = $this->integration(['read:employees']);
        $this->assertSame(['ROSA INDAH', 'HELPER', 'S1', '0812-0000-0001', null], array_values(array_intersect_key($read($all), array_flip(['name', 'department', 'education', 'phone', 'office_phone']))));

        // who had access before these fields were there does not get them by itself; the administrator can tick them
        (require database_path('migrations/2026_12_30_110000_keep_employee_contacts_from_existing_api_access.php'))->up();
        $this->assertSame([], array_intersect(['education', 'phone', 'office_phone'], array_keys($read($all->refresh()))));
        $this->putJson("/api/integrations/{$all->id}/access", ['scopes' => ['read:employees', 'hide:employees.office_phone'], 'ip_rules' => []])->assertOk();
        $this->assertSame('0812-0000-0001', $read($all->refresh())['phone']);
        $this->call_('GET', '/organization/employees', $this->key($this->integration(['read:sites'])))->assertForbidden();
    }

    public function test_every_right_is_offered_once_and_opens_a_published_list(): void
    {
        $offered = array_merge(...array_values(ApiCatalog::GROUPS));
        $this->assertSame(collect(ApiCatalog::SCOPES)->keys()->diff(['prices.read'])->sort()->values()->all(), collect($offered)->sort()->values()->all());
        $used = array_column(ApiCatalog::endpoints(), 'scope');
        $this->assertSame([], array_values(array_diff(Access::expand(array_diff(array_keys(ApiCatalog::SCOPES), ['prices.read'])), $used)));
        foreach (ApiCatalog::endpoints() as $id => $e) {
            $this->assertSame(true, $e['entity'] === null || $e['method'] === 'POST' || DataReader::scope($e['entity']) === $e['scope'], $id);
        }
        $this->getJson('/api/integrations/catalog')->assertOk()->assertJsonPath('data.access.0.label', 'Master data');
        $this->assertSame(array_keys(DataReader::ENTITIES), collect(Access::choices())->flatMap(fn ($g) => collect($g['data'])->pluck('key'))->sortBy(fn ($e) => array_search($e, array_keys(DataReader::ENTITIES), true))->values()->all());
        $this->assertLessThanOrEqual(60, max(array_map('strlen', array_keys(Access::known()))));
    }

    public function test_one_kind_of_data_and_its_fields_can_be_chosen(): void
    {
        \App\Models\Customer::create(['name' => 'PT A', 'phone' => '0812', 'is_active' => true]);
        $i = $this->integration(['read:customers', 'hide:customers.phone', 'hide:customers.tax_no']);
        $key = $this->key($i);
        $row = $this->call_('GET', '/customers', $key)->assertOk()->json('data.0');
        $this->assertSame('PT A', $row['name']);
        $this->assertArrayNotHasKey('phone', $row);
        $this->assertArrayNotHasKey('tax_no', $row);
        $this->call_('GET', '/vendors', $key)->assertForbidden()->assertJsonPath('error.code', 'missing_scope');
        $doc = $this->call_('GET', '/openapi.json', $key)->assertOk();
        $this->assertArrayNotHasKey('phone', $doc->json('components.schemas.customers.properties'));
        $this->assertArrayNotHasKey('/vendors', $doc->json('paths'));

        // the wide right of before still opens all of its lists, and the screen gets it written out
        $old = $this->integration(['partners.read']);
        $this->assertSame(['read:customer_addresses', 'read:customers', 'read:vendors'], $this->getJson("/api/integrations/{$old->id}")->json('data.scopes'));
        $this->assertArrayHasKey('phone', $this->call_('GET', '/customers', $oldKey = $this->key($old))->assertOk()->json('data.0'));
        $this->call_('GET', '/vendors', $oldKey)->assertOk();
        foreach (['hide:customers.id', 'hide:customers.nothing', 'read:secrets'] as $wrong) {
            $this->putJson("/api/integrations/{$i->id}/access", ['scopes' => [$wrong], 'ip_rules' => []])->assertJsonValidationErrors('scopes');
        }
    }

    public function test_fields_and_prices_of_the_lines_follow_the_choice(): void
    {
        $line = ['line' => 1, 'item_code' => 'A', 'qty' => 2, 'price' => 5, 'total' => 10];
        $order = ['number' => 'PO-1', 'vendor' => 'PT V', 'total' => 10, 'items' => [$line]];
        $trim = fn (array $rights) => (new Access($rights))->trim('purchase_orders', $order);
        $this->assertSame(['number' => 'PO-1', 'vendor' => 'PT V', 'items' => [['line' => 1, 'item_code' => 'A', 'qty' => 2]]], $trim(['purchase_orders.read', 'price:sales_orders']));
        $this->assertSame($order, $trim(['purchase_orders.read', 'price:purchase_orders']));
        $this->assertSame($order, $trim(['purchase_orders.read', 'prices.read']));
        $this->assertSame(['number' => 'PO-1', 'total' => 10, 'items' => [['line' => 1, 'item_code' => 'A', 'qty' => 2, 'total' => 10]]],
            $trim(['price:purchase_orders', 'hide:purchase_orders.vendor', 'hide:purchase_orders.items.price']));
        $all = array_map(fn ($f) => "hide:purchase_orders.{$f['path']}", array_filter(Access::fields('purchase_orders'), fn ($f) => str_starts_with($f['path'], 'items.')));
        $this->assertArrayNotHasKey('items', $trim($all));
        // the pickups of a sales order are a list of their own
        $so = ['number' => 'SO-1', 'pickups' => [['status' => 'READY', 'taken_by' => 'Budi', 'items' => [['qty' => 1]]]]];
        $this->assertSame(['number' => 'SO-1', 'pickups' => [['status' => 'READY']]], (new Access(['hide:sales_orders.pickups.taken_by', 'hide:sales_orders.pickups.items']))->trim('sales_orders', $so));
    }

    public function test_one_step_makes_a_working_key(): void
    {
        $this->item('A.1');
        $made = $this->postJson('/api/integrations/quick', ['name' => 'Website', 'scopes' => ['items.read'], 'expires_in_days' => 30])
            ->assertCreated()->assertJsonPath('data.status', 'ACTIVE')->assertJsonPath('example', '/items');
        $this->call_('GET', $made->json('example'), $made->json('plain_key'))->assertOk()->assertJsonPath('data.0.code', 'A.1');
        $this->call_('GET', '/sales-orders', $made->json('plain_key'))->assertForbidden();
        $this->postJson('/api/integrations/quick', ['name' => 'Website 2', 'scopes' => []])->assertUnprocessable();
        $this->postJson('/api/integrations/quick', ['name' => 'Website', 'scopes' => ['items.read']])->assertJsonValidationErrors('name');
        $this->actingAsRole('manager');
        $this->postJson('/api/integrations/quick', ['name' => 'x', 'scopes' => ['items.read']])->assertForbidden();
    }

    public function test_an_order_names_the_admin_and_division_and_lists_several_statuses(): void
    {
        $dept = DB::table('departments')->insertGetId(['name' => 'SALES COUNTER', 'is_active' => true]);
        $emp = \App\Models\Employee::create(['name' => 'Rina', 'department_id' => $dept, 'is_active' => true]);
        $this->admin->forceFill(['name' => 'Rina', 'employee_id' => $emp->id])->save();
        $other = \App\Models\User::factory()->create(['name' => 'Budi']);
        $customer = \App\Models\Customer::create(['name' => 'PT A', 'is_active' => true])->id;
        foreach (['CONFIRMED', 'DONE', 'DRAFT'] as $n => $status) {
            \App\Models\SalesOrder::forceCreate(['number' => "SO-{$n}", 'status' => $status, 'order_date' => '2026-12-24', 'customer_name' => 'PT A', 'customer_id' => $customer, 'created_by' => $n ? $other->id : $this->admin->id, 'done_by' => $n === 1 ? $this->admin->id : null]);
        }
        $key = $this->key($this->integration(['sales_orders.read']));
        $rows = collect($this->call_('GET', '/sales-orders?status=confirmed,DONE', $key)->assertOk()->assertJsonPath('meta.total', 2)->json('data'))->keyBy('number');
        $this->assertSame(['Rina', $this->admin->id, 'SALES COUNTER'], [$rows['SO-0']['created_by'], $rows['SO-0']['created_by_id'], $rows['SO-0']['division']]);
        $this->assertSame(['Budi', null, 'Rina'], [$rows['SO-1']['created_by'], $rows['SO-1']['division'], $rows['SO-1']['done_by']]);
        $this->call_('GET', '/sales-orders?status=DONE', $key)->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_the_other_modules_need_their_own_right_and_prices_theirs(): void
    {
        $item = $this->item('A.1');
        $vendor = Vendor::factory()->create(['name' => 'PT VENDOR']);
        DB::table('vendor_prices')->insert(['item_id' => $item->id, 'vendor_id' => $vendor->id, 'unit_id' => $item->unit_id, 'price' => 1500, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $plain = $this->key($this->integration(['purchase_information.read']));
        $this->call_('GET', '/purchase-information?item_code=A.1', $plain)->assertOk()->assertJsonPath('data.0.vendor', 'PT VENDOR')->assertJsonMissingPath('data.0.price');
        $this->call_('GET', '/accounting/journals', $plain)->assertForbidden()->assertJsonPath('error.code', 'missing_scope');
        $priced = $this->key($this->integration(['purchase_information.read', 'prices.read']));
        $this->call_('GET', '/purchase-information', $priced)->assertOk()->assertJsonPath('data.0.price', 1500);
    }

    /** a server where the accounting migration has not run yet */
    public function test_a_module_without_its_tables_answers_an_empty_list(): void
    {
        $key = $this->key($this->integration(['accounting.read']));
        SchemaCache::forget();
        Schema::drop('item_costs');
        $this->call_('GET', '/accounting/stock-values', $key)->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('data', []);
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
        // the link itself: a page in a browser, the OpenAPI file for a program
        $page = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->get($page, ['Accept' => 'text/html'])->assertOk()->assertSee('<div id="root">', false);
        $this->get($page, ['Accept' => '*/*'])->assertRedirect("{$docs}?".parse_url($url, PHP_URL_QUERY));
        $this->getJson('/api/none')->assertNotFound();
        $this->travel(4)->days();
        $this->getJson("{$docs}?".http_build_query($q))->assertForbidden();

        $this->actingAsRole('manager');
        $this->getJson('/api/integrations')->assertForbidden();
        $this->getJson('/api/integrations/logs')->assertForbidden();
        $this->postJson("/api/integrations/{$i->id}/keys", ['name' => 'x'])->assertForbidden();
    }
}
