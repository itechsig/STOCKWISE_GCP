<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemRequest;
use App\Models\ItemRequestFulfillment;
use App\Models\ItemRequestLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SalesQuotation;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Mrp\ApprovesOrders;
use App\Services\Mrp\MrpQty;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Tracking\TrackingPhotoService;
use App\Support\SalesRows;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sales Order.
 *
 *   DRAFT      editable
 *   WAITING    sent to approval: the Direktur only (ApprovesOrders)
 *   CONFIRMED  approved: the goods are asked from the warehouse with an Item Request (customer and "Penjualan" filled in
 *              for its Delivery Order), which admin gudang verifies and the Manager, then the Direktur approve; the stock leaves at the Delivery Order handover, in part or in full
 *   DONE       everything was shipped and received by the customer, or closed with a reason
 *   CANCELLED  before anything was handed over
 *
 * The order itself never moves stock.
 */
class SalesOrderService
{
    use ApprovesOrders { decide as private approvalDecide; }

    public const OWNER = 'SO';

    /** how the goods reach the customer: the warehouse goes by it at the handover */
    public const DELIVERY_METHODS = ['DELIVERY' => 'Dikirim oleh kita', 'PICKUP' => 'Diambil sendiri oleh pelanggan', 'COURIER' => 'Dikirim lewat paket / ekspedisi'];

    /** Until migration 2026_11_27_140000 has run, an order has no delivery method. */
    public static function deliveryMethodReady(): bool
    {
        return SchemaCache::hasColumn('sales_orders', 'delivery_method');
    }

    /** Until migration 2026_12_23_100000 has run, an order has no billing address, PIC or Terms & Condition. */
    public static function billingReady(): bool
    {
        return SchemaCache::hasColumn('sales_orders', 'billing_address');
    }

    /** "Dikirim lewat paket / ekspedisi (JNE)" */
    public static function deliveryText(?string $method, ?string $note): ?string
    {
        if (! $method) {
            return null;
        }

        return (self::DELIVERY_METHODS[$method] ?? $method).($note ? " ({$note})" : '');
    }

    public function __construct(private readonly DocumentNumberService $numbers, private readonly UomConverter $uom, private readonly WarehouseGate $gate, private readonly SalesPrices $prices) {}

    /**
     * The Manager / Direktur decides. Approved by the Direktur (CONFIRMED): its goods are asked from the warehouse at
     * once with an Item Request (decided by the user 2026-11-27), no button to press. When nothing can be asked (only
     * services), the order stays confirmed and says why in its activity.
     */
    public function decide(Model $order, User $user, bool $approve, ?string $note): Model
    {
        $before = $order->status;
        $order = $this->approvalDecide($order, $user, $approve, $note);
        if ($before !== 'CONFIRMED' && $order->status === 'CONFIRMED') {
            try {
                $this->requestGoods($order, $user);
            } catch (ValidationException $e) {
                $this->logStep($order, 'REQUEST_SKIPPED', $user, null, null, (string) collect($e->errors())->flatten()->first());
            }
        }

        return $order->refresh();
    }

    /** Until the migration has run every line is an item of the master. */
    public static function freeLinesReady(): bool
    {
        return SchemaCache::hasColumn('sales_order_lines', 'item_request_line_id');
    }

    /** the warehouse of each line is kept (its migration ran) */
    public static function warehouseReady(): bool
    {
        return SchemaCache::hasColumn('sales_order_lines', 'warehouse_id');
    }

    /** where an item is picked up from, unless the order says otherwise: its warehouse in the Product Master */
    private static function usualWarehouse(?Item $item): array
    {
        return self::warehouseReady() ? ['warehouse_id' => $item && $item->product_kind !== 'JASA' ? $item->default_warehouse_id : null] : [];
    }

    /** The warehouse an order takes an item from. */
    public static function pickupWarehouse(int $orderId, int $itemId): ?int
    {
        return self::warehouseReady() ? SalesOrderLine::where(['sales_order_id' => $orderId, 'item_id' => $itemId])->whereNotNull('warehouse_id')->orderBy('sort')->value('warehouse_id') : null;
    }

    /**
     * Admin gudang matched an item typed freely in a Sales Order to the master, in the Item Request asking for it: the
     * Sales Order line follows (its delivery is then counted on that item).
     */
    public static function matched(ItemRequestLine $line, Item $item): void
    {
        if (! self::freeLinesReady()) {
            return;
        }
        $so = SalesOrderLine::where('item_request_line_id', $line->id)->whereNull('item_id')->first();
        if (! $so) {
            return;
        }
        $base = MrpQty::floor2((string) $line->qty);
        $so->update(['item_id' => $item->id, 'item_code' => $item->code, 'base_qty' => $base, 'base_unit' => $item->unit?->code,
            'unit_ratio' => MrpQty::cmp((string) $so->qty, '0') > 0 ? bcdiv($base, MrpQty::dec($so->qty), 6) : '1'] + self::usualWarehouse($item));
    }

