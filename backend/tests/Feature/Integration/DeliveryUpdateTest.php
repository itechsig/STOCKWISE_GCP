<?php

namespace Tests\Feature\Integration;

use App\Models\Customer;
use App\Models\SalesOrder;
use App\Services\DeliveryTracking;
use App\Support\SchemaCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
        $this->getJson('/api/sales-orders')->assertOk()->assertJsonPath('data.0.tracking', 'DELIVERED');
        $this->assertSame(0, DB::table('stock_movements')->count());

        // a second delivery of the same order stands beside the first
        $this->say($key, ['order_number' => $o->number, 'delivery_number' => 'DMS-2', 'status' => 'FAILED', 'note' => 'Toko tutup'])->assertCreated();
        $this->assertSame(['DMS-2', 'DMS-1'], array_column($this->getJson("/api/sales-orders/{$o->id}")->json('data.deliveries'), 'number'));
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
}
