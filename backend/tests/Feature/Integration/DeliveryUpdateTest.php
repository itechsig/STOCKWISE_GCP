<?php

namespace Tests\Feature\Integration;

use App\Models\Customer;
use App\Models\SalesOrder;
use App\Services\DeliveryTracking;
use App\Support\SchemaCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** The DMS reports the delivery of a Sales Order; the order shows it. */
class DeliveryUpdateTest extends IntegrationTestCase
{
    private function order(string $number, string $status = 'CONFIRMED', ?string $method = 'DELIVERY'): SalesOrder
    {
        $c = Customer::firstOrCreate(['name' => 'PT A'], ['is_active' => true]);

        return SalesOrder::forceCreate(['number' => $number, 'status' => $status, 'order_date' => '2026-12-24', 'customer_id' => $c->id, 'customer_name' => 'PT A',
            'delivery_method' => $method, 'created_by' => $this->admin->id, 'responsible_id' => $this->admin->id]);
    }

    private function say(string $key, array $body)
    {
        return $this->call_('POST', '/delivery-updates', $key, $body, ['Idempotency-Key' => uniqid('k', true)]);
    }

    public function test_every_step_shows_on_the_order_and_changes_nothing_else(): void
    {
        $o = $this->order('SO/XII/26/001');
        $key = $this->key($this->integration(['deliveries.update']));
        $of = ['order_number' => $o->number, 'delivery_number' => 'DMS-1'];
        $this->getJson("/api/sales-orders/{$o->id}")->assertOk()->assertJsonPath('data.deliveries', []);

        $this->say($key, $of + ['status' => 'ASSIGNED', 'driver' => 'Budi', 'vehicle' => 'B 1 XY', 'happened_at' => '2026-12-24T08:00:00+07:00'])->assertCreated()->assertJsonPath('data.driver', 'Budi');
        $this->say($key, $of + ['status' => 'ON_THE_WAY', 'happened_at' => '2026-12-24T09:00:00+07:00'])->assertCreated();
        // a step that arrives late does not take the delivery back
        $this->say($key, $of + ['status' => 'PICKED_UP', 'happened_at' => '2026-12-24T08:30:00+07:00'])->assertCreated()->assertJsonPath('data.status', 'ON_THE_WAY');
        $done = $of + ['status' => 'DELIVERED', 'received_by' => 'Ibu Sinta', 'happened_at' => '2026-12-24T10:00:00+07:00'];
        $this->say($key, $done)->assertCreated();
        $this->say($key, $done)->assertCreated(); // told twice, kept once

        $d = $this->getJson("/api/sales-orders/{$o->id}")->assertOk()->assertJsonPath('data.status', 'CONFIRMED')->json('data.deliveries');
        $this->assertCount(1, $d);
        $this->assertSame(['DMS-1', 'DELIVERED', 'Budi', 'B 1 XY', 'Ibu Sinta'], [$d[0]['number'], $d[0]['status'], $d[0]['driver'], $d[0]['vehicle'], $d[0]['received_by']]);
        $this->assertSame(['DELIVERED', 'ON_THE_WAY', 'PICKED_UP', 'ASSIGNED'], array_column($d[0]['steps'], 'status'));
        $this->assertTrue(Carbon::parse('2026-12-24T10:00:00+07:00')->equalTo($d[0]['at']));
        $this->getJson('/api/sales-orders')->assertOk()->assertJsonPath('data.0.tracking', 'DELIVERED')->assertJsonStructure(['data' => [['tracking_info' => ['driver', 'vehicle', 'at']]]]);
        $this->assertSame(0, DB::table('stock_movements')->count());

        // a second delivery of the same order stands beside the first
        $this->say($key, ['order_number' => $o->number, 'delivery_number' => 'DMS-2', 'status' => 'FAILED', 'note' => 'Toko tutup'])->assertCreated();
        $this->assertSame(['DMS-2', 'DMS-1'], array_column($this->getJson("/api/sales-orders/{$o->id}")->json('data.deliveries'), 'number'));
    }

