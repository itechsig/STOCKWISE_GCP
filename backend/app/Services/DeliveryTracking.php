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

    /** other words for them, as delivery systems write them (compared without case, spaces and signs); RECEIVED is left out: the DMS says it of an order it took in */
    private const WORDS = [
        'ACCEPTED' => ['NEW', 'CREATED', 'OPEN', 'PENDING', 'REQUESTED', 'CONFIRMED', 'APPROVED', 'SCHEDULED', 'PLANNED', 'WAITING', 'BARU', 'MENUNGGU', 'DISETUJUI', 'DIJADWALKAN', 'TERJADWAL'],
        'ASSIGNED' => ['DRIVER_ASSIGNED', 'DITUGASKAN', 'DRIVER_DITUGASKAN'],
        'PICKED_UP' => ['PICKUP', 'PICKED', 'LOADED', 'LOADING', 'DIAMBIL', 'DIMUAT', 'SUDAH_DIAMBIL'],
        'ON_THE_WAY' => ['IN_TRANSIT', 'TRANSIT', 'OTW', 'ON_DELIVERY', 'OUT_FOR_DELIVERY', 'DELIVERING', 'DEPARTED', 'DIKIRIM', 'SEDANG_DIKIRIM', 'DALAM_PERJALANAN', 'DALAM_PENGIRIMAN'],
        'ARRIVED' => ['ARRIVED_AT_DESTINATION', 'TIBA', 'SAMPAI', 'TIBA_DI_TUJUAN', 'SAMPAI_TUJUAN'],
        'DELIVERED' => ['COMPLETED', 'COMPLETE', 'DONE', 'FINISHED', 'SUCCESS', 'SELESAI', 'TERKIRIM'],
        'FAILED' => ['UNDELIVERED', 'DELIVERY_FAILED', 'RETURNED', 'REJECTED', 'GAGAL', 'GAGAL_KIRIM', 'DITOLAK', 'DIKEMBALIKAN'],
        'CANCELLED' => ['CANCELED', 'CANCEL', 'VOID', 'BATAL', 'DIBATALKAN'],
    ];

    /** Which step a word of the DMS stands for; null when it is not known. */
    public static function step(string $word): ?string
    {
        $w = trim((string) preg_replace('/[^A-Z0-9]+/', '_', mb_strtoupper($word)), '_');
        if (in_array($w, self::STATUSES, true)) {
            return $w;
        }
        foreach (self::WORDS as $status => $words) {
            if (in_array($w, $words, true)) {
                return $status;
            }
        }

        return null;
    }

    private static function labelReady(): bool
    {
        return SchemaCache::hasColumn(self::TABLE, 'label');
    }

    /**
     * A delivery as it was read from the DMS. Unlike a reported step it is the state of now, read again and again: only
     * what is new is kept. A delivery that is not of one of our orders is not ours to show.
     *
     * @return bool false = nothing new
     */
    public function pulled(Integration $integration, array $r): bool
    {
        $r = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $r);
        if (! self::ready()) {
            throw ValidationException::withMessages(['status' => 'Deliveries cannot be kept on this server yet.']);
        }
        $order = isset($r['order_number']) ? SalesOrder::where('number', $r['order_number'])->first() : null;
        if (! $order || ! in_array($order->status, ['CONFIRMED', 'DONE'], true) || in_array($order->delivery_method, ['PICKUP', 'COURIER'], true)) {
            return false;
        }
        $status = self::step((string) ($r['status'] ?? ''));
        if (! $status) {
            throw ValidationException::withMessages(['status' => 'The status "'.($r['status'] ?? '').'" is not known here. Translate it in the mapping (Translate codes) to one of: '.implode(', ', self::STATUSES).'.']);
        }
        $cut = fn (string $k, int $max) => isset($r[$k]) ? mb_substr((string) $r[$k], 0, $max) : null;
        $number = $cut('delivery_number', 80) ?? $order->number;
        $data = ['order_number' => $order->number, 'delivery_number' => $number, 'status' => $status,
            'status_label' => $cut('status_label', 80) ?? (mb_strtoupper((string) $r['status']) === $status ? null : $cut('status', 80)),
            'delivery_order' => ($do = $cut('delivery_order', 60)) && $this->deliveryOrders($order->id)->contains($do) ? $do : null,
            'driver' => $cut('driver', 120), 'vehicle' => $cut('vehicle', 60), 'received_by' => $cut('received_by', 150), 'note' => $cut('note', 500)];
        $now = $this->of([$order->id])->get($order->id)?->firstWhere('number', $number);
        $at = isset($r['happened_at']) ? min(Carbon::parse($r['happened_at'])->utc(), now()->utc()) : now()->utc();
        if ($now) {
            $same = $now['status'] === $status && (! self::labelReady() || $data['status_label'] === null || $data['status_label'] === $now['label'])
                && collect(['delivery_order', 'driver', 'vehicle', 'received_by'])->every(fn ($k) => $data[$k] === null || $data[$k] === $now[$k])
                && ($data['note'] === null || $data['note'] === $now['steps'][0]['note']);
            if ($same) {
                return false;
            }
            // it is how things are now, whatever time the DMS gives it: it comes after what is known
            if ($at->lte(Carbon::parse($now['at']))) {
                $at = now()->utc();
            }
        }
        $this->record($integration, $data + ['happened_at' => $at->toIso8601String()]);

        return true;
    }

    /** Until migration 2026_12_26_100000 has run nothing is received or shown. */
    public static function ready(): bool
    {
        return SchemaCache::hasTable(self::TABLE);
    }

    /**
     * One step of a delivery. The same step sent again (same time) changes nothing.
     *
     * @param  array{order_number:string, delivery_number:string, status:string, status_label?:?string, happened_at?:?string, delivery_order?:?string, driver?:?string, vehicle?:?string, received_by?:?string, note?:?string}  $data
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
        ] + (self::labelReady() ? ['label' => $data['status_label'] ?? null] : []));
        $now = $this->of([$order->id])->get($order->id)->firstWhere('number', $data['delivery_number']);
        if ($new && $now['status'] === $data['status'] && in_array($data['status'], ['DELIVERED', 'FAILED'], true)) {
            $ok = $data['status'] === 'DELIVERED';
            rescue(fn () => NotificationDispatcher::toUser($order->responsible_id ?: $order->created_by, 'request', $ok ? 'success' : 'warning',
                $ok ? "{$order->number}: sampai di pelanggan" : "{$order->number}: pengiriman gagal",
                implode(' · ', array_filter([$data['delivery_number'], $ok && $now['received_by'] ? "diterima {$now['received_by']}" : null, $data['note'] ?? null])), "/sales-orders/{$order->id}"), null, false);
        }

        return $now;
    }

    /** @return Collection<int, Collection<int, array<string, mixed>>> order id => its deliveries, the latest moved first (one only taken in, then a cancelled one, last), each with its steps (newest first) */
    public function of(array $orderIds): Collection
    {
        if (! self::ready() || $orderIds === []) {
            return collect();
        }
        $iso = fn (string $t) => Carbon::parse($t)->toIso8601String();

        return DB::table(self::TABLE)->whereIn('sales_order_id', $orderIds)->orderByDesc('happened_at')->orderByDesc('id')->get()
            ->groupBy('sales_order_id')->map(fn (Collection $rows) => $rows->groupBy('number')->map(function (Collection $steps, $number) use ($iso) {
                $last = fn (string $k) => $steps->first(fn ($s) => $s->{$k} !== null)?->{$k}; // a step need not repeat what an earlier one said

                return ['number' => (string) $number, 'status' => $steps[0]->status, 'label' => $steps[0]->label ?? null, 'at' => $iso($steps[0]->happened_at), 'delivery_order' => $last('delivery_order'),
                    'driver' => $last('driver'), 'vehicle' => $last('vehicle'), 'received_by' => $last('received_by'),
                    'steps' => $steps->map(fn ($s) => ['id' => $s->id, 'status' => $s->status, 'label' => $s->label ?? null, 'at' => $iso($s->happened_at), 'note' => $s->note])->values()->all()];
            // the DMS gives an order it took in and the trip made for it as two: the trip says more, a cancelled one the least
            })->sortBy(fn (array $d) => ['ACCEPTED' => 1, 'CANCELLED' => 2][$d['status']] ?? 0)->values());
    }

    private function deliveryOrders(int $orderId): Collection
    {
        return DB::table('warehouse_gate_links as g')->join('item_request_fulfillments as f', 'f.item_request_id', '=', 'g.item_request_id')
            ->where(['g.owner_type' => SalesOrderService::OWNER, 'g.owner_id' => $orderId])->whereNotNull('f.no_npbg')->pluck('f.no_npbg');
    }
}
