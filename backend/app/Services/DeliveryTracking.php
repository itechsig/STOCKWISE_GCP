<?php

namespace App\Services;

use App\Models\Integration\Integration;
use App\Models\SalesOrder;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\SchemaCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The delivery of a Sales Order "delivered by us" as the DMS reports it: the DMS picks the driver and drives, STOCKWISE
 * shows it. It is information only: no stock moves and the order's own status stays (the signed delivery note is still
 * recorded at the shipment).
 */
class DeliveryTracking
{
    public const TABLE = 'sales_order_delivery_updates';

    public const STATUSES = ['ACCEPTED', 'ASSIGNED', 'PICKED_UP', 'ON_THE_WAY', 'ARRIVED', 'DELIVERED', 'FAILED', 'CANCELLED'];

    /** Until migration 2026_12_26_100000 has run nothing is received or shown. */
    public static function ready(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    /**
     * One step of a delivery. The same step sent again (same time) changes nothing.
     *
     * @param  array{order_number:string, delivery_number:string, status:string, happened_at?:?string, delivery_order?:?string, driver?:?string, vehicle?:?string, received_by?:?string, note?:?string}  $data
     * @return array<string, mixed> the delivery as it stands now
     */
    public function record(Integration $integration, array $data): array
    {
        abort_unless(self::ready(), 503, 'Not available on this server yet.');
        $order = SalesOrder::where('number', $data['order_number'])->first();
        if (! $order) {
            throw ValidationException::withMessages(['order_number' => 'This sales order does not exist.']);
        }
        if (! in_array($order->status, ['CONFIRMED', 'DONE'], true)) {
            throw ValidationException::withMessages(['order_number' => "This sales order is {$order->status}: only a confirmed one is delivered."]);
        }
        if (in_array($order->delivery_method, ['PICKUP', 'COURIER'], true)) {
            throw ValidationException::withMessages(['order_number' => "This sales order is not delivered by us ({$order->delivery_method})."]);
        }
        $do = $data['delivery_order'] ?? null;
        if ($do !== null && ! $this->deliveryOrders($order->id)->contains($do)) {
            throw ValidationException::withMessages(['delivery_order' => 'This delivery order is not one of the sales order.']);
        }
        $at = isset($data['happened_at']) ? Carbon::parse($data['happened_at'])->utc() : now()->utc();
        if ($at->gt(now()->addMinutes(5))) {
            throw ValidationException::withMessages(['happened_at' => 'This time is still to come.']);
        }
        $new = DB::table(self::TABLE)->insertOrIgnore([
            'sales_order_id' => $order->id, 'integration_id' => $integration->id, 'number' => $data['delivery_number'], 'status' => $data['status'], 'delivery_order' => $do,
            'driver' => $data['driver'] ?? null, 'vehicle' => $data['vehicle'] ?? null, 'received_by' => $data['received_by'] ?? null, 'note' => $data['note'] ?? null,
            'happened_at' => $at->toDateTimeString(), 'created_at' => now(),
        ]);
        $now = $this->of([$order->id])->get($order->id)->firstWhere('number', $data['delivery_number']);
        if ($new && $now['status'] === $data['status'] && in_array($data['status'], ['DELIVERED', 'FAILED'], true)) {
            $ok = $data['status'] === 'DELIVERED';
            rescue(fn () => NotificationDispatcher::toUser($order->responsible_id ?: $order->created_by, 'request', $ok ? 'success' : 'warning',
                $ok ? "{$order->number}: sampai di pelanggan" : "{$order->number}: pengiriman gagal",
                implode(' · ', array_filter([$data['delivery_number'], $ok && $now['received_by'] ? "diterima {$now['received_by']}" : null, $data['note'] ?? null])), "/sales-orders/{$order->id}"), null, false);
        }

        return $now;
    }

    /** @return Collection<int, Collection<int, array<string, mixed>>> order id => its deliveries, the latest moved first, each with its steps (newest first) */
    public function of(array $orderIds): Collection
    {
        if (! self::ready() || $orderIds === []) {
            return collect();
        }
        $iso = fn (string $t) => Carbon::parse($t)->toIso8601String();

        return DB::table(self::TABLE)->whereIn('sales_order_id', $orderIds)->orderByDesc('happened_at')->orderByDesc('id')->get()
            ->groupBy('sales_order_id')->map(fn (Collection $rows) => $rows->groupBy('number')->map(function (Collection $steps, $number) use ($iso) {
                $last = fn (string $k) => $steps->first(fn ($s) => $s->{$k} !== null)?->{$k}; // a step need not repeat what an earlier one said

                return ['number' => (string) $number, 'status' => $steps[0]->status, 'at' => $iso($steps[0]->happened_at), 'delivery_order' => $last('delivery_order'),
                    'driver' => $last('driver'), 'vehicle' => $last('vehicle'), 'received_by' => $last('received_by'),
                    'steps' => $steps->map(fn ($s) => ['id' => $s->id, 'status' => $s->status, 'at' => $iso($s->happened_at), 'note' => $s->note])->values()->all()];
            })->values());
    }

    private function deliveryOrders(int $orderId): Collection
    {
        return DB::table('warehouse_gate_links as g')->join('item_request_fulfillments as f', 'f.item_request_id', '=', 'g.item_request_id')
            ->where(['g.owner_type' => SalesOrderService::OWNER, 'g.owner_id' => $orderId])->whereNotNull('f.no_npbg')->pluck('f.no_npbg');
    }
}
