<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemUnitConversion;
use App\Models\PriceListDraft;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseOrderQuote;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPrice;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\PoHeader;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The PO flow of an item of a STOCKWISE PPB the Direktur approved (its "Menunggu PO" line).
 *
 * Now (2026-11-23, createFromPi): no Price Quotation. The item goes straight to a PO; its vendor and price are the
 * Direktur's pick in the Purchase Information (one PO per vendor). An item without a PI pick needs a PI first.
 *
 * The old flow below stays for lines already in it:
 *   PPB Siap PO (quote_stage null) → purchasing puts it in the Penawaran Harga (PENAWARAN), notes each
 *   vendor's price / availability / ETA → submits it to the Direktur (MENUNGGU_DIREKTUR) → the Direktur
 *   picks one vendor, tagged (DIPILIH; or returns it to PENAWARAN) → in the Draft PO purchasing picks
 *   items of one chosen vendor: ONE PO (one PO = one vendor), submitted to the Direktur.
 */
class PoDraftService
{
    public const STAGES = ['SIAP' => null, 'PENAWARAN' => 'PENAWARAN', 'MENUNGGU_DIREKTUR' => 'MENUNGGU_DIREKTUR', 'DIPILIH' => 'DIPILIH'];

    public function __construct(private DocumentNumberService $numbers) {}

    /** PPB Siap PO → Penawaran Harga: the Direktur's vendor of the Purchase Information comes with its price */
    public function toQuotation(User $user, array $ids): int
    {
        $lines = self::waiting()->whereIn('id', $ids)->whereNull('quote_stage')->pluck('id')->all();
        $n = self::waiting()->whereIn('id', $lines)->update(['quote_stage' => 'PENAWARAN', 'quote_return_note' => null]);
        $this->addPiPicks($user, $lines);

        return $n;
    }

    
    /**
     * The Direktur's pick of the Purchase Information (the item's preferred price): item id => vendor id.
     *
     * @param  iterable<int>  $itemIds
     * @return array<int, int>
     */
    public static function piPicks(iterable $itemIds): array
    {
        $ids = collect($itemIds)->filter()->map(fn ($i) => (int) $i)->unique()->values();
        if ($ids->isEmpty() || ! SchemaCache::hasColumn('vendor_prices', 'is_preferred')) {
            return [];
        }

        return VendorPrice::query()->where('status', VendorPrice::ACTIVE)->where('is_preferred', true)
            ->whereIn('item_id', $ids)->pluck('vendor_id', 'item_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * The Direktur's pick of the Purchase Information with its price, still valid: item id => VendorPrice (vendor, unit loaded).
     *
     * @param  iterable<int>  $itemIds
     * @return array<int, VendorPrice>
     */
    public static function piOffers(iterable $itemIds): array
    {
        $ids = collect($itemIds)->filter()->map(fn ($i) => (int) $i)->unique()->values();
        if ($ids->isEmpty() || ! SchemaCache::hasColumn('vendor_prices', 'is_preferred')) {
            return [];
        }

        return VendorPrice::query()->with('vendor:id,name', 'unit:id,code')
            ->where('status', VendorPrice::ACTIVE)->where('is_preferred', true)->whereIn('item_id', $ids)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', now()->toDateString()))
            ->orderByDesc('id')->get()->unique('item_id')->keyBy('item_id')->all();
    }

    /**
     * A PO is bought from the vendor, in the unit and at the price the Direktur picked in the Purchase Information.
     *
     * @param  iterable<array{item_id:?int, label:string, unit_id:?int, price:float}>  $lines
     */
    public static function expectPi(int $vendorId, iterable $lines, string $field = 'lines'): void
    {
        if (! config('stockwise.po_requires_pi', true)) {
            return;
        }
        $lines = collect($lines);
        $offers = self::piOffers($lines->pluck('item_id'));
        foreach ($lines as $l) {
            $offer = $l['item_id'] ? ($offers[$l['item_id']] ?? null) : null;
            $why = match (true) {
                $offer === null => 'belum ada Purchase Information yang disetujui Direktur. Buat PI dulu.',
                (int) $offer->vendor_id !== $vendorId => "vendor pilihan Direktur di Purchase Information adalah {$offer->vendor?->name}. Keluarkan barang ini dari PO, lalu pesan lagi dari Orders.",
                $offer->unit_id && $l['unit_id'] && (int) $offer->unit_id !== (int) $l['unit_id'] => "satuan di Purchase Information adalah {$offer->unit?->code}. Keluarkan barang ini dari PO, lalu pesan lagi dari Orders.",
                abs((float) $offer->price - (float) $l['price']) > 0.005 => 'harganya harus sama dengan Purchase Information (Rp '.number_format((float) $offer->price, 2, ',', '.').').',
                default => null,
            };
            if ($why) {
                throw ValidationException::withMessages([$field => "{$l['label']}: {$why}"]);
            }
        }
    }

    /**
     * The suppliers a PO can be made for: every active vendor of the Vendor master (decided 2026-12-21), with how many
     * items the Direktur picked it for in the Purchase Information (0: nothing to order from it until a PI is approved)
     * and how many wait in approved Purchase Requests.
     *
     * @return list<array{id:int, name:string, code:?string, address:?string, phone:?string, email:?string, items:int, waiting:int}>
     */
    public static function suppliers(): array
    {
        $items = collect();
        $of = collect();
        if (SchemaCache::hasColumn('vendor_prices', 'is_preferred')) {
            $items = self::offersQuery()->get(['item_id', 'vendor_id'])->unique('item_id')->countBy('vendor_id');
            $waiting = self::waiting()->whereNotNull('item_id')->pluck('item_id');
            $offers = self::piOffers($waiting);
            $of = $waiting->map(fn ($id) => isset($offers[$id]) ? (int) $offers[$id]->vendor_id : null)->filter()->countBy();
        }

        return Vendor::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code', 'address', 'phone', 'email'])
            ->map(fn (Vendor $v) => $v->only('id', 'name', 'code', 'address', 'phone', 'email') + ['items' => (int) ($items[$v->id] ?? 0), 'waiting' => (int) ($of[$v->id] ?? 0)])->all();
    }

    /**
     * What can be ordered from a supplier: the items the Direktur picked it for, at the Purchase Information price.
     *
     * @return list<array{item_id:int, code:string, description:string, price:float, unit:?string, stock_unit:?string, variable:bool, updates:list<array>}>
     */
    public static function supplierItems(int $vendorId): array
    {
        $ids = self::offersQuery()->where('vendor_id', $vendorId)->pluck('item_id');
        $offers = collect(self::piOffers($ids))->filter(fn ($o) => (int) $o->vendor_id === $vendorId);
        $items = Item::with('unit:id,code')->whereIn('id', $offers->keys())->where('is_active', true)->orderBy('code')->get();
        $updates = PriceListService::lastUpdates($items->pluck('id')->all(), [$vendorId]);

        return $items->map(function (Item $i) use ($offers, $updates, $vendorId) {
            $o = $offers[$i->id];

            return ['item_id' => $i->id, 'code' => $i->code, 'description' => $i->description, 'price' => (float) $o->price, 'unit' => $o->unit?->code ?? $i->unit?->code, 'stock_unit' => $i->unit?->code,
                'variable' => $o->unit_id && $o->unit_ratio === null && app(UomConverter::class)->mode($i, Unit::find($o->unit_id)) === UomConverter::VARIABLE, 'updates' => $updates["{$i->id}:{$vendorId}"] ?? []];
        })->values()->all();
    }

    private static function offersQuery(): Builder
    {
        return VendorPrice::query()->where('status', VendorPrice::ACTIVE)->where('is_preferred', true)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', now()->toDateString()))->orderByDesc('id');
    }

    /** The PO is for one supplier: an item of another one is refused. */
    private static function expectSupplier(array $data, iterable $offers, \Closure $label, string $field): void
    {
        foreach (! empty($data['vendor_id']) ? $offers : [] as $itemId => $offer) {
            if ((int) $offer->vendor_id !== (int) $data['vendor_id']) {
                throw ValidationException::withMessages([$field => $label($itemId).": supplier pilihan Direktur adalah {$offer->vendor?->name}, bukan supplier PO ini."]);
            }
        }
    }

    /**
     * Items ordered directly, without a Purchase Request: one PO per vendor, at the Direktur's pick in the Purchase
     * Information. The quantity is in the unit of that price.
     *
     * @param  list<array{item_id:int, qty:mixed}>  $items
     * @param  array{site_id:int, date:string, expected_date?:?string, notes?:?string}  $head
     * @return list<PurchaseOrder>
     */
    public function createFromItems(User $user, array $items, array $head, bool $allowDuplicate = false): array
    {
        $ids = array_map(fn ($l) => (int) $l['item_id'], $items);
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['items' => 'Barang yang sama tercantum dua kali. Gabungkan jumlahnya.']);
        }
        $master = Item::with('unit:id,code')->whereIn('id', $ids)->get()->keyBy('id');
        $offers = self::piOffers($ids);
        if ($missing = array_filter($ids, fn ($id) => ! isset($offers[$id]))) {
            throw ValidationException::withMessages(['items' => 'Belum ada Purchase Information (vendor & harga pilihan Direktur) untuk: '
                .collect($missing)->map(fn ($id) => $master->get($id)?->code ?? "#{$id}")->implode(', ').'. Buat PI dulu.']);
        }
        self::expectSupplier($head, $offers, fn ($id) => $master->get($id)?->code ?? "#{$id}", 'items');

        return DB::transaction(function () use ($user, $items, $head, $allowDuplicate, $master, $offers) {
            $made = [];
            foreach (collect($items)->groupBy(fn ($l) => $offers[(int) $l['item_id']]->vendor_id) as $vendorId => $group) {
                $data = ['vendor_id' => (int) $vendorId] + $head + ['items' => $group->map(function ($l) use ($master, $offers) {
                    $item = $master->get((int) $l['item_id']);
                    $offer = $offers[$item->id];
                    $qty = round((float) $l['qty'], 2);
                    if (! $item->is_active || $qty <= 0) {
                        throw ValidationException::withMessages(['items' => ! $item->is_active ? "{$item->code} tidak aktif di Master Produk." : "Jumlah {$item->code} harus lebih dari 0."]);
                    }

                    return ['item_id' => $item->id, 'description_raw' => mb_substr((string) $item->description, 0, 400), 'qty' => $qty,
                        'unit_id' => $offer->unit_id ?: $item->unit_id, 'unit_price' => round((float) $offer->price, 2)];
                })->values()->all()];
                // never the same PO twice (two admins, one need)
                $made[] = \App\Support\DuplicateGuard::locked('po', "vendor-{$vendorId}", function () use ($user, $data, $allowDuplicate) {
                    \App\Support\DuplicateGuard::refuse(\App\Support\DuplicateGuard::po($data), $allowDuplicate);

                    return app(PurchaseOrderService::class)->create($user, $data);
                });
            }
            self::learnConversions($user, array_keys($master->all()), $offers, $made);

            return $made;
        });
    }

