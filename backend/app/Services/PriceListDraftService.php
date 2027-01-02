<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemUnitConversion;
use App\Models\PriceListDraft;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPrice;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\Documents\DocumentAudit;
use App\Support\Documents\DocumentRegistry;
use App\Support\SchemaCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Draft Price List: pick items and vendors into one draft, fill the Item × Vendor matrix (a price per
 * cell, in the item's own unit), then "Set Harga" puts every filled cell into the Purchase Information
 * through PriceListService (validation and history as for any price). An item may be in several open drafts (a
 * new quotation while another waits): each draft approved sets its prices, the latest one last; the other drafts
 * of an item are shown where it is picked. Every step of a draft is in its Audit Trail.
 */
class PriceListDraftService
{
    /** how the history of a price names the PI document it was approved in */
    public const PRICE_NOTE = 'Dari Draft Price List';

    public function __construct(private PriceListService $prices, private DocumentNumberService $numbers) {}

    /** Master Items a new draft may take: active, with a unit; the open drafts it is in already are said. */
    public function availableItems(?string $search, int $limit = 30): array
    {
        $rows = Item::query()->where('is_active', true)->whereNotNull('unit_id')
            ->smartNamed($search)
            ->with('unit:id,code')->orderBy('code')->limit(min(100, max(1, $limit)))
            ->get(['id', 'code', 'description', 'unit_id']);
        $open = $this->openDraftItems()->whereIn('price_list_draft_items.item_id', $rows->pluck('id'))->addSelect('price_list_drafts.number')->get()
            ->groupBy('item_id')->map(fn ($g) => $g->pluck('number')->unique()->values()->all());

        return $rows->map(fn (Item $i) => ['id' => $i->id, 'code' => $i->code, 'description' => $i->description, 'unit' => $i->unit?->code,
            'in_drafts' => $open->get($i->id, [])])->all();
    }

    public function list(array $f): LengthAwarePaginator
    {
        $status = strtoupper((string) ($f['status'] ?? ''));

        $count = fn (string $table) => DB::table($table)->selectRaw('count(*)')->whereColumn("{$table}.price_list_draft_id", 'price_list_drafts.id');

        return PriceListDraft::query()->with('creator:id,name', 'finisher:id,name')
            ->select('price_list_drafts.*')
            ->selectSub($count('price_list_draft_items'), 'items_count')
            ->selectSub($count('price_list_draft_vendors'), 'vendors_count')
            ->selectSub($count('price_list_draft_cells'), 'cells_count')
            ->when(in_array($status, [PriceListDraft::DRAFT, PriceListDraft::DONE], true), fn ($q) => $q->where('status', $status))
            ->when($f['search'] ?? null, function ($q, $s) {
                foreach (\App\Support\LooseSearch::words($s) as $w) {
                    $q->where(fn ($x) => $x->where('number', 'like', "%{$w}%")->orWhere('note', 'like', "%{$w}%"));
                }
            })
            ->orderByDesc('id')
            ->paginate(min(100, max(10, (int) ($f['per_page'] ?? 25))), ['*'], 'page', (int) ($f['page'] ?? 1));
    }

    /**
     * @param  list<int>  $itemIds
     * @param  list<int>  $vendorIds
     */
    public function create(User $user, array $itemIds, array $vendorIds, ?string $note): PriceListDraft
    {
        if ($itemIds === []) {
            throw ValidationException::withMessages(['item_ids' => 'Pilih minimal satu item.']);
        }
        if ($vendorIds === []) {
            throw ValidationException::withMessages(['vendor_ids' => 'Pilih minimal satu vendor.']);
        }

        return DB::transaction(function () use ($user, $itemIds, $vendorIds, $note) {
            $draft = PriceListDraft::create([
                // a PI document, numbered as the Excel Purchase Information was: PI/26/XI/001 (drafts before 2026-11-20 keep PL/…)
                'number' => $this->numbers->nextShort('PI'), 'note' => $this->note($note), 'status' => PriceListDraft::DRAFT, 'created_by' => $user->id,
            ]);
            $this->addItems($draft, $itemIds);
            $this->addVendors($draft, $vendorIds);

            return $draft;
        });
    }

    /** @param  list<int>  $itemIds */
    public function addItems(PriceListDraft $draft, array $itemIds): void
    {
        $this->open($draft);
        $ids = array_values(array_unique(array_map('intval', $itemIds)));
        $items = Item::whereIn('id', $ids)->get(['id', 'code', 'description', 'unit_id', 'is_active'])->keyBy('id');
        foreach ($ids as $id) {
            $item = $items->get($id);
            if (! $item || ! $item->is_active) {
                throw ValidationException::withMessages(['item_ids' => 'Item tidak ditemukan atau tidak aktif di Master Item.']);
            }
            if (! $item->unit_id) {
                throw ValidationException::withMessages(['item_ids' => "{$item->code} belum punya satuan di Master Item: lengkapi satuannya dulu."]);
            }
        }
        $have = DB::table('price_list_draft_items')->where('price_list_draft_id', $draft->id)->pluck('item_id')->all();
        $now = now();
        $new = array_values(array_diff($ids, $have));
        DB::table('price_list_draft_items')->insert(array_map(fn ($id) => ['price_list_draft_id' => $draft->id, 'item_id' => $id, 'created_at' => $now], $new));
        $draft->touch();
        if ($new) {
            $this->audit($draft, 'ITEMS_ADDED', ['items' => [null, $items->only($new)->pluck('code')->values()->all()]]);
        }
    }

    /** @param  list<int>  $vendorIds */
    public function addVendors(PriceListDraft $draft, array $vendorIds): void
    {
        $this->open($draft);
        $ids = array_values(array_unique(array_map('intval', $vendorIds)));
        if (Vendor::whereIn('id', $ids)->where('is_active', true)->count() !== count($ids)) {
            throw ValidationException::withMessages(['vendor_ids' => 'Vendor tidak ditemukan atau tidak aktif.']);
        }
        $have = DB::table('price_list_draft_vendors')->where('price_list_draft_id', $draft->id)->pluck('vendor_id')->all();
        $now = now();
        $new = array_values(array_diff($ids, $have));
        [$type, $ppn] = PriceListService::tax(VendorPrice::EXCL, null); // the default of Master PPN
        DB::table('price_list_draft_vendors')->insert(array_map(fn ($id) => ['price_list_draft_id' => $draft->id, 'vendor_id' => $id, 'price_type' => $type, 'ppn_rate' => $ppn, 'created_at' => $now], $new));
        $draft->touch();
        if ($new) {
            $this->audit($draft, 'VENDORS_ADDED', ['vendors' => [null, Vendor::whereIn('id', $new)->orderBy('name')->pluck('name')->all()]]);
        }
    }

    /** Take an item out of the draft (its prices typed here go with it): another draft may take it then. */
    public function removeItem(PriceListDraft $draft, int $itemId): void
    {
        $this->open($draft);
        DB::transaction(function () use ($draft, $itemId) {
            DB::table('price_list_draft_cells')->where(['price_list_draft_id' => $draft->id, 'item_id' => $itemId])->delete();
            self::notesReady() && DB::table('price_list_draft_notes')->where(['price_list_draft_id' => $draft->id, 'item_id' => $itemId])->delete();
            DB::table('price_list_draft_items')->where(['price_list_draft_id' => $draft->id, 'item_id' => $itemId])->delete();
        });
        $draft->touch();
        $this->audit($draft, 'ITEM_REMOVED', ['item' => [Item::whereKey($itemId)->value('code'), null]]);
    }

    /**
     * The unit this item is priced in, in this draft: the unit the vendors sell it in (an item stocked in PCS,
     * sold per KG, is priced per KG). A unit whose content varies (KG against PCS) has no ratio: the receipts count.
     * A fixed one the item does not know yet takes the ratio given here. Null = the item's own unit.
     */
    public function setItemUnit(User $user, PriceListDraft $draft, int $itemId, ?int $unitId, mixed $estimate = null): void
    {
        $this->open($draft);
        abort_unless(SchemaCache::hasColumn('price_list_draft_items', 'unit_id'), 409, 'Migration satuan beli Purchase Information belum dijalankan.');
        $row = DB::table('price_list_draft_items')->where(['price_list_draft_id' => $draft->id, 'item_id' => $itemId])->first();
        if (! $row) {
            throw ValidationException::withMessages(['item_id' => 'Barang ini tidak ada di draft.']);
        }
        $item = Item::with('unit')->findOrFail($itemId);
        if ($unitId === null || (int) $unitId === (int) $item->unit_id) {
            $unitId = null;
        } else {
            $unit = Unit::findOrFail($unitId);
            $uom = app(UomConverter::class);
            $mode = $uom->mode($item, $unit);
            abort_if($mode === UomConverter::VARIABLE && ! ReceiptConversion::ready(), 409, 'Migrasi konversi aktual penerimaan belum dijalankan.');
            if ($mode === UomConverter::UNKNOWN) {
                if (! UomConverter::perItemAllowed($unit, $item->unit)) {
                    throw ValidationException::withMessages(['unit_id' => "{$unit->code} tidak bisa dipakai untuk barang ber-satuan {$item->unit?->code}."]);
                }
                if ($estimate === null || ! is_numeric($estimate) || (float) $estimate <= 0) {
                    throw ValidationException::withMessages(['estimate' => "Isi rasio tetapnya: 1 {$unit->code} = berapa {$item->unit?->code}?"]);
                }
                ItemUnitConversion::updateOrCreate(['item_id' => $item->id, 'unit_id' => $unit->id], ['ratio' => UomConverter::roundDec($estimate, 6), 'created_by' => $user->id]
                    + (SchemaCache::hasColumn('item_unit_conversions', 'base_unit_id') ? ['base_unit_id' => $item->unit_id] : []));
            }
        }
        if ((int) $row->unit_id === (int) $unitId) {
            return;
        }
        DB::table('price_list_draft_items')->where('id', $row->id)->update(['unit_id' => $unitId]);
        $draft->touch();
        $codes = Unit::whereIn('id', array_filter([$row->unit_id, $unitId, $item->unit_id]))->pluck('code', 'id');
        $this->audit($draft, 'ITEM_UNIT', ['unit' => [$codes[$row->unit_id ?? $item->unit_id] ?? null, $codes[$unitId ?? $item->unit_id] ?? null], 'item' => [$item->code, $item->code]]);
    }

    public function removeVendor(PriceListDraft $draft, int $vendorId): void
    {
        $this->open($draft);
        DB::transaction(function () use ($draft, $vendorId) {
            DB::table('price_list_draft_cells')->where(['price_list_draft_id' => $draft->id, 'vendor_id' => $vendorId])->delete();
            self::notesReady() && DB::table('price_list_draft_notes')->where(['price_list_draft_id' => $draft->id, 'vendor_id' => $vendorId])->delete();
            DB::table('price_list_draft_vendors')->where(['price_list_draft_id' => $draft->id, 'vendor_id' => $vendorId])->delete();
        });
        $draft->touch();
        $this->audit($draft, 'VENDOR_REMOVED', ['vendor' => [Vendor::whereKey($vendorId)->value('name'), null]]);
    }

    /**
     * A vendor column's quotation terms: its prices are before PPN (at a rate of Master PPN) or nett, and the vendor's
     * quotation number. Set Harga copies them to every price of that column.
     */
    public function setVendorTerms(PriceListDraft $draft, int $vendorId, ?string $priceType, mixed $ppnRate, ?string $vendorRef): void
    {
        $this->open($draft);
        $key = ['price_list_draft_id' => $draft->id, 'vendor_id' => $vendorId];
        if (! DB::table('price_list_draft_vendors')->where($key)->exists()) {
            throw ValidationException::withMessages(['vendor_id' => 'Vendor ini tidak ada di draft.']);
        }
        $before = DB::table('price_list_draft_vendors')->where($key)->first(['price_type', 'ppn_rate', 'vendor_ref']);
        [$type, $ppn] = PriceListService::tax($priceType ?: VendorPrice::EXCL, $ppnRate, $before->ppn_rate);
        DB::table('price_list_draft_vendors')->where($key)->update([
            'price_type' => $type, 'ppn_rate' => $ppn, 'vendor_ref' => $vendorRef === null ? null : (mb_substr(trim($vendorRef), 0, 100) ?: null),
        ]);
        $draft->touch();
        $after = DB::table('price_list_draft_vendors')->where($key)->first(['price_type', 'ppn_rate', 'vendor_ref']);
        $changes = collect(['price_type', 'ppn_rate', 'vendor_ref'])->filter(fn ($f) => (string) ($before->{$f} ?? '') !== (string) ($after->{$f} ?? ''))
            ->mapWithKeys(fn ($f) => [$f => [$before->{$f}, $after->{$f}]])->all();
        if ($changes) {
            $this->audit($draft, 'VENDOR_TERMS', ['vendor' => [null, Vendor::whereKey($vendorId)->value('name')]] + $changes);
        }
    }

    /** Until the migration has run the matrix has no notes. */
    public static function notesReady(): bool
    {
        return SchemaCache::hasColumn('price_list_draft_notes', 'note');
    }

    /** The note of one crossing (item × vendor), with or without a price; empty clears it. */
    public function setNote(User $user, PriceListDraft $draft, int $itemId, int $vendorId, ?string $note): void
    {
        abort_unless(self::notesReady(), 503, 'Catatan matrix belum aktif: migration 2026_11_26_140000 belum dijalankan.');
        $this->open($draft);
        $inDraft = fn (string $table, string $col, int $id) => DB::table($table)->where(['price_list_draft_id' => $draft->id, $col => $id])->exists();
        if (! $inDraft('price_list_draft_items', 'item_id', $itemId) || ! $inDraft('price_list_draft_vendors', 'vendor_id', $vendorId)) {
            throw ValidationException::withMessages(['note' => 'Item atau vendor ini tidak ada di draft.']);
        }
        $key = ['price_list_draft_id' => $draft->id, 'item_id' => $itemId, 'vendor_id' => $vendorId];
        $note = trim((string) $note);
        $old = DB::table('price_list_draft_notes')->where($key)->value('note');
        $note === '' ? DB::table('price_list_draft_notes')->where($key)->delete()
            : DB::table('price_list_draft_notes')->updateOrInsert($key, ['note' => mb_substr($note, 0, 500), 'updated_by' => $user->id, 'updated_at' => now(), 'created_at' => now()]);
        $draft->touch();
        if ((string) $old !== $note) {
            $this->audit($draft, 'NOTE', ['item' => [null, Item::whereKey($itemId)->value('code')], 'vendor' => [null, Vendor::whereKey($vendorId)->value('name')], 'note' => [$old, $note ?: null]]);
        }
    }

    /** One cell of the matrix: a price above zero, or empty (null) to clear it. */
    /** Until the migration has run every crossing is priced in the item's unit of the draft. */
    public static function cellUnitsReady(): bool
    {
        return SchemaCache::hasColumn('price_list_draft_cells', 'unit_id');
    }

    /** The vendor's stated content of its unit per crossing (migration 2026_11_27_100000). */
    public static function cellRatiosReady(): bool
    {
        return SchemaCache::hasColumn('price_list_draft_cells', 'ratio');
    }

    /**
     * @param  int|false|null  $unitId  the vendor's unit of this crossing (null = the item's unit in the draft; false = keep as it is)
     */
    public function setCell(User $user, PriceListDraft $draft, int $itemId, int $vendorId, mixed $price, int|false|null $unitId = false, mixed $ratio = false): void
    {
        $this->open($draft);
        $inDraft = fn (string $table, string $col, int $id) => DB::table($table)->where(['price_list_draft_id' => $draft->id, $col => $id])->exists();
        if (! $inDraft('price_list_draft_items', 'item_id', $itemId) || ! $inDraft('price_list_draft_vendors', 'vendor_id', $vendorId)) {
            throw ValidationException::withMessages(['price' => 'Item atau vendor ini tidak ada di draft.']);
        }
        $key = ['price_list_draft_id' => $draft->id, 'item_id' => $itemId, 'vendor_id' => $vendorId];
        $old = DB::table('price_list_draft_cells')->where($key)->value('price');
        if ($price === null || $price === '') {
            DB::table('price_list_draft_cells')->where($key)->delete();
        } else {
            if (! is_numeric($price) || bccomp(UomConverter::dec($price), '0', 2) <= 0) {
                throw ValidationException::withMessages(['price' => 'Harga harus lebih besar dari nol.']);
            }
            $unit = [];
            if ($unitId !== false && self::cellUnitsReady()) {
                $item = Item::findOrFail($itemId);
                if ($unitId !== null && ! collect(app(UomConverter::class)->purchaseUnits($item))->contains(fn ($u) => (int) $u['unit_id'] === $unitId && $u['mode'] !== UomConverter::UNKNOWN)) {
                    throw ValidationException::withMessages(['unit_id' => "Satuan ini belum punya konversi ke {$item->unit?->code} untuk {$item->code}. Atur dulu di UOM."]);
                }
                $unit = ['unit_id' => $unitId];
            }
            // "1 KG → 7 PCS" as the vendor says it (null = not known; false = kept); a new unit starts without one
            if ($ratio !== false && self::cellRatiosReady()) {
                if ($ratio !== null && $ratio !== '' && (! is_numeric($ratio) || bccomp(UomConverter::dec($ratio), '0', 6) <= 0)) {
                    throw ValidationException::withMessages(['ratio' => 'Isi konversi lebih dari 0.']);
                }
                $unit['ratio'] = $ratio === null || $ratio === '' ? null : UomConverter::roundDec($ratio, 6);
            } elseif ($unitId !== false && self::cellRatiosReady()) {
                $unit['ratio'] = null;
            }
            DB::table('price_list_draft_cells')->updateOrInsert($key, ['price' => UomConverter::roundDec($price, 2), 'updated_by' => $user->id, 'updated_at' => now(), 'created_at' => now()] + $unit);
        }
        $draft->touch();
        $new = DB::table('price_list_draft_cells')->where($key)->value('price');
        if ((string) $old !== (string) $new) {
            $this->audit($draft, 'PRICE', ['item' => [null, Item::whereKey($itemId)->value('code')], 'vendor' => [null, Vendor::whereKey($vendorId)->value('name')],
                'price' => [$old === null ? null : (float) $old, $new === null ? null : (float) $new]]);
        }
    }

    /**
     * Purchasing sends the filled draft to the Direktur (Set Harga needs the Direktur now). An item with one priced
     * vendor is picked already; where several vendors priced it, the Direktur picks.
     */
    public function submit(User $user, PriceListDraft $draft, ?string $note = null): PriceListDraft
    {
        $this->open($draft);
        $cells = DB::table('price_list_draft_cells')->where('price_list_draft_id', $draft->id)->get(['item_id', 'vendor_id']);
        if ($cells->isEmpty()) {
            throw ValidationException::withMessages(['price' => 'Isi minimal satu harga di matrix sebelum dikirim ke Direktur.']);
        }
        DB::transaction(function () use ($user, $draft, $cells, $note) {
            DB::table('price_list_draft_cells')->where('price_list_draft_id', $draft->id)->update(['chosen' => false]);
            foreach ($cells->groupBy('item_id') as $itemId => $row) {
                if ($row->count() === 1) {
                    DB::table('price_list_draft_cells')->where(['price_list_draft_id' => $draft->id, 'item_id' => $itemId])->update(['chosen' => true]);
                }
            }
            $draft->update(['status' => PriceListDraft::WAITING, 'submitted_at' => now(), 'submitted_by' => $user->id, 'return_note' => null,
                'note' => $note !== null && trim($note) !== '' ? $this->note(trim(($draft->note ? $draft->note."\n" : '').$note)) : $draft->note]);
            $this->audit($draft, 'SUBMITTED', ['status' => [PriceListDraft::DRAFT, PriceListDraft::WAITING], 'prices' => [null, $cells->count()]], $note);
        });
        NotificationDispatcher::toPermission(PurchaseOrderService::DIRECTOR, 'po', 'info', 'Purchase Information menunggu pilihan Direktur',
            "{$user->name} mengirim {$draft->number}: pilih vendor tiap barang, lalu setujui.", "/approvals?sel=PI-{$draft->id}", $user->id);

        return $draft->refresh();
    }

    /** The Direktur picks the vendor of one item (one per item; picking another moves the pick). */
    public function choose(User $user, PriceListDraft $draft, int $itemId, int $vendorId): void
    {
        $this->waiting($draft);
        $key = ['price_list_draft_id' => $draft->id, 'item_id' => $itemId];
        if (! DB::table('price_list_draft_cells')->where($key + ['vendor_id' => $vendorId])->exists()) {
            throw ValidationException::withMessages(['vendor_id' => 'Vendor ini belum punya harga untuk barang ini.']);
        }
        $before = DB::table('price_list_draft_cells')->where($key)->where('chosen', true)->value('vendor_id');
        DB::transaction(function () use ($key, $vendorId) {
            DB::table('price_list_draft_cells')->where($key)->update(['chosen' => false]);
            DB::table('price_list_draft_cells')->where($key + ['vendor_id' => $vendorId])->update(['chosen' => true]);
        });
        if ((int) $before !== $vendorId) {
            $this->audit($draft, 'PICK', ['item' => [null, Item::whereKey($itemId)->value('code')],
                'vendor' => [$before ? Vendor::whereKey($before)->value('name') : null, Vendor::whereKey($vendorId)->value('name')]]);
        }
    }

    /**
     * The Direktur approves: every priced item needs a pick. Every filled cell becomes an Active price of the
     * Purchase Information (as Set Harga did), and each picked one is its item's preferred price: the vendor a PO
     * takes by default. The draft is then Done and read only.
     */
    public function approve(User $user, PriceListDraft $draft, ?string $note = null): PriceListDraft
    {
        $note = $this->note($note);
        $this->waiting($draft);
        $cells = DB::table('price_list_draft_cells')->where('price_list_draft_id', $draft->id)->get();
        $unpicked = $cells->groupBy('item_id')->filter(fn ($row) => ! $row->contains('chosen', true))->keys();
        if ($unpicked->isNotEmpty()) {
            $codes = Item::whereIn('id', $unpicked)->orderBy('code')->limit(5)->pluck('code')->implode(', ');
            throw ValidationException::withMessages(['chosen' => "Pilih vendor untuk {$unpicked->count()} barang dulu: {$codes}".($unpicked->count() > 5 ? ' …' : '').'.']);
        }
        $items = Item::whereIn('id', $cells->pluck('item_id')->unique())->get(['id', 'unit_id'])->keyBy('id');
        $terms = DB::table('price_list_draft_vendors')->where('price_list_draft_id', $draft->id)->get()->keyBy('vendor_id');
        // the unit each item is priced in here (the purchase unit, else its own)
        $buyUnits = SchemaCache::hasColumn('price_list_draft_items', 'unit_id')
            ? DB::table('price_list_draft_items')->where('price_list_draft_id', $draft->id)->whereNotNull('unit_id')->pluck('unit_id', 'item_id') : collect();

        // the note of each crossing goes with its price
        $cellNotes = self::notesReady() ? DB::table('price_list_draft_notes')->where('price_list_draft_id', $draft->id)->get()->mapWithKeys(fn ($n) => ["{$n->item_id}:{$n->vendor_id}" => $n->note]) : collect();

        $done = DB::transaction(function () use ($user, $draft, $cells, $items, $terms, $note, $buyUnits, $cellNotes) {
            $draft = PriceListDraft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            $this->waiting($draft);
            foreach ($cells as $c) {
                $unitId = (int) (($c->unit_id ?? null) ?: ($buyUnits[$c->item_id] ?? $items->get($c->item_id)?->unit_id));
                $t = $terms->get($c->vendor_id);
                // the vendor column's terms go with every price; the PI document is this draft
                $data = ['item_id' => $c->item_id, 'vendor_id' => $c->vendor_id, 'unit_id' => $unitId, 'price' => $c->price, 'min_qty' => 1,
                    // the vendor's stated content where the item has no fixed conversion: the PO saves it to the item
                    'stated_ratio' => ($c->ratio ?? null) !== null ? (string) $c->ratio : null,
                    'price_type' => $t->price_type ?? VendorPrice::EXCL, 'ppn_rate' => $t->ppn_rate ?? 11, 'vendor_ref' => $t->vendor_ref ?? null,
                    'kept_ppn' => $t->ppn_rate ?? 11, // what the Direktur approves stays, also when the rate was switched off meanwhile
                    'price_list_draft_id' => $draft->id,
                    // the price's history says where it came from, with the Direktur's note
                    'status' => VendorPrice::ACTIVE, 'change_note' => self::PRICE_NOTE." {$draft->number}".($note ? " — {$note}" : '')];
                $existing = VendorPrice::current()->where(['item_id' => $c->item_id, 'vendor_id' => $c->vendor_id, 'unit_id' => $unitId])->where('min_qty', 1)->first();
                $saved = $this->prices->save($user, $data + ($existing ? [
                    // keep what the Master price had besides its price
                    'lead_time_days' => $existing->lead_time_days, 'valid_from' => $existing->valid_from?->toDateString(),
                    'valid_until' => $existing->valid_until?->toDateString(), 'notes' => $existing->notes,
                ] : []) + ($cellNotes->has("{$c->item_id}:{$c->vendor_id}") ? ['notes' => $cellNotes["{$c->item_id}:{$c->vendor_id}"]] : []), $existing);
                if ($c->chosen) {
                    // the Direktur's pick: the item's one preferred price
                    VendorPrice::where('item_id', $c->item_id)->whereKeyNot($saved->id)->where('is_preferred', true)->update(['is_preferred' => false]);
                    $saved->forceFill(['is_preferred' => true])->save();
                }
            }
            $draft->update(['status' => PriceListDraft::DONE, 'done_by' => $user->id, 'done_at' => now(), 'done_note' => $note]);
            $this->audit($draft, 'APPROVED', ['status' => [PriceListDraft::WAITING, PriceListDraft::DONE], 'prices' => [null, $cells->count()]], $note);

            return $draft;
        });
        // the items still being quoted get the Direktur's vendor as a column, priced
        app(PoDraftService::class)->addPiPicks($user, null, $cells->pluck('item_id')->unique()->values()->all());
        NotificationDispatcher::toUser($draft->submitted_by ?? $draft->created_by, 'po', 'success', 'Purchase Information disetujui Direktur',
            "{$draft->number} disetujui: harganya masuk Purchase Information.".($note ? " Catatan: {$note}" : ''), "/price-list/drafts/{$draft->id}");

        return $done;
    }

    /** The Direktur sends the draft back to Purchasing with a note (it can be changed and sent again). */
    public function returnToPurchasing(User $user, PriceListDraft $draft, string $note): PriceListDraft
    {
        $this->waiting($draft);
        $note = $this->note($note) ?? '';
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'Tulis apa yang perlu diubah.']);
        }
        $draft->update(['status' => PriceListDraft::DRAFT, 'return_note' => $note]);
        $this->audit($draft, 'RETURNED', ['status' => [PriceListDraft::WAITING, PriceListDraft::DRAFT]], $note);
        NotificationDispatcher::toUser($draft->submitted_by ?? $draft->created_by, 'po', 'warning', 'Purchase Information dikembalikan Direktur',
            "{$draft->number}: {$note}", "/price-list/drafts/{$draft->id}");

        return $draft->refresh();
    }

    /** Delete a draft not yet set: its items are free for another draft. */
    public function delete(PriceListDraft $draft): void
    {
        $this->open($draft);
        $draft->delete();
    }

    /** The draft as the matrix reads it. */
    public function show(PriceListDraft $draft): array
    {
        $draft->loadMissing('creator:id,name', 'finisher:id,name', 'submitter:id,name');
        $withUnit = SchemaCache::hasColumn('price_list_draft_items', 'unit_id');
        $items = DB::table('price_list_draft_items')->join('items', 'items.id', '=', 'price_list_draft_items.item_id')
            ->leftJoin('units', 'units.id', '=', 'items.unit_id')
            ->when($withUnit, fn ($q) => $q->leftJoin('units as pu', 'pu.id', '=', 'price_list_draft_items.unit_id'))
            ->where('price_list_draft_id', $draft->id)->orderBy('price_list_draft_items.id')
            ->get(array_merge(['items.id', 'items.code', 'items.description', 'items.unit_id as stock_unit_id', 'units.code as stock_unit'],
                $withUnit ? ['price_list_draft_items.unit_id as buy_unit_id', 'pu.code as buy_unit'] : []));
        // unit = what the prices are per (the purchase unit, else the item's own); its ratio when it is a fixed one
        $uom = app(UomConverter::class);
        $units = Unit::whereIn('id', $items->pluck('stock_unit_id')->merge($items->pluck('buy_unit_id'))->filter()->unique())->get()->keyBy('id');
        $items = $items->map(function ($i) use ($uom, $units) {
            $buy = ($i->buy_unit_id ?? null) ? $units->get($i->buy_unit_id) : null;
            $ratio = null;
            $mode = $buy ? $uom->mode(Item::find($i->id), $buy) : UomConverter::FIXED;
            if ($buy && $mode === UomConverter::FIXED) {
                try {
                    $ratio = (float) $uom->documentRatio(Item::find($i->id), $buy);
                } catch (ValidationException) {
                }
            }

            return ['id' => $i->id, 'code' => $i->code, 'description' => $i->description, 'unit' => $buy?->code ?? $i->stock_unit,
                'unit_id' => $buy?->id ?? $i->stock_unit_id, 'stock_unit' => $i->stock_unit, 'stock_unit_id' => $i->stock_unit_id,
                'ratio' => $ratio, 'variable' => $mode === UomConverter::VARIABLE, 'conversion' => $mode,
                // the units a vendor may sell it in: a fixed ratio to the stock unit, or counted at receipt
                'units' => collect($uom->purchaseUnits(Item::find($i->id)))->filter(fn ($u) => $u['mode'] !== UomConverter::UNKNOWN)
                    ->map(fn ($u) => ['id' => (int) $u['unit_id'], 'code' => $u['code'], 'ratio' => $u['ratio'] === null ? null : (float) $u['ratio'], 'variable' => $u['mode'] === UomConverter::VARIABLE])->values()->all()];
        });
        $vendors = DB::table('price_list_draft_vendors')->join('vendors', 'vendors.id', '=', 'price_list_draft_vendors.vendor_id')
            ->where('price_list_draft_id', $draft->id)->orderBy('price_list_draft_vendors.id')
            ->get(['vendors.id', 'vendors.name', 'vendors.code', 'price_list_draft_vendors.price_type', 'price_list_draft_vendors.ppn_rate', 'price_list_draft_vendors.vendor_ref'])
            ->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'code' => $v->code, 'price_type' => $v->price_type ?? VendorPrice::EXCL,
                'ppn_rate' => $v->ppn_rate === null ? 11.0 : (float) $v->ppn_rate, 'vendor_ref' => $v->vendor_ref]);
        $rows = DB::table('price_list_draft_cells')->where('price_list_draft_id', $draft->id)->get(['item_id', 'vendor_id', 'price', 'chosen', ...(self::cellUnitsReady() ? ['unit_id'] : []), ...(self::cellRatiosReady() ? ['ratio'] : [])]);
        // the vendor's stated content of its unit ("item:vendor" => stock units in one)
        $cellRatios = $rows->filter(fn ($c) => ($c->ratio ?? null) !== null)->mapWithKeys(fn ($c) => ["{$c->item_id}:{$c->vendor_id}" => (float) $c->ratio]);
        // the vendor's own unit of a crossing ("item:vendor" => unit id), where it is not the item's
        $cellUnits = $rows->filter(fn ($c) => ($c->unit_id ?? null) !== null)->mapWithKeys(fn ($c) => ["{$c->item_id}:{$c->vendor_id}" => (int) $c->unit_id]);
        $cells = $rows->mapWithKeys(fn ($c) => ["{$c->item_id}:{$c->vendor_id}" => (float) $c->price]);
        // the Direktur's pick per item: item id => vendor id
        $chosen = $rows->filter(fn ($c) => (bool) $c->chosen)->mapWithKeys(fn ($c) => [(string) $c->item_id => (int) $c->vendor_id]);

        // under each price: when and to what the vendor's price was last updated ("item:vendor", newest first)
        $updates = PriceListService::lastUpdates($items->pluck('id')->all(), $vendors->pluck('id')->all());

        // a note per crossing ("item:vendor")
        $notes = self::notesReady() ? DB::table('price_list_draft_notes')->where('price_list_draft_id', $draft->id)->get()->mapWithKeys(fn ($n) => ["{$n->item_id}:{$n->vendor_id}" => $n->note]) : collect();

        return $this->summary($draft) + ['items' => $items, 'vendors' => $vendors, 'cells' => (object) $cells->all(), 'chosen' => (object) $chosen->all(), 'updates' => (object) $updates,
            'notes' => (object) $notes->all(), 'notes_ready' => self::notesReady(), 'cell_units' => (object) $cellUnits->all(), 'cell_units_ready' => self::cellUnitsReady(),
            'cell_ratios' => (object) $cellRatios->all(), 'cell_ratios_ready' => self::cellRatiosReady()];
    }

    public function summary(PriceListDraft $draft): array
    {
        return [
            'id' => $draft->id, 'number' => $draft->number, 'note' => $draft->note, 'status' => $draft->status,
            'created_by' => $draft->creator?->name, 'created_at' => $draft->created_at?->toIso8601String(),
            'updated_at' => $draft->updated_at?->toIso8601String(),
            'done_by' => $draft->finisher?->name, 'done_at' => $draft->done_at?->toIso8601String(), 'done_note' => $draft->done_note,
            'submitted_by' => $draft->relationLoaded('submitter') ? $draft->submitter?->name : null, 'submitted_at' => $draft->submitted_at?->toIso8601String(),
            'return_note' => $draft->return_note,
            'items_count' => $draft->items_count ?? null, 'vendors_count' => $draft->vendors_count ?? null, 'cells_count' => $draft->cells_count ?? null,
        ];
    }

    /** Items an open draft holds (another draft may take them too). */
    private function openDraftItems(): Builder
    {
        return DB::table('price_list_draft_items')->join('price_list_drafts', 'price_list_drafts.id', '=', 'price_list_draft_items.price_list_draft_id')
            ->whereIn('price_list_drafts.status', [PriceListDraft::DRAFT, PriceListDraft::WAITING])->select('price_list_draft_items.item_id');
    }

    /** A step of the draft into its Audit Trail (Chatter › Audit); never stops the step itself. */
    private function audit(PriceListDraft $draft, string $event, array $changes, ?string $reason = null): void
    {
        rescue(fn () => DocumentAudit::event(DocumentRegistry::find('price_list_draft', $draft->id), $event, 'PriceListDraft', $draft->id, $changes, $reason), null, false);
    }

    private function waiting(PriceListDraft $draft): void
    {
        if ($draft->status !== PriceListDraft::WAITING) {
            throw ValidationException::withMessages(['status' => "{$draft->number} tidak sedang menunggu Direktur."]);
        }
    }

    private function open(PriceListDraft $draft): void
    {
        if (! $draft->isOpen()) {
            throw ValidationException::withMessages(['status' => $draft->status === PriceListDraft::WAITING
                ? "{$draft->number} sedang menunggu Direktur: tidak bisa diubah sampai disetujui atau dikembalikan."
                : "{$draft->number} sudah disetujui: ubah harganya di Purchase Information."]);
        }
    }

    private function note(?string $note): ?string
    {
        return $note === null ? null : (mb_substr(trim($note), 0, 500) ?: null);
    }
}