    public static function approvalReady(): bool
    {
        return SalesOrder::ready();
    }

    public static function approvalModule(): string
    {
        return 'so';
    }

    /** The Direktur alone approves an order; the Manager approves the goods, with its Item Request. */
    public static function stageOf(Model $order): ?string
    {
        return $order->status === 'WAITING' ? 'DIREKTUR' : null;
    }

    /**
     * Until migration 2026_12_16_110000 has run, an order is only made from a quotation. Then it stands on its own: a
     * customer, one of its addresses and the items, each priced from Sales Information.
     */
    public static function standalone(): bool
    {
        return SchemaCache::hasColumn('sales_orders', 'price_from_si');
    }

    // ------------------------------------------------------------------ draft

    /** $fromSi: priced from Sales Information, a price given is not used. False: the orders of before, priced by hand. */
    public function create(User $user, array $data, bool $fromSi = false): SalesOrder
    {
        [$head, $lines] = $this->values($data, $fromSi);
        $aliases = ItemAlias::fromLines($data['lines'] ?? []);

        return DB::transaction(function () use ($user, $head, $lines, $fromSi, $aliases) {
            $order = SalesOrder::create($head + ($fromSi ? ['price_from_si' => true] : []) + ['number' => $this->numbers->nextShort('SO'), 'status' => 'DRAFT', 'created_by' => $user->id, 'responsible_id' => $user->id]);
            $order->rows()->createMany($lines);
            $aliases($user->id, $order->number);
            $this->logStep($order, 'CREATED', $user, null, 'DRAFT', null);

            return $order->refresh();
        });
    }

    public function update(SalesOrder $order, User $user, array $data): SalesOrder
    {
        [$head, $lines] = $this->values($data, (bool) $order->price_from_si);
        $aliases = ItemAlias::fromLines($data['lines'] ?? []);

        return DB::transaction(function () use ($order, $user, $head, $lines, $aliases) {
            $order = $this->locked($order, ['DRAFT'], 'Hanya SO draft yang bisa diubah.');
            $before = $order->total;
            $order->update($head);
            $old = $order->rows()->get();
            $order->rows()->delete();
            $order->rows()->createMany($lines);
            $aliases($user->id, $order->number);
            $said = array_filter([(float) $before !== (float) $order->total ? 'Total '.$this->rp($before).' → '.$this->rp($order->total) : null, SalesRows::changes($old, $order->rows()->get())]);
            $this->logStep($order, 'UPDATED', $user, null, null, $this->text(implode(' · ', $said), 500));

            return $order->refresh();
        });
    }

    /** Draft → sent to approval. */
    public function submit(SalesOrder $order, User $user, ?string $note): SalesOrder
    {
        return DB::transaction(function () use ($order, $user, $note) {
            $order = $this->locked($order, ['DRAFT'], 'SO ini sudah diajukan.');
            if ($order->lines()->count() === 0) {
                throw ValidationException::withMessages(['lines' => 'SO belum punya barang yang masuk total.']);
            }
            if ($order->price_from_si) {
                $this->priceMissing($order);
            }
            $this->submitToApproval($order, $user, $this->text($note, 500));

            return $order->refresh();
        });
    }

    /**
     * Lines saved before their price was in Sales Information take it now (the quotation made for them was accepted
     * since); one still without a price stops the order: it needs a quotation first.
     */
    private function priceMissing(SalesOrder $order): void
    {
        $open = $order->rows()->with('item')->whereNull('sales_information_id')->get()->reject(fn ($l) => SalesRows::isText($l));
        if ($open->isEmpty()) {
            return;
        }
        $prices = $this->prices->forCustomer((int) $order->customer_id);
        $none = [];
        foreach ($open as $l) {
            if ($hit = $this->prices->price($prices, $l->item, $l->description, $l->unit)) {
                $l->update($hit + ['line_total' => $this->lineTotal($l->qty, $hit['price'], $hit['discount_pct'])]);
            } elseif (SalesRows::isCounted($l)) { // an optional item not selected may wait for its price
                $none[] = $l->item_code ? "{$l->item_code} {$l->description}" : (string) $l->description;
            }
        }
        if ($none) {
            throw ValidationException::withMessages(['lines' => 'Belum ada harga di Sales Information untuk '.implode(', ', $none).'. Buat Sales Quotation dulu; setelah disetujui Direktur dan customer, harganya terisi otomatis.']);
        }
        $subtotal = $order->lines()->get()->reduce(fn ($sum, $l) => bcadd($sum, MrpQty::dec($l->line_total), 2), '0');
        $order->update($this->totals($subtotal, (float) $order->ppn_rate));
    }