    /**
     * Items in a Draft Purchase Information not approved yet: item id => [id, number, status].
     *
     * @param  iterable<int>  $itemIds
     * @return array<int, array{id:int, number:string, status:string}>
     */
    public static function piDrafts(iterable $itemIds): array
    {
        $ids = collect($itemIds)->filter()->map(fn ($i) => (int) $i)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('price_list_draft_items as i')->join('price_list_drafts as d', 'd.id', '=', 'i.price_list_draft_id')
            ->whereIn('i.item_id', $ids)->whereIn('d.status', [PriceListDraft::DRAFT, PriceListDraft::WAITING])
            ->orderByDesc('d.id')->get(['i.item_id', 'd.id', 'd.number', 'd.status'])->unique('item_id')
            ->mapWithKeys(fn ($r) => [(int) $r->item_id => ['id' => (int) $r->id, 'number' => $r->number, 'status' => $r->status]])->all();
    }

    /**
     * How the line is ordered from the PI price: in the unit the PI price is per (the vendor's unit). Same unit
     * as requested: the qty as it is. Another unit (requested 30 PCS, sold per KG): qty = what is needed in the
     * item's unit ÷ the item's fixed ratio, rounded up. A unit whose content varies (KG) has no ratio and no quantity:
     * purchasing types how much to buy, the receipt counts. The price is the PI price per that unit.
     *
     * @return array{unit_id:?int, unit:?string, qty:?float, unit_price:float, ratio:?string, base_unit:?string, variable:bool, need_base:float}
     */
    /**
     * A PO made from a PI price whose unit had no fixed conversion, at the content the vendor stated: the item keeps it
     * as its conversion (FIXED), the reference of the receipt, marked in Master UOM as from the Purchase Information.
     *
     * @param  list<int>  $itemIds
     * @param  array<int, VendorPrice>  $offers
     * @param  list<PurchaseOrder>  $pos
     */
    public static function learnConversions(User $user, array $itemIds, array $offers, array $pos = []): void
    {
        $uom = app(UomConverter::class);
        foreach (Item::whereIn('id', array_unique(array_filter($itemIds)))->get() as $item) {
            $offer = $offers[$item->id] ?? null;
            if (! $offer || ! $offer->unit_id || $offer->unit_ratio === null || ! $item->unit_id || (int) $offer->unit_id === (int) $item->unit_id) {
                continue;
            }
            $unit = Unit::find($offer->unit_id);
            if (! $unit || $uom->mode($item, $unit) === UomConverter::FIXED) {
                continue; // a fixed conversion is already known: never overwritten by a PO
            }
            ItemUnitConversion::updateOrCreate(['item_id' => $item->id, 'unit_id' => $unit->id], ['ratio' => UomConverter::roundDec($offer->unit_ratio, 6), 'created_by' => $user->id]
                + (SchemaCache::hasColumn('item_unit_conversions', 'base_unit_id') ? ['base_unit_id' => $item->unit_id] : [])
                + (SchemaCache::hasColumn('item_unit_conversions', 'mode') ? ['mode' => UomConverter::FIXED] : [])
                + (SchemaCache::hasColumn('item_unit_conversions', 'source') ? ['source' => 'PI', 'source_ref' => mb_substr(implode(' · ', array_filter([
                    $offer->price_list_draft_id ? PriceListDraft::whereKey($offer->price_list_draft_id)->value('number') : null,
                    collect($pos)->first(fn ($po) => (int) $po->vendor_id === (int) $offer->vendor_id)?->number,
                ])), 0, 120) ?: null] : []));
        }
    }

