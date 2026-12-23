<?php

namespace App\Services\Accounting;

use App\Models\AccJournal;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\ItemCost;
use App\Models\Ri;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Accounting\AccountRoles as R;
use App\Support\SchemaCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The value of the stock: a moving average per item over every warehouse (docs/accounting-flow.html, step 1).
 *
 * Goods in from a receipt cost its price (the PO's, before PPN) per stock unit; anything else in, and everything
 * out, costs the average of that moment. A transfer between warehouses keeps the item's total and books nothing.
 * Each valued movement writes its journal (StockJournal). Starts only when Keuangan sets the opening values.
 */
class InventoryValuation
{
    /**
     * Where an opening cost can come from, in the order tried: the last PO price, the Direktur's Purchase Information
     * price, the archive of the old data (its last moving average, read once from the stored tables, no connection;
     * the user's choice of 2026-12-22, "pakai data yang ada"). What none has is pasted from Excel.
     */
    public const SOURCES = ['PO', 'PI', 'ARSIP'];

    public function __construct(private JournalService $journals) {}

    /**
     * Called by StockLedgerService inside its transaction, after the movement row is written. A failure here never
     * stops the warehouse: it is rolled back to its own savepoint and reported, the movement stays unvalued.
     *
     * @param  array<string, mixed>  $data  what the caller gave the ledger (an optional unit_cost)
     */
    public function onMovement(StockMovement $m, array $data): void
    {
        if (! Accounting::valuing() || (int) $m->direction === 0 || (float) $m->qty <= 0) {
            return;
        }
        try {
            DB::transaction(fn () => $this->value($m, $data));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function value(StockMovement $m, array $data): void
    {
        $dir = (int) $m->direction;
        $qty = (float) $m->qty;
        $cost = $this->row((int) $m->item_id, $m);
        $transfer = in_array($m->movement_type, ['TRANSFER_IN', 'TRANSFER_OUT'], true);
        $avg = (float) $cost->avg_cost;

        if ($transfer) {
            $unit = $avg;
            $value = round($qty * $unit, 2);
        } elseif ($dir > 0) {
            $unit = isset($data['unit_cost']) ? (float) $data['unit_cost'] : ($this->receiptCost($m) ?? $avg);
            $value = round($qty * $unit, 2);
            $newQty = (float) $cost->qty + $qty;
            $newValue = round((float) $cost->value + $value, 2);
            $cost->forceFill(['qty' => round($newQty, 2), 'value' => $newValue, 'avg_cost' => $newQty > 0.004 ? round($newValue / $newQty, 4) : $unit]);
        } else {
            // a correction of a receipt takes out what that receipt put in; the rest leaves at the average
            $unit = $m->movement_type === 'RI_CORRECTION_OUT' ? ($this->receiptCost($m) ?? $avg) : $avg;
            $value = round($qty * $unit, 2);
            $newQty = round((float) $cost->qty - $qty, 2);
            // the last unit takes what is left (no rounding remainder); never more than the item is worth
            if ($newQty <= 0.004 || $value > (float) $cost->value) {
                $value = max(0.0, round((float) $cost->value, 2));
            }
            $newValue = round((float) $cost->value - $value, 2);
            $cost->forceFill(['qty' => max(0.0, $newQty), 'value' => $newQty <= 0.004 ? 0 : $newValue, 'avg_cost' => $newQty > 0.004 ? round($newValue / $newQty, 4) : $avg]);
            $unit = $qty > 0 ? $value / $qty : $unit;
        }
        if (! $transfer) {
            $cost->save();
        }
        DB::table('stock_movements')->where('id', $m->id)->update(['unit_cost' => round($unit, 4), 'value' => $dir * $value]);

        if ($value <= 0 || ! ($acc = StockJournal::accounts($m, $dir)) || ! $acc['debit'] || ! $acc['credit'] || $acc['debit'] === $acc['credit']) {
            return;
        }
        $line = ['item_id' => (int) $m->item_id, 'dimension' => $acc['dimension'], 'memo' => $m->note];
        $this->journals->post('STOCK', $m->created_at ?? now(), $m->note ?: $m->movement_type, [
            ['account_id' => $acc['debit'], 'debit' => $value] + $line,
            ['account_id' => $acc['credit'], 'credit' => $value] + $line,
        ], $m->reference, $m->created_by ? User::find($m->created_by) : null, $m->id);
    }

    /**
     * The item's average row, locked. An item without one (no stock when valuation started) starts at its stock
     * before this movement (the ledger already applied it), with no value.
     */
    private function row(int $itemId, ?StockMovement $m = null): ItemCost
    {
        $row = ItemCost::whereKey($itemId)->lockForUpdate()->first();
        if ($row) {
            return $row;
        }
        $now = (float) Inventory::where('item_id', $itemId)->sum('actual_qty');
        $before = $m ? $now - (int) $m->direction * (float) $m->qty : $now;

        return new ItemCost(['item_id' => $itemId, 'qty' => round(max(0, $before), 2), 'value' => 0, 'avg_cost' => 0, 'opening_source' => 'NONE']);
    }

    /** What one stock unit of a receipt cost: its price × its quantity ÷ what it put in stock (none from an MO). */
    private function receiptCost(StockMovement $m): ?float
    {
        $ri = $m->reference;
        if (! $ri instanceof Ri || $ri->source() === 'MO' || (float) $ri->harga_satuan <= 0 || (float) $ri->kuantitas <= 0) {
            return null;
        }
        $stock = SchemaCache::hasColumn('ri', 'stock_qty') && $ri->stock_qty !== null ? (float) $ri->stock_qty : (float) $ri->kuantitas * (float) ($ri->unit_ratio ?: 1);

        return $stock > 0 ? round((float) $ri->harga_satuan * (float) $ri->kuantitas / $stock, 4) : null;
    }

    /**
     * The opening value each item with stock would get: its last PO price or the Direktur's Purchase Information
     * price, per stock unit (the first source found in the order asked), else none (0, to fill in later).
     *
     * @param  list<string>  $sources
     * @return Collection<int, array{item_id:int, qty:float, cost:float, source:string}>
     */
    public function openingRows(array $sources): Collection
    {
        $stock = Inventory::query()->selectRaw('item_id, SUM(actual_qty) q')->groupBy('item_id')->havingRaw('SUM(actual_qty) > 0')->pluck('q', 'item_id');
        $ids = $stock->keys()->map(fn ($i) => (int) $i)->all();
        $found = ['PO' => in_array('PO', $sources, true) ? $this->lastPoCosts($ids) : [], 'PI' => in_array('PI', $sources, true) ? $this->piCosts($ids) : [],
            'ARSIP' => in_array('ARSIP', $sources, true) ? $this->archiveCosts($ids) : []];

        return collect($ids)->map(function (int $id) use ($stock, $sources, $found) {
            foreach ($sources as $s) {
                if (isset($found[$s][$id]) && $found[$s][$id] > 0) {
                    return ['item_id' => $id, 'qty' => round((float) $stock[$id], 2), 'cost' => $found[$s][$id], 'source' => $s];
                }
            }

            return ['item_id' => $id, 'qty' => round((float) $stock[$id], 2), 'cost' => 0.0, 'source' => 'NONE'];
        })->values();
    }

    /** @return array<int, float> item id => price per stock unit of its last PO line with a price */
    private function lastPoCosts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ratio = SchemaCache::hasColumn('purchase_order_items', 'unit_ratio');
        $rows = DB::table('purchase_order_items as l')->join('items as i', 'i.id', '=', 'l.item_id')
            ->whereIn('l.item_id', $ids)->where('l.unit_price', '>', 0)
            ->orderBy('l.id')->get(['l.item_id', 'l.unit_price', 'l.unit_id', 'i.unit_id as item_unit', ...($ratio ? ['l.unit_ratio'] : [])]);
        $out = [];
        foreach ($rows as $r) {
            $per = (float) ($r->unit_ratio ?? 0) > 0 ? (float) $r->unit_ratio : ((int) $r->unit_id === (int) $r->item_unit || ! $r->unit_id ? 1.0 : 0.0);
            if ($per > 0) {
                $out[(int) $r->item_id] = round((float) $r->unit_price / $per, 4); // the last one wins
            }
        }

        return $out;
    }

    /** @return array<int, float> item id => the Direktur's Purchase Information price per stock unit */
    private function piCosts(array $ids): array
    {
        if ($ids === [] || ! SchemaCache::hasColumn('vendor_prices', 'is_preferred')) {
            return [];
        }
        $out = [];
        foreach (DB::table('vendor_prices')->whereIn('item_id', $ids)->where('status', 'ACTIVE')->where('is_preferred', true)->orderBy('id')
            ->get(['item_id', 'price', 'unit_ratio']) as $r) {
            $out[(int) $r->item_id] = round((float) $r->price / ((float) $r->unit_ratio > 0 ? (float) $r->unit_ratio : 1), 4);
        }

        return $out;
    }

    /**
     * @return array<int, float> item id => the last moving average of the item in the archive of the old data
     *                           (accurate_itemhist.COSTAVR, by item code), when that archive is here
     */
    private function archiveCosts(array $ids): array
    {
        if ($ids === [] || ! SchemaCache::hasColumn('accurate_itemhist', 'COSTAVR')) {
            return [];
        }
        $codes = DB::table('items')->whereIn('id', $ids)->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [mb_strtoupper((string) $code) => (int) $id]);
        $out = [];
        foreach ($codes->keys()->chunk(500) as $chunk) {
            $rows = DB::table('accurate_itemhist')->whereIn(DB::raw('UPPER("ITEMNO")'), $chunk->values()->all())->where('COSTAVR', '>', 0)
                ->orderBy('TXDATE')->orderBy('ITEMHISTID')->get(['ITEMNO', 'COSTAVR']);
            foreach ($rows as $r) {
                $out[$codes[mb_strtoupper((string) $r->ITEMNO)]] = round((float) $r->COSTAVR, 4); // the last one wins
            }
        }

        return $out;
    }

    /**
     * Starts the valuation: every item with stock gets its opening average, one opening journal books the total
     * (inventory against "ekuitas saldo awal"), and from now on every stock movement is valued.
     *
     * @param  list<string>  $sources
     * @param  array<int, float>  $overrides  item id => cost typed by Keuangan
     */
    public function start(User $user, Carbon $date, array $sources, array $overrides = []): ?AccJournal
    {
        if (Accounting::valuing()) {
            throw ValidationException::withMessages(['start' => 'Valuasi persediaan sudah dimulai pada '.Accounting::startedAt()->format('d/m/Y H:i').'.']);
        }

        return DB::transaction(function () use ($user, $date, $sources, $overrides) {
            Inventory::query()->lockForUpdate()->get(['id']); // no stock moves while the opening is written
            $rows = $this->openingRows($sources);
            $lines = [];
            foreach ($rows as $r) {
                $cost = isset($overrides[$r['item_id']]) ? max(0, (float) $overrides[$r['item_id']]) : $r['cost'];
                $source = isset($overrides[$r['item_id']]) ? 'MANUAL' : $r['source'];
                $value = round($r['qty'] * $cost, 2);
                ItemCost::updateOrCreate(['item_id' => $r['item_id']], ['qty' => $r['qty'], 'value' => $value, 'avg_cost' => round($cost, 4), 'opening_source' => $source]);
                if ($value > 0) {
                    $acc = CategoryAccounts::forItem($r['item_id'], R::INVENTORY);
                    $lines[$acc] = ($lines[$acc] ?? 0) + $value;
                }
            }
            Accounting::markStarted(now());
            $total = round(array_sum($lines), 2);
            if ($total <= 0 || ! R::id(R::OPENING_EQUITY)) {
                return null;
            }

            return $this->journals->post('OPENING', $date, 'Saldo awal nilai persediaan', [
                ...collect($lines)->map(fn ($v, $acc) => ['account_id' => (int) $acc, 'debit' => round($v, 2), 'memo' => 'Nilai persediaan saat valuasi dimulai'])->values()->all(),
                ['account_id' => R::id(R::OPENING_EQUITY), 'credit' => $total, 'memo' => 'Lawan saldo awal persediaan'],
            ], null, $user);
        });
    }

    /** A new average for an item (an opening cost that was missing or wrong): the difference is journaled. */
    public function revalue(Item $item, float $cost, User $user, string $reason): ?AccJournal
    {
        return $this->revalueMany([$item->id => $cost], $user, $reason, $item);
    }

    /**
     * New averages for many items at once (prices pasted from Excel): one REVALUE journal, a line per item on its
     * inventory account and one line for the net difference on the revaluation account.
     *
     * @param  array<int, float>  $costs  item id => new average cost per stock unit
     */
    public function revalueMany(array $costs, User $user, string $reason, ?Item $reference = null): ?AccJournal
    {
        if (! Accounting::valuing()) {
            throw ValidationException::withMessages(['cost' => 'Valuasi persediaan belum dimulai.']);
        }
        $other = R::id(R::REVALUE);
        if (! $other) {
            throw ValidationException::withMessages(['cost' => 'Isi dulu akun Selisih revaluasi di Automatic Accounts.']);
        }

        return DB::transaction(function () use ($costs, $user, $reason, $reference, $other) {
            $codes = Item::whereIn('id', array_keys($costs))->pluck('code', 'id');
            $lines = [];
            $net = 0.0;
            foreach ($costs as $itemId => $cost) {
                $cost = max(0, (float) $cost);
                $row = $this->row((int) $itemId);
                $qty = (float) $row->qty;
                $new = round($qty * $cost, 2);
                $diff = round($new - (float) $row->value, 2);
                $row->forceFill(['value' => $new, 'avg_cost' => round($cost, 4), 'opening_source' => in_array($row->opening_source, [null, 'NONE'], true) ? 'MANUAL' : $row->opening_source])->save();
                $inventory = CategoryAccounts::forItem((int) $itemId, R::INVENTORY);
                if (abs($diff) < 0.01 || ! $inventory) {
                    continue;
                }
                $memo = ($codes[$itemId] ?? "#{$itemId}").' · '.number_format($qty, 2, ',', '.').' × '.number_format($cost, 2, ',', '.');
                $lines[] = ['account_id' => $inventory, 'item_id' => (int) $itemId, 'memo' => $memo] + ($diff > 0 ? ['debit' => $diff] : ['credit' => -$diff]);
                $net += $diff;
            }
            if ($lines === []) {
                return null;
            }
            $net = round($net, 2);
            if (abs($net) >= 0.01) {
                $lines[] = ['account_id' => $other, 'memo' => 'Selisih revaluasi'] + ($net > 0 ? ['credit' => $net] : ['debit' => -$net]);
            }
            $what = count($lines) === 1 || $reference ? ($reference?->code ?? $codes->first()) : count($costs).' barang';

            return $this->journals->post('REVALUE', now(), "Revaluasi {$what}: {$reason}", $lines, $reference, $user);
        });
    }
}