    private function lineTotal(mixed $qty, string $price, string $disc): string
    {
        return UomConverter::roundDec(bcmul(bcmul(MrpQty::dec($qty), MrpQty::dec($price), 8), bcdiv(bcsub('100', MrpQty::dec($disc), 4), '100', 8), 8), 2);
    }

    /** @return array{subtotal:string, ppn_amount:string, total:string} */
    private function totals(string $subtotal, float $ppn): array
    {
        $tax = UomConverter::roundDec(bcdiv(bcmul($subtotal, (string) $ppn, 8), '100', 8), 2);

        return ['subtotal' => $subtotal, 'ppn_amount' => $tax, 'total' => bcadd($subtotal, $tax, 2)];
    }

    // ------------------------------------------------------------------ after the approval

    /**
     * Ask the warehouse for what is still to be shipped: one Item Request (verification → approvals → Delivery Order),
     * and no other while it runs. Afterwards only what it did not ship (rejected, given less, closed) can be asked again.
     */
    public function requestGoods(SalesOrder $order, User $user): ItemRequest
    {
        return DB::transaction(function () use ($order, $user) {
            $order = $this->locked($order, ['CONFIRMED'], 'Barang diminta setelah SO disetujui dan sebelum selesai.');
            $this->notUnderReview($order);
            if ($running = $this->running($order)) {
                throw ValidationException::withMessages(['status' => 'Barang SO ini sudah diminta lewat '.implode(', ', array_column($running, 'number')).' dan masih diproses. Tidak bisa dikirim dua kali.']);
            }
            $shipped = $this->gate->issued(self::OWNER, $order->id);
            $lines = [];
            $free = [];
            foreach ($order->lines()->with('item:id,product_kind')->get() as $l) {
                if ($l->non_stock) { // a text line of the quotation (service, description): no stock
                    continue;
                }
                if (! $l->item_id) { // typed freely: admin gudang matches it to the master when verifying
                    $free[$l->id] = ['deskripsi_barang' => (string) $l->description, 'qty' => MrpQty::show($l->qty), 'satuan' => $l->unit, 'note' => $l->note];
                } elseif ($l->item?->product_kind !== 'JASA') { // a service leaves no stock
                    $lines[(int) $l->item_id] = MrpQty::add($lines[(int) $l->item_id] ?? '0', $l->base_qty); // an item may be on several lines
                }
            }
            foreach ($lines as $itemId => $need) {
                $lines[$itemId] = MrpQty::max('0', MrpQty::sub($need, $shipped[$itemId] ?? '0', 2));
            }
            $how = self::deliveryMethodReady() ? self::deliveryText($order->delivery_method, $order->delivery_note) : null;
            $made = $this->gate->requestItems(self::OWNER, $order->id, $user, $order->responsible, $lines, "Sales Order {$order->number} · {$order->customer_name}".($order->customer_po ? " · PO {$order->customer_po}" : '').($how ? " · Pengiriman: {$how}" : ''),
                $free, fn (array $made) => collect($made)->each(fn ($lineId, $soLine) => SalesOrderLine::whereKey($soLine)->update(['item_request_line_id' => $lineId])));
            // its Delivery Order is a sale to this customer, unless the warehouse changes it
            $made->update(['npbg_tipe' => 'Penjualan', 'npbg_pelanggan' => mb_substr($order->customer_name, 0, 200), 'needed_date' => $order->delivery_date]);
            $this->logStep($order, 'REQUESTED', $user, null, null, "Item Request {$made->number}");

            return $made;
        });
    }

    /** Delivered in full, or closed with what was delivered (a reason is needed then). */
    public function close(SalesOrder $order, User $user, ?string $reason): SalesOrder
    {
        return DB::transaction(function () use ($order, $user, $reason) {
            $order = $this->locked($order, ['CONFIRMED'], 'Hanya SO yang sudah disetujui yang bisa diselesaikan.');
            $this->notUnderReview($order);
            $reason = $this->text($reason, 255);
            if ($reason === null && ! in_array($this->delivery($order)['state'], ['FULL', 'DELIVERED'], true)) {
                throw ValidationException::withMessages(['reason' => 'Belum semua barang terkirim. Isi alasannya untuk menutup SO.']);
            }
            if ($reason === null && self::deliveredReady() && array_filter($this->shipments($order), fn ($s) => $s['delivered'] === null)) {
                throw ValidationException::withMessages(['reason' => 'Belum semua pengiriman diterima pelanggan. Catat penerimaannya (Delivered), atau isi alasan untuk menutup SO.']);
            }
            $order->update(['status' => 'DONE', 'done_at' => now(), 'done_by' => $user->id, 'close_reason' => $reason]);
            $this->logStep($order, 'CLOSED', $user, 'CONFIRMED', 'DONE', $reason);

            return $order->refresh();
        });
    }