    public static function piOrder(PurchaseOrderItem $line, VendorPrice $offer): array
    {
        $need = (float) UomConverter::baseQty($line->qty, $line->unit_ratio ?? '1');
        if (! $offer->unit_id || ! $line->unit_id || (int) $line->unit_id === (int) $offer->unit_id) {
            return ['unit_id' => $line->unit_id, 'unit' => $line->unit?->code, 'qty' => round((float) $line->qty, 2), 'unit_price' => round((float) $offer->price, 2),
                'ratio' => $line->unit_ratio === null ? null : UomConverter::dec($line->unit_ratio), 'base_unit' => $line->base_unit, 'variable' => false, 'need_base' => $need];
        }
        $item = $line->item_id ? Item::with('unit')->find($line->item_id) : null;
        if ($item && $offer->unit_ratio === null && app(UomConverter::class)->mode($item, Unit::find($offer->unit_id)) === UomConverter::VARIABLE) {
            return ['unit_id' => (int) $offer->unit_id, 'unit' => $offer->unit?->code ?? Unit::whereKey($offer->unit_id)->value('code'), 'qty' => null, 'unit_price' => round((float) $offer->price, 2),
                'ratio' => null, 'base_unit' => $item->unit?->code, 'variable' => true, 'need_base' => $need];
        }
        $unit = $offer->relationLoaded('unit') && $offer->unit?->getAttribute('uom_category_id') !== null ? $offer->unit : Unit::find($offer->unit_id);
        try {
            // the item's ratio of today, else the one the price was saved at (or the vendor stated in the PI)
            if (app(UomConverter::class)->mode($item, $unit) !== UomConverter::FIXED && $offer->unit_ratio !== null) {
                throw ValidationException::withMessages([]);
            }
            $ratio = app(UomConverter::class)->documentRatio($item, $unit);
        } catch (ValidationException) {
            $ratio = UomConverter::dec($offer->unit_ratio ?: '1');
        }
        $qty = bccomp($ratio, '0', 6) > 0 ? ceil(round($need / (float) $ratio, 6) * 100) / 100 : round((float) $line->qty, 2);

        return ['unit_id' => (int) $offer->unit_id, 'unit' => $unit?->code, 'qty' => (float) $qty, 'unit_price' => round((float) $offer->price, 2),
            'ratio' => $ratio, 'base_unit' => UomConverter::isOne($ratio) ? null : $item?->unit?->code,
            'variable' => false, 'need_base' => $need];
    }

    /**
     * Approved Purchase Request items straight to PO, no Price Quotation: each item's vendor and price are the
     * Direktur's pick in the Purchase Information. One PO per vendor, each submitted to the Direktur as a PO.
     * An item without a PI pick is refused: make its Purchase Information first.
     *
     * @param  list<int>  $ids
     * @param  array{expected_date?:?string, notes?:?string, lines?:list<array{id:int, qty?:float|null}>}  $data
     * @return list<PurchaseOrder>
     */
    public function createFromPi(User $user, array $ids, array $data): array
    {
        $pos = DB::transaction(function () use ($user, $ids, $data) {
            // any stage: a line left in the old Price Quotation goes the same way
            $items = self::waiting()->whereIn('id', $ids)->with('approvedPpb:id,no_ppb', 'item:id,code')->lockForUpdate()->orderBy('id')->get();
            if ($items->isEmpty() || $items->count() !== count(array_unique($ids))) {
                throw ValidationException::withMessages(['line_ids' => 'Sebagian barang sudah jadi PO / tidak siap — muat ulang daftar.']);
            }
            $offers = self::piOffers($items->pluck('item_id'));
            $missing = $items->filter(fn ($l) => ! $l->item_id || ! isset($offers[$l->item_id]));
            if ($missing->isNotEmpty()) {
                $names = $missing->take(5)->map(fn ($l) => $l->item?->code ?? $l->description_raw)->implode(', ').($missing->count() > 5 ? ' (+'.($missing->count() - 5).' lagi)' : '');
                throw ValidationException::withMessages(['line_ids' => "Belum ada Purchase Information (vendor & harga pilihan Direktur) untuk: {$names}. Buat PI dulu."]);
            }
            self::expectSupplier($data, $offers, fn ($id) => $items->firstWhere('item_id', $id)?->description_raw ?? "#{$id}", 'line_ids');
            $given = collect($data['lines'] ?? [])->keyBy('id');
            $made = [];
            foreach ($items->groupBy(fn ($l) => $offers[$l->item_id]->vendor_id) as $vendorId => $group) {
                $values = [];
                foreach ($group as $item) {
                    // ordered in the PI's unit; a qty given is in that unit too (5 KG, not 30 PCS)
                    $order = self::piOrder($item, $offers[$item->item_id]);
                    $typed = $given->get($item->id)['qty'] ?? null;
                    if ($order['variable'] && $typed === null) {
                        throw ValidationException::withMessages(['lines' => "{$item->description_raw}: isi jumlah {$order['unit']} yang dibeli (isinya tidak tetap, jadi tidak dihitung otomatis)."]);
                    }
                    $qty = round((float) ($typed ?? $order['qty']), 2);
                    if ($qty <= 0) {
                        throw ValidationException::withMessages(['lines' => "Jumlah {$item->description_raw} harus lebih dari 0."]);
                    }
                    $values[$item->id] = [$qty, $order['unit_price'], $order['unit_id'], [$order['ratio'], $order['base_unit'], $order['unit_id'] !== $item->unit_id ? $order['need_base'] : null]];
                }
                $made[] = $this->makePo($user, $group, (int) $vendorId, $values, $data, 'dari Purchase Information (pilihan Direktur)');
            }
            self::learnConversions($user, $items->pluck('item_id')->all(), $offers, $made);

            return $made;
        });
        foreach ($pos as $po) {
            PurchaseOrderService::notifyDirectorOf($po, $user);
        }

        return $pos;
    }