    public function test_the_dms_is_read_and_its_own_words_are_shown(): void
    {
        $o = $this->order('SO/XII/26/001');
        $this->order('SO/JNE', 'CONFIRMED', 'COURIER');
        $url = "/api/sales-orders/{$o->id}";
        // no connection: nothing is asked, nothing is said
        $this->postJson("{$url}/read-dms")->assertOk()->assertJsonPath('data', null);

        $i = $this->integration();
        $rows = [['no' => 'TRIP-9', 'ref' => 'SO/XII/26/001', 'state' => 'Dalam Perjalanan', 'drv' => ['name' => 'Joko'], 'plat' => 'L 1 AB', 'upd' => '2026-12-24T09:00:00+07:00'],
            ['no' => 'TRIP-8', 'ref' => 'OTHER SYSTEM', 'state' => 'Selesai'], ['no' => 'TRIP-7', 'ref' => 'SO/JNE', 'state' => 'Selesai'], ['no' => 'TRIP-6', 'ref' => null, 'state' => 'Tahap 1']];
        $down = false;
        Http::fake(function () use (&$rows, &$down) {
            return $down ? Http::response('oops', 500) : Http::response(['data' => $rows]);
        });
        $e = $this->postJson("/api/integrations/{$i->id}/endpoints", ['name' => 'trips', 'method' => 'GET', 'path' => '/trips', 'options' => ['records_path' => 'data']])->assertCreated()->json('data.id');
        $map = ['order_number' => 'ref', 'delivery_number' => 'no', 'status' => 'state', 'driver' => 'drv.name', 'vehicle' => 'plat', 'happened_at' => 'upd'];
        $m = $this->postJson("/api/integrations/{$i->id}/mappings", ['name' => 'm', 'direction' => 'IN', 'entity' => 'deliveries',
            'fields' => array_map(fn ($t, $s) => ['target_field' => $t, 'source_path' => $s, 'data_type' => $t === 'happened_at' ? 'datetime' : 'string', 'is_required' => in_array($t, ['order_number', 'status'], true)], array_keys($map), $map)])->assertOk()->json('data.id');
        $sync = $this->postJson('/api/integrations/syncs', ['integration_id' => $i->id, 'name' => 's', 'endpoint_id' => $e, 'mapping_id' => $m, 'mode' => 'FULL', 'every_minutes' => 1, 'batch_size' => 100,
            'retry_minutes' => 1, 'conflict_rule' => 'EXTERNAL_WINS', 'is_active' => true])->assertCreated()->json('data.id');
        $read = function () use ($url) {
            $this->travel(1)->minutes();

            return $this->postJson("{$url}/read-dms")->assertOk()->json('data');
        };
        $steps = fn () => array_map(fn ($s) => [$s['status'], $s['label']], $this->getJson($url)->json('data.deliveries.0.steps') ?? []);

        $this->assertTrue($read()['ok']);
        $this->assertSame(['SUCCESS', 0], [DB::table('integration_sync_runs')->value('status'), DB::table('integration_sync_errors')->count()]);
        $this->assertSame([['ON_THE_WAY', 'Dalam Perjalanan']], $steps());
        $this->assertSame(['TRIP-9', 'Joko', 'L 1 AB'], array_values(array_intersect_key($this->getJson($url)->json('data.deliveries.0'), ['number' => 1, 'driver' => 1, 'vehicle' => 1])));
        $this->getJson('/api/sales-orders?search=26/001')->assertJsonPath('data.0.tracking_label', 'Dalam Perjalanan');
        $this->assertSame(1, DB::table(DeliveryTracking::TABLE)->count()); // the other two are not ours to show

        // read again: the DMS moved its time, not the delivery
        $rows[0]['upd'] = '2026-12-24T09:05:00+07:00';
        $read();
        $this->assertCount(1, $steps());
        // asked twice at once: the DMS is asked once
        $before = DB::table('integration_sync_runs')->count();
        $this->postJson("{$url}/read-dms")->assertOk();
        $this->assertSame($before, DB::table('integration_sync_runs')->count());

        // a word that says nothing here is reported, and the order keeps what it knew
        $rows[0]['state'] = 'Tahap 7';
        $read();
        $this->assertCount(1, $steps());
        $this->assertStringContainsString('Tahap 7', DB::table('integration_sync_errors')->value('message'));

        $down = true;
        $this->assertFalse($read()['ok']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.dms.ok', false)->assertJsonPath('data.deliveries.0.status', 'ON_THE_WAY');
        $this->getJson('/api/sales-orders/connections')->assertJsonPath('data.0.state', 'DOWN')->assertJsonPath('data.0.tells', true);
        // back again, done, with a time before what is known: it is still how things are now
        [$down, $rows[0]['state'], $rows[0]['upd']] = [false, 'Selesai', '2026-12-24T08:00:00+07:00'];
        $this->assertTrue($read()['ok']);
        $this->assertSame([['DELIVERED', 'Selesai'], ['ON_THE_WAY', 'Dalam Perjalanan']], $steps());
        $this->assertSame('CONFIRMED', $o->refresh()->status);
        // switched off: no longer asked
        $this->postJson("/api/integrations/syncs/{$sync}/toggle", ['is_active' => false])->assertOk();
        $this->assertNull($read());
    }

    /** docs/dms-import.json, imported as it is, against an answer as the DMS gives it. */
    public function test_the_prepared_connection_to_the_dms_works_once_its_key_is_typed(): void
    {
        $a = $this->order('SO/XII/26/006');
        $b = $this->order('SO/XII/26/010');
        $file = json_decode(file_get_contents(base_path('../docs/dms-import.json')), true);
        $i = $this->postJson('/api/integrations/import', ['file' => $file])->assertCreated()->json('data.id');
        $this->putJson("/api/integrations/{$i}/credentials", ['auth_type' => 'BEARER', 'secret' => ['token' => 'dms_test']])->assertOk();
        $this->postJson("/api/integrations/{$i}/status", ['status' => 'ACTIVE'])->assertOk();
        $this->postJson('/api/integrations/syncs/'.DB::table('integration_syncs')->value('id').'/toggle', ['is_active' => true])->assertOk();
        $row = fn (string $so, string $dr, string $s, string $label, array $trips = []) => ['soNumber' => $so, 'requestNumber' => $dr, 'status' => $s, 'statusLabel' => $label, 'neededBy' => '2026-12-23T10:00:00+00:00', 'updatedAt' => '2026-12-24T07:35:01+00:00', 'deliveries' => $trips];
        Http::fake(['*' => Http::response(['data' => [$row('SO/XII/26/006', 'DR-000017', 'received', 'Diterima DMS'), $row('SO/LAIN', 'DR-1', 'received', 'Diterima DMS'),
            $row('SO/XII/26/010', 'DR-000021', 'scheduled', 'Dijadwalkan', [['tripNumber' => 'TRIP-00002', 'date' => '2026-12-29', 'status' => 'scheduled']])], 'meta' => ['page' => 1, 'per_page' => 50, 'total' => 3, 'last_page' => 1]])]);
        $this->postJson("/api/sales-orders/{$a->id}/read-dms")->assertOk()->assertJsonPath('data.ok', true);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://dms-605215261237.asia-southeast2.run.app/api/v1/erp/delivery-status') && $r->hasHeader('Authorization', 'Bearer dms_test'));
        $of = fn ($o) => array_values(array_intersect_key($d = $this->getJson("/api/sales-orders/{$o->id}")->json('data.deliveries.0'), ['number' => 1, 'status' => 1, 'label' => 1])) + ['note' => $d['steps'][0]['note']];
        $this->assertSame(['DR-000017', 'ACCEPTED', 'Diterima DMS', 'note' => null], $of($a)); // taken in by the DMS, not received by the customer
        $this->assertSame(['DR-000021', 'ACCEPTED', 'Dijadwalkan', 'note' => 'TRIP-00002'], $of($b));
        $this->assertSame(0, DB::table('integration_sync_errors')->count());
    }

    /** The sign on the Sales Order pages: contact is what really happened, never a guess, and it holds no secret. */
    public function test_the_sales_pages_tell_whether_there_is_contact(): void
    {
        $url = '/api/sales-orders/connections';
        $this->getJson($url)->assertOk()->assertJsonPath('data', []);
        $this->integration(['items.read']); // has nothing to do with Sales Orders
        $i = $this->integration(['sales_orders.read']);
        $this->getJson($url)->assertOk()->assertJsonPath('data', []); // no key: it cannot call
        $key = $this->key($i);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.state', 'NEW')->assertJsonPath('data.0.reads', true)->assertJsonPath('data.0.tells', false);
        $this->call_('GET', '/items', $key)->assertForbidden(); // a refused call is no contact
        $this->getJson($url)->assertJsonPath('data.0.state', 'NEW');
        $this->call_('GET', '/sales-orders', $key)->assertOk();
        $r = $this->getJson($url)->assertJsonPath('data.0.state', 'CONNECTED');
        $this->assertSame(['last_at', 'name', 'reads', 'state', 'tells'], collect($r->json('data.0'))->keys()->sort()->values()->all());
        $this->travel(2)->days();
        $this->getJson($url)->assertJsonPath('data.0.state', 'QUIET');
        $this->travelBack();
        $this->postJson("/api/integrations/{$i->id}/status", ['status' => 'INACTIVE'])->assertOk();
        $this->getJson($url)->assertJsonPath('data', []);
    }

    public function test_what_is_refused(): void
    {
        $ok = $this->order('SO/OK');
        $this->order('SO/DRAFT', 'DRAFT');
        $this->order('SO/JNE', 'CONFIRMED', 'COURIER');
        $key = $this->key($this->integration(['deliveries.update']));
        $try = fn (array $x) => $this->say($key, $x + ['order_number' => 'SO/OK', 'delivery_number' => 'D', 'status' => 'ASSIGNED']);

        $try(['order_number' => 'SO/NONE'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $try(['order_number' => 'SO/DRAFT'])->assertStatus(422);
        $try(['order_number' => 'SO/JNE'])->assertStatus(422);
        $try(['status' => 'FLYING'])->assertStatus(422);
        $try(['delivery_order' => 'NPBG/OTHER'])->assertStatus(422);
        $try(['happened_at' => now()->addHour()->toIso8601String()])->assertStatus(422);
        $this->say($this->key($this->integration(['sales_orders.read'])), ['order_number' => 'SO/OK', 'delivery_number' => 'D', 'status' => 'ASSIGNED'])->assertForbidden();
        $this->assertSame(0, DB::table(DeliveryTracking::TABLE)->count());

        // before the migration: the orders open as before, the endpoint says so
        Schema::drop(DeliveryTracking::TABLE);
        SchemaCache::forget();
        $this->getJson("/api/sales-orders/{$ok->id}")->assertOk()->assertJsonPath('data.deliveries', []);
        $this->getJson('/api/sales-orders')->assertOk();
        $this->assertSame(503, $try([])->status());
    }

    public function test_a_connection_limited_to_prepared_goods_gets_no_order_and_no_news_before(): void
    {
        $limit = 'only:sales_orders.prepared';
        $all = $this->integration(['sales_orders.read']);
        $dms = $this->integration(['sales_orders.read', 'deliveries.update', $limit]);
        [$a, $b] = [$this->key($all), $this->key($dms)];
        foreach ([$all, $dms] as $i) {
            $this->postJson('/api/integrations/webhooks', ['integration_id' => $i->id, 'direction' => 'OUT', 'name' => 'w', 'url' => 'https://hook.example.com/x', 'events' => ['sales.order.approved']])->assertCreated();
        }
        \App\Services\Integration\IntegrationEvents::forget();
        $o = $this->order('SO/EARLY', 'WAITING');
        $o->update(['status' => 'CONFIRMED']);
        app(\App\Services\Integration\Webhooks::class)->fanOut();
        $this->assertSame([$all->id], \Illuminate\Support\Facades\DB::table('webhook_deliveries as d')->join('webhook_subscriptions as s', 's.id', '=', 'd.subscription_id')->pluck('s.integration_id')->all());
        $get = fn (string $key) => $this->withToken($key)->getJson('/api/v1/sales-orders')->assertOk()->json('meta.total');
        $this->assertSame([1, 0], [$get($a), $get($b)]);
        // one the delivery system has already stays in its sight
        app(\App\Services\DeliveryTracking::class)->record($dms, ['order_number' => 'SO/EARLY', 'delivery_number' => 'DR-1', 'status' => 'ACCEPTED']);
        $this->assertSame(1, $get($b));
    }

    public function test_the_trip_comes_before_the_order_taken_in_and_a_cancelled_one_last(): void
    {
        $i = $this->integration(['sales_orders.read', 'deliveries.update']);
        $o = $this->order('SO/TWO');
        $t = app(\App\Services\DeliveryTracking::class);
        foreach ([['TRIP-1', 'ASSIGNED', 3], ['DR-1', 'ACCEPTED', 2], ['TRIP-0', 'CANCELLED', 1]] as [$no, $status, $ago]) {
            $t->record($i, ['order_number' => 'SO/TWO', 'delivery_number' => $no, 'status' => $status, 'happened_at' => now()->subHours($ago)->toIso8601String()]);
        }
        $this->assertSame(['TRIP-1', 'DR-1', 'TRIP-0'], $t->of([$o->id])->get($o->id)->pluck('number')->all());
    }

    public function test_the_migration_limits_only_who_reports_deliveries(): void
    {
        $limit = 'only:sales_orders.prepared';
        $dms = $this->integration(['sales_orders.read', 'deliveries.update']);
        $other = $this->integration(['sales_orders.read']);
        $m = require database_path('migrations/2026_12_30_120000_delivery_systems_get_prepared_sales_orders.php');
        $m->up();
        $m->up();
        $this->assertSame(1, $dms->scopes()->where('scope', $limit)->count());
        $this->assertSame(0, $other->scopes()->where('scope', $limit)->count());
    }
}