    public function cancel(SalesOrder $order, User $user, ?string $reason): SalesOrder
    {
        return DB::transaction(function () use ($order, $user, $reason) {
            $order = $this->locked($order, ['DRAFT', 'WAITING', 'CONFIRMED'], 'SO ini sudah selesai atau dibatalkan.');
            $reason = $this->text($reason, 255);
            if ($order->status !== 'DRAFT' && $reason === null) {
                throw ValidationException::withMessages(['reason' => 'Isi alasan pembatalan.']);
            }
            if (array_filter($this->gate->requested(self::OWNER, $order->id), fn ($q) => MrpQty::cmp($q, '0') > 0)) {
                throw ValidationException::withMessages(['status' => 'Barangnya sudah diminta ke gudang. Batalkan Item Request-nya dulu, atau tutup SO ini.']);
            }
            $from = $order->status;
            $order->update(['status' => 'CANCELLED', 'approval_stage' => null, 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            $this->logStep($order, 'CANCELLED', $user, $from, 'CANCELLED', $reason);

            return $order->refresh();
        });
    }

    /** Until the migration has run a shipment is only shipped. */
    public static function deliveredReady(): bool
    {
        return SchemaCache::hasColumn('item_request_fulfillments', 'delivered_on');
    }

    /**
     * What left the warehouse for this order, oldest first.
     *
     * @return list<array{id:int, no:?string, shipped_at:?string, taken_by:?string, note:?string, delivered:?array}>
     */
    public function shipments(SalesOrder $order): array
    {
        $requests = array_column($this->gate->requests(self::OWNER, $order->id), 'id');
        if ($requests === []) {
            return [];
        }
        $iso = fn ($t) => $t?->copy()->timezone(config('app.timezone'))->toIso8601String();

        $rows = ItemRequestFulfillment::whereIn('item_request_id', $requests)->where('status', 'DISERAHKAN')->orderBy('id')->get();
        $ready = ItemRequestFulfillmentService::readyMany($rows);

        return $rows->map(fn ($f) => [
            'id' => $f->id, 'no' => $f->no_npbg, 'shipped_at' => $iso($f->handed_at), 'taken_by' => $f->received_by_name, 'note' => $f->note, 'ready' => $ready[$f->id] ?? null,
            'delivered' => self::deliveredReady() && $f->delivered_on ? ['on' => $f->delivered_on->toDateString(), 'to' => $f->delivered_to, 'note' => $f->delivered_note,
                'by' => User::whereKey($f->delivered_by)->value('name'), 'at' => $iso($f->delivered_recorded_at)] : null,
        ])->all();
    }

    /** @return list<array{id:int, no:?string, at:string, by:?string, photo:bool}> made ready by the warehouse, not picked up yet */
    public function readyGoods(SalesOrder $order): array
    {
        $requests = array_column($this->gate->requests(self::OWNER, $order->id), 'id');
        $rows = $requests === [] ? collect() : ItemRequestFulfillment::whereIn('item_request_id', $requests)->where('status', 'SIAP')->orderBy('id')->get();
        $ready = ItemRequestFulfillmentService::readyMany($rows);

        return $rows->map(fn ($f) => ['id' => $f->id, 'no' => $f->no_npbg] + ($ready[$f->id] ?? ['at' => $f->updated_at->toIso8601String(), 'by' => null, 'photo' => false]))->values()->all();
    }

    /** The customer received a shipment: who, when, and the photo of the signed delivery note. Said once. */
    public function received(SalesOrder $order, int $fulfillmentId, User $user, array $data): SalesOrder
    {
        abort_unless(self::deliveredReady(), 503, 'Migrasi pengiriman (Delivered) belum dijalankan.');

        return DB::transaction(function () use ($order, $fulfillmentId, $user, $data) {
            $order = $this->locked($order, ['CONFIRMED'], 'Hanya SO yang masih berjalan yang bisa dicatat penerimaannya.');
            $f = ItemRequestFulfillment::lockForUpdate()->find($fulfillmentId);
            if (! $f || ! in_array($f->item_request_id, array_column($this->gate->requests(self::OWNER, $order->id), 'id'), true)) {
                abort(404);
            }
            if ($f->status !== 'DISERAHKAN') {
                throw ValidationException::withMessages(['status' => 'Barang ini belum dikirim dari gudang.']);
            }
            if ($f->delivered_on) {
                throw ValidationException::withMessages(['status' => 'Pengiriman ini sudah dicatat diterima.']);
            }
            $on = Carbon::parse($data['delivered_on'])->toDateString();
            if ($on > now()->timezone('Asia/Jakarta')->toDateString() || ($f->handed_at && $on < $f->handed_at->copy()->timezone('Asia/Jakarta')->toDateString())) {
                throw ValidationException::withMessages(['delivered_on' => 'Tanggal diterima harus antara tanggal kirim dan hari ini.']);
            }
            app(TrackingPhotoService::class)->putDataUrl(ItemRequestFulfillmentService::PHOTO_ENTITY, $f->id, 'delivered', $data['photo'], 'bukti-diterima', $user->id);
            $f->update(['delivered_on' => $on, 'delivered_to' => mb_substr(trim($data['delivered_to']), 0, 150), 'delivered_note' => $this->text($data['note'] ?? null, 255),
                'delivered_by' => $user->id, 'delivered_recorded_at' => now()]);
            $this->logStep($order, 'DELIVERED', $user, null, null, "{$f->no_npbg} diterima {$f->delivered_to}");
            if ((int) $order->responsible_id !== (int) $user->id) {
                NotificationDispatcher::toUser($order->responsible_id, 'request', 'success', "{$order->number}: barang diterima pelanggan", "{$f->no_npbg} diterima {$f->delivered_to}.", "/sales-orders/{$order->id}");
            }

            return $order->refresh();
        });
    }

    /**
     * How much was asked from and handed over by the warehouse, per item (Base UOM).
     *
     * @return array{state:string, requested:array<int, string>, issued:array<int, string>, open:bool}
     */
    public function delivery(SalesOrder $order): array
    {
        $asked = $this->gate->requested(self::OWNER, $order->id);
        $issued = $this->gate->issued(self::OWNER, $order->id);
        // a line typed freely and not matched yet is not shipped yet
        $goods = $order->lines()->with('item:id,product_kind')->get()->filter(fn ($l) => ! $l->non_stock && (! $l->item_id || $l->item?->product_kind !== 'JASA'));
        $need = []; // per item: it may be on several lines
        foreach ($goods as $l) {
            $need[(int) $l->item_id] = MrpQty::add($need[(int) $l->item_id] ?? '0', $l->base_qty);
        }
        $full = $goods->every(fn ($l) => $l->item_id && MrpQty::cmp($issued[(int) $l->item_id] ?? '0', $need[(int) $l->item_id]) >= 0);
        $some = $goods->contains(fn ($l) => MrpQty::cmp($issued[(int) $l->item_id] ?? '0', '0') > 0);

        // everything shipped and received by the customer
        $shipments = $this->shipments($order);
        $arrived = self::deliveredReady() && $shipments !== [] && ! array_filter($shipments, fn ($s) => $s['delivered'] === null);

        return ['state' => $full ? ($arrived ? 'DELIVERED' : 'FULL') : ($some ? 'PARTIAL' : 'NONE'), 'requested' => $asked, 'issued' => $issued,
            // may be asked (again): nothing runs, and something was not shipped
            'open' => $this->running($order) === [] && ! $full];
    }

    /** @return list<array{id:int, number:string, status:string}> its Item Requests still in the warehouse's hands */
    private function running(SalesOrder $order): array
    {
        return array_values(array_filter($this->gate->requests(self::OWNER, $order->id), fn ($r) => ! in_array($r['status'], ['SELESAI', 'DITOLAK', 'DIBATALKAN'], true)));
    }

    // ------------------------------------------------------------------ from a Sales Quotation

    /** Since migration 2026_11_28_100000 there are quotations (an order without one is legacy, or stands on its own: standalone). */
    public static function fromQuotationsOnly(): bool
    {
        return SalesQuotation::ready();
    }

    /**
     * The one Sales Order of a confirmed quotation: its lines, prices and terms copied from the approved version
     * (Sales types nothing here, so nothing differs from what the Direktur approved). Already approved, so it goes
     * to the warehouse at once (its Item Request has the usual approvals).
     */
    public function fromQuotation(SalesQuotation $q, User $user, ?string $deliveryDate = null): SalesOrder
    {
        return DB::transaction(function () use ($q, $user, $deliveryDate) {
            $order = SalesOrder::create($this->headFrom($q) + [
                'number' => $this->numbers->nextShort('SO'), 'status' => 'CONFIRMED', 'order_date' => now()->timezone('Asia/Jakarta')->toDateString(),
                'delivery_date' => $deliveryDate, 'responsible_id' => $q->responsible_id ?: $user->id, 'created_by' => $user->id,
                'submitted_at' => $q->submitted_at, 'submitted_by' => $q->submitted_by, 'approved_director_at' => $q->approved_at, 'approved_director_by' => $q->approved_by,
                'confirmed_at' => now(), 'confirmed_by' => $user->id, 'sales_quotation_id' => $q->id,
            ]);
            $order->rows()->createMany($this->linesFrom($q));
            $this->logStep($order, 'CREATED_FROM_SQ', $user, null, 'CONFIRMED', "{$q->label()} · PO {$q->po_number}");
            $this->askWarehouse($order, $user);

            return $order->refresh();
        });
    }

    /**
     * A later approved revision of its quotation, applied on purpose (never silently): the lines and terms follow
     * the new version. Not while the warehouse works on an Item Request of it, and never below what was shipped.
     */
    public function applyQuotation(SalesOrder $order, SalesQuotation $q, User $user): SalesOrder
    {
        return DB::transaction(function () use ($order, $q, $user) {
            $order = $this->locked($order, ['CONFIRMED'], 'Revisi quotation hanya diterapkan ke SO yang masih berjalan.');
            if ($running = $this->running($order)) {
                throw ValidationException::withMessages(['status' => 'Gudang masih memproses '.implode(', ', array_column($running, 'number')).'. Selesaikan atau batalkan Item Request-nya dulu, lalu terapkan revisi.']);
            }
            $issued = $this->gate->issued(self::OWNER, $order->id);
            $next = [];
            foreach ($q->lines()->whereNotNull('item_id')->get() as $l) {
                $next[(int) $l->item_id] = MrpQty::add($next[(int) $l->item_id] ?? '0', $l->base_qty);
            }
            foreach ($issued as $itemId => $qty) {
                if (MrpQty::cmp($qty, '0') > 0 && MrpQty::cmp($next[$itemId] ?? '0', $qty) < 0) {
                    $code = Item::whereKey($itemId)->value('code');
                    throw ValidationException::withMessages(['lines' => "{$code} sudah dikirim ".MrpQty::show($qty).'; revisi tidak boleh kurang dari yang sudah dikirim.']);
                }
            }
            $was = SalesQuotation::find($order->quotation_version_id ?: $order->sales_quotation_id);
            $order->update($this->headFrom($q) + ['review_required' => false, 'review_note' => null]);
            $order->rows()->delete();
            $order->rows()->createMany($this->linesFrom($q));
            $this->logStep($order, 'REVISION_APPLIED', $user, null, null, ($was ? $was->label().' → ' : '').$q->label());
            $this->askWarehouse($order, $user);

            return $order->refresh();
        });
    }

    /** What the warehouse may not go on with: an order whose quotation is being revised. */
    public static function assertNotUnderReview(ItemRequest $request): void
    {
        if (! SalesQuotation::ready()) {
            return;
        }
        $order = DB::table('warehouse_gate_links as g')->join('sales_orders as o', 'o.id', '=', 'g.owner_id')
            ->where(['g.owner_type' => self::OWNER, 'g.item_request_id' => $request->id, 'o.review_required' => true])->first(['o.number']);
        if ($order) {
            throw ValidationException::withMessages(['status' => "Sales Order {$order->number} sedang ditinjau karena quotation-nya direvisi. Tunggu Sales menerapkan revisinya."]);
        }
    }

    private function notUnderReview(SalesOrder $order): void
    {
        if (self::fromQuotationsOnly() && $order->review_required) {
            throw ValidationException::withMessages(['status' => 'SO ini sedang ditinjau: '.($order->review_note ?? 'quotation-nya direvisi').'.']);
        }
    }

    /** the goods asked at once; when nothing can be asked (only services) it says why in its activity */
    private function askWarehouse(SalesOrder $order, User $user): void
    {
        if (! $this->delivery($order)['open']) {
            return;
        }
        try {
            $this->requestGoods($order, $user);
        } catch (ValidationException $e) {
            $this->logStep($order, 'REQUEST_SKIPPED', $user, null, null, (string) collect($e->errors())->flatten()->first());
        }
    }

    /** @return array<string, mixed> */
    private function headFrom(SalesQuotation $q): array
    {
        return [
            'customer_id' => $q->customer_id, 'customer_name' => $q->customer_name, 'customer_po' => $q->po_number, 'delivery_address' => $q->delivery_address,
            'payment_terms' => $q->payment_terms, 'ppn_rate' => $q->ppn_rate, 'notes' => $q->notes, 'subtotal' => $q->subtotal, 'ppn_amount' => $q->ppn_amount, 'total' => $q->total,
            'quotation_version_id' => $q->id,
        ] + (self::deliveryMethodReady() ? ['delivery_method' => $q->delivery_method, 'delivery_note' => $q->delivery_note] : [])
            + (self::billingReady() ? ['billing_address' => $q->billing_address, 'contact_person' => $q->contact_person, 'terms_conditions' => $q->terms_conditions] : []);
    }

    /** @return list<array<string, mixed>> */
    private function linesFrom(SalesQuotation $q): array
    {
        return $q->rows()->with('item')->get()->map(fn ($l) => self::usualWarehouse($l->item) + [
            'item_id' => $l->item_id, 'item_code' => $l->item_code, 'description' => $l->description, 'qty' => $l->qty, 'unit' => $l->unit,
            'unit_ratio' => $l->unit_ratio, 'base_qty' => $l->base_qty, 'base_unit' => $l->base_unit, 'price' => $l->price, 'discount_pct' => $l->discount_pct,
            'line_total' => $l->line_total, 'note' => $l->note, 'sort' => $l->sort, 'non_stock' => $l->line_type === 'TEXT' || SalesRows::isText($l), 'sales_quotation_line_id' => $l->id,
        ] + (SalesRows::ready() ? ['line_type' => SalesRows::isText($l) ? $l->line_type : 'ITEM', 'is_optional' => $l->is_optional, 'optional_selected' => $l->optional_selected,
            'hide_prices' => $l->hide_prices, 'hide_composition' => $l->hide_composition] : []))->all();
    }

    // ------------------------------------------------------------------ internals

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} the header and the lines, checked and calculated */
    private function values(array $data, bool $fromSi = false): array
    {
        $customer = Customer::find((int) ($data['customer_id'] ?? 0));
        if (! $customer || ! $customer->is_active) {
            throw ValidationException::withMessages(['customer_id' => 'Pilih pelanggan yang aktif.']);
        }
        $order = Carbon::parse($data['order_date'] ?? now())->toDateString();
        $delivery = ! empty($data['delivery_date']) ? Carbon::parse($data['delivery_date'])->toDateString() : null;
        if ($delivery && $delivery < $order) {
            throw ValidationException::withMessages(['delivery_date' => 'Tanggal kirim tidak boleh sebelum tanggal SO.']);
        }
        if ($fromSi && ($data['delivery_method'] ?? null) !== 'PICKUP' && $this->text($data['delivery_address'] ?? null, 255) === null) {
            throw ValidationException::withMessages(['delivery_address' => 'Pilih alamat kirim customer.']);
        }
        $prices = $fromSi ? $this->prices->forCustomer($customer->id) : null;
        $ppn = (float) ($data['ppn_rate'] ?? 0);
        if (! in_array($ppn, array_map('floatval', SalesOrder::PPN_RATES), true)) {
            throw ValidationException::withMessages(['ppn_rate' => 'PPN harus 0%, 11% atau 12%.']);
        }
        $items = Item::whereIn('id', collect($data['lines'] ?? [])->pluck('item_id')->filter())->get()->keyBy('id');
        $units = Unit::all()->keyBy('code');
        $warehouses = self::warehouseReady() ? Warehouse::where('is_active', true)->pluck('id')->flip() : collect();
        $lines = [];
        $subtotal = '0';
        // in the order typed (validation rebuilds the array field by field: a line without an item may come after)
        $given = $data['lines'] ?? [];
        ksort($given);
        $no = 0;
        $seen = [];
        foreach (array_values($given) as $i => $l) {
            if ($text = SalesRows::text($l, $i)) {
                $lines[] = $text + ['non_stock' => true];

                continue;
            }
            $no++;
            // the name comes from the Product Master (decided 2026-12-21): a line typed freely is refused; older orders
            // keep theirs (admin gudang still matches those when verifying)
            if (empty($l['item_id'])) {
                $typed = $this->text($l['description'] ?? null, 400);
                throw ValidationException::withMessages(["lines.{$i}.item_id" => 'Baris '.$no.($typed ? " ({$typed})" : '').': pilih barang dari Master Produk.']);
            }
            $item = $items->get((int) ($l['item_id'] ?? 0));
            if (! $item || ! $item->is_active) {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => 'Barang baris '.$no.' tidak ditemukan atau tidak aktif.']);
            }
            if (isset($seen[$item->id]) && ! SalesRows::ready()) {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => "{$item->code} tercantum dua kali. Gabungkan jumlahnya di satu baris."]);
            }
            $seen[$item->id] = true;
            $service = $item->product_kind === 'JASA'; // no unit in the master: the unit is a word, nothing is converted
            $base = $item->unit_id ? $units->firstWhere('id', $item->unit_id) : null;
            if (! $base && ! $service) {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => "{$item->code} belum punya satuan. Atur dulu di menu UOM."]);
            }
            $unit = $service ? null : $units->get(mb_strtoupper(trim((string) ($l['unit'] ?? ''))) ?: $base->code);
            if (! $unit && ! $service) {
                throw ValidationException::withMessages(["lines.{$i}.unit" => "Satuan {$l['unit']} tidak ada di Master UOM."]);
            }
            $item->setRelation('unit', $base);
            try {
                $ratio = $service ? '1' : $this->uom->documentRatio($item, $unit);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(["lines.{$i}.unit" => "{$item->code}: ".collect($e->errors())->flatten()->first()]);
            }
            $qty = MrpQty::positive($l['qty'] ?? null, "lines.{$i}.qty", MrpQty::SCALE, "Jumlah {$item->code}");
            $baseQty = MrpQty::mul($qty, $ratio, 8);
            if (! $service && ! MrpQty::fitsStock($baseQty)) {
                throw ValidationException::withMessages(["lines.{$i}.qty" => MrpQty::show($qty)." {$unit->code} = ".MrpQty::show($baseQty)." {$base->code}; stok dicatat dengan 2 desimal. Sesuaikan jumlahnya."]);
            }
            $unitText = $service ? (mb_strtoupper((string) ($this->text($l['unit'] ?? null, 20) ?? $prices?->get(SalesPrices::key($item->id, null))['unit'] ?? '')) ?: null) : $unit->code;
            $hit = $prices ? $this->prices->price($prices, $item, null, $unitText) : null;
            $price = trim((string) ($prices ? ($hit['price'] ?? '0') : ($l['price'] ?? '0')));
            $disc = trim((string) ($prices ? ($hit['discount_pct'] ?? '0') : ($l['discount_pct'] ?? '0'))) ?: '0';
            if (! is_numeric($price) || (float) $price < 0) {
                throw ValidationException::withMessages(["lines.{$i}.price" => "Harga {$item->code} tidak valid."]);
            }
            if (! is_numeric($disc) || (float) $disc < 0 || (float) $disc > 100) {
                throw ValidationException::withMessages(["lines.{$i}.discount_pct" => "Diskon {$item->code} harus 0–100%."]);
            }
            $price = UomConverter::roundDec($price, 2);
            $total = $this->lineTotal($qty, $price, $disc);
            $from = self::usualWarehouse($item);
            if ($from && ! $service && ! empty($l['warehouse_id'])) {
                if (! $warehouses->has((int) $l['warehouse_id'])) {
                    throw ValidationException::withMessages(["lines.{$i}.warehouse_id" => "Gudang {$item->code} tidak ditemukan atau tidak aktif."]);
                }
                $from = ['warehouse_id' => (int) $l['warehouse_id']];
            }
            $flags = SalesRows::flags($l);
            if (! ($flags['is_optional'] ?? false) || $flags['optional_selected']) {
                $subtotal = bcadd($subtotal, $total, 2);
            }
            $lines[] = $flags + $from + ($hit ? ['sales_information_id' => $hit['sales_information_id']] : []) + [
                'item_id' => $item->id, 'item_code' => $item->code, 'description' => mb_substr((string) $item->description, 0, 400),
                'qty' => $qty, 'unit' => $unitText, 'unit_ratio' => $ratio, 'base_qty' => MrpQty::floor2($baseQty), 'base_unit' => $service ? null : $base->code,
                'price' => $price, 'discount_pct' => UomConverter::roundDec($disc, 2), 'line_total' => $total, 'note' => $this->text($l['note'] ?? null, 255), 'sort' => $i,
            ];
        }

        if ($no === 0) {
            throw ValidationException::withMessages(['lines' => 'Tambahkan minimal satu barang.']);
        }

        return [[
            'customer_id' => $customer->id, 'customer_name' => $customer->name, 'customer_po' => $this->text($data['customer_po'] ?? null, 60),
            'order_date' => $order, 'delivery_date' => $delivery, 'delivery_address' => $this->text($data['delivery_address'] ?? null, 255),
            'payment_terms' => $this->text($data['payment_terms'] ?? null, 100), 'ppn_rate' => $ppn, 'notes' => $this->text($data['notes'] ?? null),
        ] + $this->totals($subtotal, $ppn) + (self::deliveryMethodReady() ? [
            'delivery_method' => $data['delivery_method'] ?? null,
            // delivered by us: the driver is the DMS's to choose
            'delivery_note' => ($data['delivery_method'] ?? null) === 'DELIVERY' ? null : $this->text($data['delivery_note'] ?? null, 150),
        ] : []) + (self::billingReady() ? [
            'billing_address' => $this->text($data['billing_address'] ?? null, 255), 'contact_person' => $this->text($data['contact_person'] ?? null, 150),
            'terms_conditions' => $this->text($data['terms_conditions'] ?? null, 5000),
        ] : []), $lines];
    }

    private function locked(SalesOrder $order, array $allowed, string $message): SalesOrder
    {
        $fresh = SalesOrder::lockForUpdate()->findOrFail($order->id);
        if (! in_array($fresh->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $fresh;
    }

    private function logStep(Model $order, string $action, User $user, ?string $from, ?string $to, ?string $note): void
    {
        DB::table('sales_order_events')->insert(['sales_order_id' => $order->id, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'note' => $note, 'user_id' => $user->id, 'created_at' => now()]);
    }

    private function approvalSubject(Model $order): string
    {
        // no price typed (admin sales gives the items only): how many items instead
        return "{$order->customer_name} · ".((float) $order->total > 0 ? $this->rp($order->total) : $order->lines()->count().' barang');
    }

    private function orderLink(Model $order): string
    {
        return "/sales-orders/{$order->id}";
    }

    private function approvalLink(Model $order): string
    {
        return "/approvals?sel=SO-{$order->id}";
    }

    private function rp(mixed $n): string
    {
        return 'Rp '.number_format((float) $n, 2, ',', '.');
    }

    private function text(mixed $v, int $max = 2000): ?string
    {
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}