    /**
     * Lines being quoted get the Direktur's vendor of the Purchase Information as a column, priced from it (no
     * approval of the quotation: the PO is made from it and approved as a PO).
     *
     * @param  list<int>|null  $lineIds  these lines (null: any)
     * @param  list<int>|null  $itemIds  of these items (null: any)
     */
    public function addPiPicks(User $user, ?array $lineIds, ?array $itemIds = null): void
    {
        $lines = self::waiting()->where('quote_stage', 'PENAWARAN')->whereNotNull('item_id')
            ->when($lineIds !== null, fn ($q) => $q->whereIn('id', $lineIds))
            ->when($itemIds !== null, fn ($q) => $q->whereIn('item_id', $itemIds))->get(['id', 'item_id']);
        $picks = self::piPicks($lines->pluck('item_id'));
        foreach ($lines as $line) {
            if ($vendor = $picks[$line->item_id] ?? null) {
                DB::table('purchase_order_item_vendors')->insertOrIgnore(['purchase_order_item_id' => $line->id, 'vendor_id' => $vendor, 'created_by' => $user->id, 'created_at' => now()]);
                $this->prefillFromPriceList($user, [$line->id], [$vendor]);
            }
        }
    }

    /** Vendors become columns for these items; a price is entered at each crossing. Waiting items only. */
    public function planVendors(User $user, array $ids, array $vendorIds): int
    {
        $lines = self::waiting()->whereIn('id', $ids)->pluck('id');
        foreach ($lines as $line) {
            foreach (array_unique($vendorIds) as $vendor) {
                DB::table('purchase_order_item_vendors')->insertOrIgnore(['purchase_order_item_id' => $line, 'vendor_id' => $vendor, 'created_by' => $user->id, 'created_at' => now()]);
            }
        }
        $this->prefillFromPriceList($user, $lines->all(), array_values(array_unique($vendorIds)));

        return $lines->count();
    }

    /**
     * A price set in the Purchase Information reaches the Price Quotation at once: every item still being quoted
     * (of these items, or all) takes it at each vendor column it has with no price yet.
     *
     * @param  list<int>|null  $itemIds
     */
    public function fillOpenFromPriceList(User $user, ?array $itemIds = null): void
    {
        $lines = self::waiting()->where('quote_stage', 'PENAWARAN')->whereNotNull('item_id')
            ->when($itemIds !== null, fn ($q) => $q->whereIn('item_id', $itemIds))->pluck('id');
        if ($lines->isEmpty()) {
            return;
        }
        $columns = DB::table('purchase_order_item_vendors')->whereIn('purchase_order_item_id', $lines)->get(['purchase_order_item_id', 'vendor_id'])->groupBy('purchase_order_item_id');
        foreach ($columns as $line => $vendors) {
            $this->prefillFromPriceList($user, [(int) $line], $vendors->pluck('vendor_id')->map(fn ($v) => (int) $v)->unique()->values()->all());
        }
    }

