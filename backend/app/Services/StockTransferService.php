<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\Item;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Transfer Stok: goods moved from one warehouse to another.
 *   POSTED    made and moved at once: TRANSFER_OUT at the source, TRANSFER_IN at the destination (one batch)
 *   REVERSED  moved back with a reason, while the goods are still free at the destination
 * Only the free stock moves (what an Item Request holds stays). The item's total never changes, so serial numbers
 * (kept per item, not per warehouse) and StockwiseNet are untouched. An item being counted by a running Stock Opname
 * in either warehouse is not moved: the count would find it in the wrong place.
 */
class StockTransferService
{
    private const OPNAME_RUNNING = ['COUNTING', 'REVIEW', 'RECOUNT', 'WAITING_APPROVAL'];

    public function __construct(private StockLedgerService $ledger, private DocumentNumberService $numbers) {}

    /**
     * @param  array{transfer_date?:?string, from_warehouse_id:int, to_warehouse_id:int, notes?:?string, lines:list<array{item_id:int, qty:mixed, note?:?string}>}  $data
     */
    public function create(User $user, array $data): StockTransfer
    {
        $from = Warehouse::where('is_active', true)->find($data['from_warehouse_id']);
        $to = Warehouse::where('is_active', true)->find($data['to_warehouse_id']);
        if (! $from) {
            throw ValidationException::withMessages(['from_warehouse_id' => 'Gudang asal tidak ditemukan atau tidak aktif.']);
        }
        if (! $to) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang tujuan tidak ditemukan atau tidak aktif.']);
        }
        if ($from->id === $to->id) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang tujuan harus berbeda dari gudang asal.']);
        }
        $lines = collect($data['lines'] ?? [])->values();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['lines' => 'Tambahkan minimal satu barang.']);
        }
        if ($twice = $lines->pluck('item_id')->map(fn ($v) => (int) $v)->duplicates()->first()) {
            throw ValidationException::withMessages(['lines' => 'Barang '.(Item::find($twice)?->code ?? "#{$twice}").' ada dua kali: gabungkan jumlahnya.']);
        }
        $items = Item::with('unit:id,code')->whereIn('id', $lines->pluck('item_id'))->get()->keyBy('id');
        foreach ($lines as $i => $l) {
            $item = $items[(int) $l['item_id']] ?? null;
            if (! $item || ! $item->is_active || $item->product_kind === 'JASA') {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => 'Barang tidak ditemukan, tidak aktif, atau Jasa (tidak punya stok).']);
            }
            $q = str_replace(',', '.', trim((string) $l['qty']));
            if (! preg_match('/^\d+(\.\d{1,2})?$/', $q) || (float) $q <= 0) {
                throw ValidationException::withMessages(["lines.{$i}.qty" => "Jumlah {$item->code} harus lebih dari 0, paling banyak 2 angka di belakang koma."]);
            }
        }

        return DB::transaction(function () use ($user, $data, $from, $to, $lines, $items) {
            $ids = $lines->pluck('item_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
            // the stock rows of both warehouses, locked until the end
            Inventory::whereIn('warehouse_id', [$from->id, $to->id])->whereIn('item_id', $ids)->orderBy('item_id')->orderBy('warehouse_id')->lockForUpdate()->get(['id']);
            $this->refuseCounted([$from->id, $to->id], $ids, $items);
            $stock = Inventory::where('warehouse_id', $from->id)->whereIn('item_id', $ids)->get()->keyBy('item_id');
            $short = [];
            foreach ($lines as $l) {
                $item = $items[(int) $l['item_id']];
                $row = $stock[$item->id] ?? null;
                $free = round((float) ($row?->actual_qty ?? 0) - (float) ($row?->reserved_qty ?? 0), 2);
                $qty = round((float) str_replace(',', '.', (string) $l['qty']), 2);
                if ($qty > $free + 0.0001) {
                    $short[] = "{$item->code}: bebas di {$from->code} hanya ".self::num(max(0, $free)).' '.($item->unit?->code ?? '').', diminta '.self::num($qty);
                }
            }
            if ($short !== []) {
                throw ValidationException::withMessages(['lines' => 'Stok tidak cukup. '.implode('; ', $short).'.']);
            }

            $transfer = StockTransfer::create([
                'number' => $this->numbers->nextShort('TRF'), 'transfer_date' => $data['transfer_date'] ?? now()->toDateString(),
                'from_warehouse_id' => $from->id, 'to_warehouse_id' => $to->id, 'notes' => self::text($data['notes'] ?? null, 2000),
                'status' => StockTransfer::POSTED, 'created_by' => $user->id,
            ]);
            $batch = (string) Str::uuid();
            foreach ($lines as $l) {
                $qty = round((float) str_replace(',', '.', (string) $l['qty']), 2);
                $line = $transfer->lines()->create(['item_id' => (int) $l['item_id'], 'qty' => $qty, 'note' => self::text($l['note'] ?? null, 255)]);
                $this->move($transfer, $line->item_id, $qty, $from, $to, "Transfer {$transfer->number}", $user, $batch);
            }

            return $transfer->load('lines');
        });
    }

    /** POSTED → REVERSED: the goods go back, if they are still free at the destination. */
    public function reverse(StockTransfer $transfer, User $user, ?string $reason): StockTransfer
    {
        $reason = self::text($reason, 255);
        if ($reason === null) {
            throw ValidationException::withMessages(['reason' => 'Isi alasan pembatalan.']);
        }

        return DB::transaction(function () use ($transfer, $user, $reason) {
            $transfer = StockTransfer::lockForUpdate()->findOrFail($transfer->id);
            if ($transfer->status !== StockTransfer::POSTED) {
                throw ValidationException::withMessages(['status' => "{$transfer->number} sudah dibatalkan."]);
            }
            $lines = $transfer->lines()->get();
            $ids = $lines->pluck('item_id')->sort()->values()->all();
            $from = Warehouse::findOrFail($transfer->from_warehouse_id);
            $to = Warehouse::findOrFail($transfer->to_warehouse_id);
            Inventory::whereIn('warehouse_id', [$from->id, $to->id])->whereIn('item_id', $ids)->orderBy('item_id')->orderBy('warehouse_id')->lockForUpdate()->get(['id']);
            $items = Item::with('unit:id,code')->whereIn('id', $ids)->get()->keyBy('id');
            $this->refuseCounted([$from->id, $to->id], $ids, $items);
            $stock = Inventory::where('warehouse_id', $to->id)->whereIn('item_id', $ids)->get()->keyBy('item_id');
            $short = [];
            foreach ($lines as $l) {
                $row = $stock[$l->item_id] ?? null;
                $free = round((float) ($row?->actual_qty ?? 0) - (float) ($row?->reserved_qty ?? 0), 2);
                if ($l->qty > $free + 0.0001) {
                    $short[] = ($items[$l->item_id]->code ?? "#{$l->item_id}").": bebas di {$to->code} tinggal ".self::num(max(0, $free)).', perlu '.self::num($l->qty);
                }
            }
            if ($short !== []) {
                throw ValidationException::withMessages(['status' => 'Barang sudah dipakai atau dipesan di gudang tujuan, transfer tidak bisa dibatalkan. '.implode('; ', $short).'.']);
            }
            $batch = (string) Str::uuid();
            foreach ($lines as $l) {
                $this->move($transfer, $l->item_id, $l->qty, $to, $from, "Batal transfer {$transfer->number}", $user, $batch);
            }
            $transfer->update(['status' => StockTransfer::REVERSED, 'reversed_at' => now(), 'reversed_by' => $user->id, 'reverse_reason' => $reason]);

            return $transfer->refresh();
        });
    }

    /** Free stock of these items per warehouse. @return array<int, array<int, float>> item id => warehouse id => free qty */
    public static function free(array $itemIds): array
    {
        $out = [];
        foreach (Inventory::whereIn('item_id', $itemIds)->get(['item_id', 'warehouse_id', 'actual_qty', 'reserved_qty']) as $r) {
            $out[(int) $r->item_id][(int) $r->warehouse_id] = round((float) $r->actual_qty - (float) $r->reserved_qty, 2);
        }

        return $out;
    }

    private function move(StockTransfer $transfer, int $itemId, float $qty, Warehouse $out, Warehouse $in, string $note, User $user, string $batch): void
    {
        $this->ledger->record(['type' => 'TRANSFER_OUT', 'item_id' => $itemId, 'warehouse_id' => $out->id, 'qty' => $qty, 'reference' => $transfer,
            'note' => "{$note} → {$in->code}", 'created_by' => $user->id, 'batch_uuid' => $batch]);
        $this->ledger->record(['type' => 'TRANSFER_IN', 'item_id' => $itemId, 'warehouse_id' => $in->id, 'qty' => $qty, 'reference' => $transfer,
            'note' => "{$note} ← {$out->code}", 'created_by' => $user->id, 'batch_uuid' => $batch]);
    }

    /** An item a running Stock Opname counts in one of these warehouses is not moved. */
    private function refuseCounted(array $warehouseIds, array $itemIds, $items): void
    {
        $statuses = collect(self::OPNAME_RUNNING)->flatMap(fn ($s) => StockOpname::statusesFor($s))->unique()->all();
        $counted = DB::table('stock_opname_items as l')->join('stock_opnames as o', 'o.id', '=', 'l.stock_opname_id')
            ->whereIn('l.warehouse_id', $warehouseIds)->whereNull('o.accurate_itemadj_id')->whereIn('o.status', $statuses)
            ->whereIn('l.item_id', $itemIds)->get(['l.item_id', 'o.number']);
        if ($counted->isNotEmpty()) {
            throw ValidationException::withMessages(['lines' => 'Sedang dihitung Stock Opname: '.$counted->map(fn ($c) => ($items[$c->item_id]->code ?? "#{$c->item_id}")." ({$c->number})")->unique()->take(5)->implode(', ').'. Selesaikan opnamenya dulu.']);
        }
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }

    private static function text(mixed $v, int $max): ?string
    {
        $t = trim((string) $v);

        return $t === '' ? null : mb_substr($t, 0, $max);
    }
}