    /**
     * A crossing with no price yet takes the vendor's price from the Purchase Information: an Active price, still
     * valid, in the line's own unit, of the tier its quantity reaches. A crossing without such a price stays
     * empty ("–"); a price already typed is never overwritten.
     *
     * @param  list<int>  $lineIds
     * @param  list<int>  $vendorIds
     */
    private function prefillFromPriceList(User $user, array $lineIds, array $vendorIds): void
    {
        if (! SchemaCache::hasColumn('vendor_prices', 'item_id') || $lineIds === [] || $vendorIds === []) {
            return;
        }
        $lines = PurchaseOrderItem::whereIn('id', $lineIds)->where('quote_stage', 'PENAWARAN')->whereNotNull('item_id')->with('quotes:id,purchase_order_item_id,vendor_id')->get();
        if ($lines->isEmpty()) {
            return;
        }
        $today = today()->toDateString();
        $prices = VendorPrice::query()->where('status', VendorPrice::ACTIVE)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $today))
            ->whereIn('item_id', $lines->pluck('item_id')->unique()->all())->whereIn('vendor_id', $vendorIds)
            ->with('item:id,unit_id')->get()
            ->reject(fn ($p) => $p->needsReview());
        foreach ($lines as $line) {
            foreach ($vendorIds as $vendorId) {
                if ($line->quotes->contains('vendor_id', $vendorId)) {
                    continue;
                }
                // a line without a unit of its own is in the item's own unit
                $unitId = $line->unit_id ?? $prices->firstWhere('item_id', $line->item_id)?->item?->unit_id;
                $best = $prices->filter(fn ($p) => $p->item_id === $line->item_id && $p->vendor_id === $vendorId && $unitId && $p->unit_id === $unitId && (float) $p->min_qty <= (float) $line->qty + 0.0001)
                    ->sortByDesc(fn ($p) => (float) $p->min_qty)->first();
                if ($best) {
                    $this->quote($line, $user, $vendorId, (float) $best->price, $best->is_preferred ? 'Dari Purchase Information · pilihan Direktur' : 'Dari Purchase Information');
                }
            }
        }
    }

    /** A column goes from these items; one with a price stays until the price is removed. */
    public function dropVendor(array $ids, int $vendorId): void
    {
        if (PurchaseOrderQuote::whereIn('purchase_order_item_id', $ids)->where('vendor_id', $vendorId)->exists()) {
            throw ValidationException::withMessages(['vendor' => 'Vendor ini sudah punya harga. Kosongkan harganya dulu.']);
        }
        DB::table('purchase_order_item_vendors')->whereIn('purchase_order_item_id', $ids)->where('vendor_id', $vendorId)->delete();
    }

    /** Penawaran Harga → back to PPB Siap PO (its prices stay) */
    public function backToReady(User $user, array $ids): int
    {
        return self::waiting()->whereIn('id', $ids)->where('quote_stage', 'PENAWARAN')->update(['quote_stage' => null]);
    }

    /** Penawaran Harga → the Direktur picks the vendor; every item needs at least one vendor's price. */
    public function submitQuotation(User $user, array $ids): int
    {
        $items = self::waiting()->whereIn('id', $ids)->where('quote_stage', 'PENAWARAN')->withCount('quotes')->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['line_ids' => 'Pilih barang di Penawaran Harga.']);
        }
        if ($bare = $items->firstWhere('quotes_count', 0)) {
            throw ValidationException::withMessages(['line_ids' => "Catat minimal satu harga vendor untuk {$bare->description_raw}."]);
        }
        PurchaseOrderItem::whereIn('id', $items->pluck('id'))->update(['quote_stage' => 'MENUNGGU_DIREKTUR', 'quote_submitted_at' => now(), 'quote_return_note' => null]);
        NotificationDispatcher::toPermission(PurchaseOrderService::DIRECTOR, 'po', 'info', 'Penawaran harga menunggu pilihan Direktur',
            "{$user->name} mengajukan {$items->count()} barang. Pilih vendor tiap barang.", '/purchase-orders/penawaran?tab=direktur', $user->id);

        return $items->count();
    }

    /** The Direktur's first pick: one vendor per item (tagged). Changing it later is changePick(). */
    public function choose(User $user, PurchaseOrderItem $item, int $quoteId): void
    {
        $this->expectWaiting($item);
        if ($item->quote_stage === 'DIPILIH') {
            throw ValidationException::withMessages(['quote_id' => 'Vendor barang ini sudah dipilih. Ubah pilihannya dari History.']);
        }
        if ($item->quote_stage !== 'MENUNGGU_DIREKTUR') {
            throw ValidationException::withMessages(['quote_id' => 'Barang ini belum diajukan ke Direktur.']);
        }
        $quote = $item->quotes()->whereKey($quoteId)->first();
        if (! $quote) {
            throw ValidationException::withMessages(['quote_id' => 'Penawaran vendor tidak ditemukan.']);
        }
        DB::transaction(function () use ($user, $item, $quote) {
            $item->quotes()->whereKeyNot($quote->id)->update(['chosen_at' => null, 'chosen_by' => null]);
            $quote->update(['chosen_at' => now(), 'chosen_by' => $user->id]);
            $item->update(['quote_stage' => 'DIPILIH']);
            $this->logPick($item, $user, 'PICK', null, $quote, null);
        });
        $by = $item->quotes()->whereNotNull('created_by')->latest('updated_at')->value('created_by');
        if ($by) {
            NotificationDispatcher::toUser($by, 'po', 'success', 'Vendor dipilih Direktur',
                "{$item->description_raw}: {$quote->vendor?->name}. Siap dibuat Draft PO.", '/purchase-orders/draft', $user->id);
        }
    }

    /**
     * History: the Direktur changes a pick to another vendor that quoted, with a reason, while the item is
     * not a PO yet. Locked with the line, so it cannot cross a PO being made of it.
     */
    public function changePick(User $user, PurchaseOrderItem $item, int $quoteId, string $reason): void
    {
        $reason = $this->requireReason($reason);
        [$from, $to] = DB::transaction(function () use ($user, $item, $quoteId, $reason) {
            $line = PurchaseOrderItem::lockForUpdate()->findOrFail($item->id);
            $this->expectWaiting($line);
            if ($line->quote_stage !== 'DIPILIH') {
                throw ValidationException::withMessages(['quote_id' => 'Barang ini tidak sedang berstatus dipilih Direktur.']);
            }
            $to = $line->quotes()->with('vendor:id,name')->whereKey($quoteId)->first();
            if (! $to) {
                throw ValidationException::withMessages(['quote_id' => 'Pilih vendor yang sudah memberi penawaran untuk barang ini.']);
            }
            $from = $line->quotes()->with('vendor:id,name')->whereNotNull('chosen_at')->first();
            if ($from?->id === $to->id) {
                throw ValidationException::withMessages(['quote_id' => 'Vendor ini sudah menjadi pilihan saat ini.']);
            }
            $line->quotes()->whereKeyNot($to->id)->update(['chosen_at' => null, 'chosen_by' => null]);
            $to->update(['chosen_at' => now(), 'chosen_by' => $user->id]);
            $this->logPick($line, $user, 'CHANGE', $from, $to, $reason);

            return [$from, $to];
        });
        $by = $item->quotes()->whereNotNull('created_by')->latest('updated_at')->value('created_by');
        if ($by) {
            NotificationDispatcher::toUser($by, 'po', 'warning', 'Pilihan vendor diubah Direktur',
                "{$item->description_raw}: {$from?->vendor?->name} menjadi {$to->vendor?->name}. Alasan: {$reason}", '/purchase-orders/draft', $user->id);
        }
    }

    private function requireReason(?string $reason): string
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Tulis alasan perubahan, minimal 5 karakter.']);
        }

        return mb_substr($reason, 0, 500);
    }

    private function logPick(PurchaseOrderItem $item, User $user, string $action, ?PurchaseOrderQuote $from, ?PurchaseOrderQuote $to, ?string $reason): void
    {
        $item->pickLogs()->create([
            'action' => $action, 'from_vendor' => $from?->vendor?->name, 'from_price' => $from?->unit_price,
            'to_vendor' => $to?->vendor?->name, 'to_price' => $to?->unit_price, 'reason' => $reason,
            'user_id' => $user->id, 'user_name' => $user->name, 'created_at' => now(),
        ]);
    }

    /** The Direktur sends an item back to the Penawaran Harga (e.g. ask another vendor), with a note. */
    public function returnQuotation(User $user, PurchaseOrderItem $item, ?string $note): void
    {
        $this->expectWaiting($item);
        if (! in_array($item->quote_stage, ['MENUNGGU_DIREKTUR', 'DIPILIH'], true)) {
            throw ValidationException::withMessages(['line' => 'Barang ini tidak menunggu pilihan Direktur.']);
        }
        // undoing a pick already made needs a reason; returning before picking does not
        if ($item->quote_stage === 'DIPILIH') {
            $note = $this->requireReason($note);
        }
        DB::transaction(function () use ($user, $item, $note) {
            $from = $item->quotes()->with('vendor:id,name')->whereNotNull('chosen_at')->first();
            $item->quotes()->update(['chosen_at' => null, 'chosen_by' => null]);
            $item->update(['quote_stage' => 'PENAWARAN', 'quote_return_note' => $note ? mb_substr(trim($note), 0, 500) : null]);
            $this->logPick($item, $user, 'RETURN', $from, null, $note ? mb_substr(trim($note), 0, 500) : null);
        });
        $by = $item->quotes()->whereNotNull('created_by')->latest('updated_at')->value('created_by');
        if ($by) {
            NotificationDispatcher::toUser($by, 'po', 'warning', 'Penawaran dikembalikan Direktur',
                $item->description_raw.($note ? ": {$note}" : ''), '/purchase-orders/penawaran', $user->id);
        }
    }

    /** the items waiting for their PO (STOCKWISE PPBs + manual items without a PPB) */
    public static function waiting(): Builder
    {
        $nos = DB::table('ppb')->join('purchase_order_items as i', 'i.approved_ppb_id', '=', 'ppb.id')
            ->where('i.line_status', PpbApprovalService::WAITING)->distinct()->pluck('ppb.no_ppb');
        $stockwise = PpbApprovalService::stockwiseNos($nos)->values()->all();

        return PurchaseOrderItem::query()->where('line_status', PpbApprovalService::WAITING)
            ->whereHas('purchaseOrder', fn ($p) => $p->where('status', PpbApprovalService::WAITING))
            ->where(fn ($q) => $q
                ->whereHas('approvedPpb', fn ($p) => $p->whereIn('no_ppb', $stockwise))
                ->orWhereNull('approved_ppb_id'));
    }

    /**
     * Items to buy without a Purchase Request (non-PR): they wait in Orders like the items of an approved one, and a
     * PO is made of them the same way (supplier, Purchase Information). Items of the Product Master, in their own unit.
     *
     * @param  array{needed_date?:?string, notes?:?string, lines:list<array{item_id:int, qty:mixed, note?:?string}>}  $data
     */
    public function addDirect(User $user, array $data): PurchaseOrder
    {
        $given = $data['lines'] ?? [];
        ksort($given);
        $items = Item::with('unit:id,code')->whereIn('id', collect($given)->pluck('item_id'))->get()->keyBy('id');
        $rows = [];
        foreach (array_values($given) as $i => $l) {
            $item = $items->get((int) ($l['item_id'] ?? 0));
            if (! $item || ! $item->is_active) {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => 'Barang baris '.($i + 1).' tidak ditemukan atau tidak aktif.']);
            }
            if (isset($rows[$item->id])) {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => "{$item->code} tercantum dua kali. Gabungkan jumlahnya di satu baris."]);
            }
            $qty = round((float) str_replace(',', '.', (string) ($l['qty'] ?? '')), 2);
            if ($qty <= 0) {
                throw ValidationException::withMessages(["lines.{$i}.qty" => "Isi jumlah {$item->code} (lebih dari 0)."]);
            }
            $rows[$item->id] = ['item_id' => $item->id, 'description_raw' => mb_substr((string) ($item->description ?: $item->code), 0, 400), 'qty' => $qty,
                'unit_id' => $item->unit_id, 'unit_ratio' => null, 'base_unit' => $item->unit?->code, 'vendor_id' => null,
                'unit_price' => 0, 'line_total' => 0, 'qty_received' => 0, 'line_status' => PpbApprovalService::WAITING, 'quote_stage' => null];
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['lines' => 'Tambahkan minimal satu barang.']);
        }
        $needed = ! empty($data['needed_date']) ? Carbon::parse($data['needed_date'])->toDateString() : null;
        $notes = trim((string) ($data['notes'] ?? '')) ?: null;
        // who asked for it and their division (default: whoever adds it)
        $requester = trim((string) ($data['requester'] ?? '')) ?: null;
        $divisi = trim((string) ($data['divisi'] ?? '')) ?: null;

        return DB::transaction(function () use ($user, $rows, $needed, $notes, $requester, $divisi) {
            $entry = app(PpbApprovalService::class)->directEntry($user, $notes ? mb_substr($notes, 0, 2000) : null, $needed,
                $requester ? mb_substr($requester, 0, 150) : null, $divisi ? mb_substr($divisi, 0, 100) : null);
            $entry->items()->createMany(array_values($rows));

            return $entry;
        });
    }

    /** Update a waiting item's description, qty or unit. */
    public function updateItem(User $user, PurchaseOrderItem $item, array $data): void
    {
        $this->expectWaiting($item);
        $update = [];
        if (array_key_exists('description', $data)) {
            $update['description_raw'] = mb_substr(trim($data['description']), 0, 400);
        }
        if (array_key_exists('qty', $data)) {
            $update['qty'] = round((float) $data['qty'], 2);
        }
        if (array_key_exists('unit_id', $data)) {
            $unitId = ! empty($data['unit_id']) ? (int) $data['unit_id'] : null;
            $update['unit_id'] = $unitId;
            if ($item->item_id && $unitId) {
                $master = Item::with('unit')->find($item->item_id);
                if ($master && (int) $master->unit_id !== $unitId) {
                    try {
                        [$update['unit_ratio'], $update['base_unit']] = app(UomConverter::class)->orderRatio($master, Unit::findOrFail($unitId));
                    } catch (\Exception) {
                    }
                } else {
                    $update['unit_ratio'] = null;
                    $update['base_unit'] = null;
                }
            }
        }
        if ($update) {
            $item->update($update);
        }
    }

    /** Remove an item from the draft (SIAP or PENAWARAN only). Cleans up empty shell POs. */
    public function removeItem(PurchaseOrderItem $item): void
    {
        $this->expectWaiting($item);
        if (! in_array($item->quote_stage, [null, 'PENAWARAN'], true)) {
            throw ValidationException::withMessages(['line' => 'Item sudah diajukan ke Direktur. Kembalikan dulu ke Penawaran.']);
        }
        DB::transaction(function () use ($item) {
            $poId = $item->purchase_order_id;
            DB::table('purchase_order_item_vendors')->where('purchase_order_item_id', $item->id)->delete();
            $item->quotes()->delete();
            $item->pickLogs()->delete();
            $item->delete();
            $po = PurchaseOrder::find($poId);
            if ($po && $po->status === PpbApprovalService::WAITING && $po->items()->count() === 0) {
                $po->delete();
            }
        });
    }

    /** A vendor's price for a waiting item (one per vendor: saved again = changed). */
    public function quote(PurchaseOrderItem $item, User $user, int $vendorId, float $price, ?string $note, ?string $availability = null, ?string $eta = null): PurchaseOrderQuote
    {
        $this->expectWaiting($item);
        // prices are talked over with the vendors in the Penawaran Harga only (not while the Direktur picks)
        if ($item->quote_stage !== 'PENAWARAN') {
            throw ValidationException::withMessages(['line' => 'Harga vendor dicatat di Penawaran Harga (masukkan barangnya dulu dari Item PPB Disetujui).']);
        }

        return DB::transaction(function () use ($item, $user, $vendorId, $price, $note, $availability, $eta) {
            $quote = PurchaseOrderQuote::updateOrCreate(
                ['purchase_order_item_id' => $item->id, 'vendor_id' => $vendorId],
                ['unit_price' => round($price, 2), 'note' => $note ?: null, 'availability' => $availability ?: null, 'eta' => $eta ?: null, 'created_by' => $user->id],
            );
            $this->logPrice($item, $vendorId, round($price, 2), $user->id);

            return $quote;
        });
    }

    /** One row per price update; the same price saved again the same day only moves that row's time. */
    private function logPrice(PurchaseOrderItem $item, int $vendorId, float $price, int $userId): void
    {
        $table = DB::table('purchase_order_quote_updates');
        $last = (clone $table)->where(['purchase_order_item_id' => $item->id, 'vendor_id' => $vendorId])->orderByDesc('id')->first();
        if ($last && abs((float) $last->unit_price - $price) < 0.005 && substr((string) $last->created_at, 0, 10) === now()->toDateString()) {
            (clone $table)->where('id', $last->id)->update(['created_at' => now(), 'user_id' => $userId]);

            return;
        }
        $table->insert(['purchase_order_item_id' => $item->id, 'item_id' => $item->item_id, 'vendor_id' => $vendorId, 'unit_price' => $price, 'user_id' => $userId, 'created_at' => now()]);
    }

    /**
     * The last 3 price updates of each line + vendor, newest first: of the same master item from any PPB,
     * of that line alone for an item outside the master.
     *
     * @param  iterable<PurchaseOrderItem>  $lines
     * @return array<string, list<array{unit_price:float, at:?string, by:?string}>> keyed "line:vendor"
     */
    public static function priceUpdates(iterable $lines): array
    {
        $lines = collect($lines);
        $rows = DB::table('purchase_order_quote_updates as u')->leftJoin('users as us', 'us.id', '=', 'u.user_id')
            ->whereIn('u.vendor_id', $lines->flatMap(fn ($l) => $l->quotes->pluck('vendor_id'))->unique()->values()->all() ?: [0])
            ->where(fn ($q) => $q->whereIn('u.item_id', $lines->pluck('item_id')->filter()->unique()->values()->all() ?: [0])
                ->orWhereIn('u.purchase_order_item_id', $lines->pluck('id')->all() ?: [0]))
            ->orderByDesc('u.id')->get(['u.purchase_order_item_id', 'u.item_id', 'u.vendor_id', 'u.unit_price', 'u.created_at', 'us.name as by_name']);
        $out = [];
        foreach ($lines as $l) {
            foreach ($l->quotes as $q) {
                $out["{$l->id}:{$q->vendor_id}"] = $rows->filter(fn ($r) => (int) $r->vendor_id === (int) $q->vendor_id
                    && ($l->item_id ? (int) $r->item_id === (int) $l->item_id : (int) $r->purchase_order_item_id === (int) $l->id))
                    ->take(3)->map(fn ($r) => ['unit_price' => (float) $r->unit_price,
                        'at' => $r->created_at ? Carbon::parse($r->created_at)->timezone(config('app.timezone'))->toIso8601String() : null, 'by' => $r->by_name])->values()->all();
            }
        }

        return $out;
    }

    public function removeQuote(PurchaseOrderItem $item, PurchaseOrderQuote $quote): void
    {
        $this->expectWaiting($item);
        if ($item->quote_stage !== 'PENAWARAN') {
            throw ValidationException::withMessages(['line' => 'Penawaran ini sedang / sudah dipilih Direktur.']);
        }
        $quote->delete();
    }

    /**
     * The picked items become one PO of one vendor: their price is the one given, else that vendor's
     * quote. The emptied "Menunggu PO" entries go.
     *
     * @param  list<int>  $ids
     * @param  array{vendor_id:int, expected_date?:?string, notes?:?string, lines?:list<array{id:int, qty?:float|null, unit_price?:float|null}>}  $data
     */
    public function submit(User $user, array $ids, array $data): PurchaseOrder
    {
        $po = DB::transaction(function () use ($user, $ids, $data) {
            // the quotation needs no approval of its own: a priced line goes to a PO, approved as a PO
            // (a line picked by the Direktur the old way goes too; one still waiting for that pick stays with the Direktur)
            $items = self::waiting()->whereIn('id', $ids)->whereIn('quote_stage', ['PENAWARAN', 'DIPILIH'])->with('approvedPpb:id,no_ppb', 'quotes')->lockForUpdate()->orderBy('id')->get();
            if ($items->isEmpty() || $items->count() !== count(array_unique($ids))) {
                throw ValidationException::withMessages(['line_ids' => 'Sebagian barang sudah jadi PO / belum masuk Price Quotation — muat ulang daftar.']);
            }
            $picks = self::piPicks($items->pluck('item_id'));
            $given = collect($data['lines'] ?? [])->keyBy('id');
            $vendorId = (int) $data['vendor_id'];
            $values = [];
            $offPick = 0;
            foreach ($items as $i => $item) {
                // usually the Direktur's pick; another vendor that quoted is allowed and tagged at the approval
                $quote = $item->quotes->firstWhere('vendor_id', $vendorId);
                if (! $quote) {
                    throw ValidationException::withMessages(["lines.{$i}.vendor" => "{$item->description_raw}: vendor ini belum punya penawaran harga."]);
                }
                $pick = $item->quotes->first(fn ($q) => $q->chosen_at !== null)?->vendor_id ?? ($picks[$item->item_id] ?? null);
                if ((int) $pick !== $vendorId) {
                    $offPick++;
                }
                $in = $given->get($item->id, []);
                $qty = round((float) ($in['qty'] ?? $item->qty), 2);
                $price = $in['unit_price'] ?? $quote->unit_price;
                if ($qty <= 0) {
                    throw ValidationException::withMessages(["lines.{$i}.qty" => "Jumlah {$item->description_raw} harus lebih dari 0."]);
                }
                if ($price === null) {
                    throw ValidationException::withMessages(["lines.{$i}.unit_price" => "Isi harga {$item->description_raw}."]);
                }
                // ordered in another unit: the price on the form is per that unit, and the item must know its size
                $unitId = $item->unit_id;
                $frozen = [$item->unit_ratio, $item->base_unit];
                if (! empty($in['unit_id']) && (int) $in['unit_id'] !== (int) $item->unit_id) {
                    if (! isset($in['unit_price'])) {
                        throw ValidationException::withMessages(["lines.{$i}.unit_price" => "Isi harga {$item->description_raw} per satuan yang dipesan."]);
                    }
                    $master = $item->item_id ? Item::with('unit')->find($item->item_id) : null;
                    if (! $master?->unit) {
                        throw ValidationException::withMessages(["lines.{$i}.unit_id" => "{$item->description_raw}: barang di luar master tidak bisa dipesan dengan satuan lain."]);
                    }
                    try {
                        // what was requested stays with the line, in the item's own unit
                        $need = (float) UomConverter::baseQty($item->qty, $item->unit_ratio ?? '1');
                        $frozen = [...app(UomConverter::class)->orderRatio($master, Unit::findOrFail($in['unit_id'])), $need];
                    } catch (ValidationException $e) {
                        throw ValidationException::withMessages(["lines.{$i}.unit_id" => "{$item->description_raw}: ".collect($e->errors())->flatten()->first()]);
                    }
                    $unitId = (int) $in['unit_id'];
                }
                $values[$item->id] = [$qty, round((float) $price, 2), $unitId, $frozen];
            }

            self::expectPi($vendorId, $items->map(fn ($i) => ['item_id' => $i->item_id, 'label' => $i->description_raw, 'unit_id' => $values[$i->id][2], 'price' => $values[$i->id][1]]));

            return $this->makePo($user, $items, $vendorId, $values, $data, $offPick ? "{$offPick} barang bukan pilihan Direktur" : null);
        });
        PurchaseOrderService::notifyDirectorOf($po, $user);

        return $po;
    }

    /**
     * One PO of one vendor from these waiting lines: the lines move into it (keeping their PPB line), the emptied
     * "Menunggu PO" entries go, the PO is logged as submitted to the Direktur.
     *
     * @param  Collection<int, PurchaseOrderItem>  $items
     * @param  array<int, array{0:float, 1:float, 2:?int, 3:array{0:mixed, 1:mixed, 2?:mixed}}>  $values  line id => [qty, price, unit id, [ratio, base unit, requested in the item's unit]]
     */
    private function makePo(User $user, Collection $items, int $vendorId, array $values, array $data, ?string $logNote): PurchaseOrder
    {
        $nos = $items->pluck('approvedPpb.no_ppb')->filter()->unique()->values();
        $date = ! empty($data['date']) ? Carbon::parse($data['date']) : now();
        // PO/PR/XI/26/001: where its goods were asked (PR, IR, MO, MN)
        $source = DocumentNumberService::poSource($items->pluck('approved_ppb_id'));
        $number = $this->numbers->next('PO', $source, $date);
        preg_match('/(\d+)$/', $number, $m);
        $po = PurchaseOrder::create([
            'number' => $number, 'prefix' => $source, 'year' => (int) $date->format('y'), 'month' => (int) $date->format('n'), 'sequence' => (int) $m[1],
            'date' => $date->toDateString(), 'vendor_id' => $vendorId, 'site_id' => $data['site_id'] ?? $items->first()->purchaseOrder->site_id ?? $user->site_id ?? DB::table('sites')->value('id'),
            'expected_date' => $data['expected_date'] ?? null, 'status' => 'DRAFT',
            'notes' => ($data['notes'] ?? null) ?: 'Dari Draft PO · PPB '.$nos->implode(', '),
            'from_ppb_approval' => $nos->count() === 1 ? $nos->first() : null,
            'created_by' => $user->id,
        ] + PoHeader::columns($data, $vendorId));
        PoHeader::saveAddress($user, $data, $vendorId);
        $entries = $items->pluck('purchase_order_id')->unique();
        foreach ($items as $item) {
            [$qty, $price, $unitId, $frozen] = $values[$item->id];
            // the line itself moves (it keeps its PPB line and its price comparison)
            $item->update(['purchase_order_id' => $po->id, 'vendor_id' => $vendorId, 'qty' => $qty, 'unit_id' => $unitId, 'unit_ratio' => $frozen[0], 'base_unit' => $frozen[1], 'unit_price' => $price,
                'line_total' => round($qty * $price, 2), 'line_status' => 'PENDING', 'quote_stage' => null]
                + (isset($frozen[2]) && ReceiptConversion::ready() ? ['requested_base_qty' => $frozen[2]] : []));
        }
        $subtotal = (float) $po->items()->sum('line_total');
        $po->update(['subtotal' => $subtotal, 'tax' => 0, 'total' => $subtotal]);
        PurchaseOrder::whereIn('id', $entries)->where('status', PpbApprovalService::WAITING)->doesntHave('items')->get()->each->delete();
        DB::table(PurchaseOrderService::LOG)->insert(['purchase_order_id' => $po->id, 'action' => 'DIAJUKAN',
            'note' => 'PO dibuat dari Draft PO (PPB '.$nos->implode(', ').')'.($logNote ? " · {$logNote}" : ''), 'user_id' => $user->id, 'user_name' => $user->name, 'created_at' => now()]);

        return $po;
    }

    /**
     * A line of a STOCKWISE PO against the Direktur's pick: PILIHAN (bought from the picked vendor) or
     * BUKAN (another vendor, or no pick at all).
     *
     * @return array{status:string, vendor:?string, unit_price:?float}
     */
    public static function directorPick(PurchaseOrderItem $line, ?int $poVendorId, ?array $piPicks = null): array
    {
        $bought = (int) ($line->vendor_id ?? $poVendorId);
        // a pick on the quotation (the old flow), else the Direktur's vendor of the Purchase Information
        $chosen = $line->quotes->first(fn ($q) => $q->chosen_at !== null);
        if (! $chosen && $line->item_id && ($vendor = ($piPicks ?? self::piPicks([$line->item_id]))[$line->item_id] ?? null)) {
            $quote = $line->quotes->firstWhere('vendor_id', $vendor);

            return ['status' => $vendor === $bought ? 'PILIHAN' : 'BUKAN', 'vendor' => $quote?->vendor?->name ?? Vendor::whereKey($vendor)->value('name'),
                'unit_price' => $quote ? (float) $quote->unit_price : null];
        }

        return ['status' => $chosen && (int) $chosen->vendor_id === $bought ? 'PILIHAN' : 'BUKAN',
            'vendor' => $chosen?->vendor?->name, 'unit_price' => $chosen ? (float) $chosen->unit_price : null];
    }

    public function expectWaiting(PurchaseOrderItem $item): void
    {
        if (! self::waiting()->whereKey($item->id)->exists()) {
            throw ValidationException::withMessages(['line' => 'Barang ini sudah jadi PO / tidak di Draft PO lagi.']);
        }
    }
}
