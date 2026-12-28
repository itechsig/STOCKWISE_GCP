<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\Item;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\Ri;
use App\Models\User;
use App\Services\Inventory\StockLedgerService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Tracking\TrackingPhotoService;
use App\Support\RiSerials;
use App\Support\SchemaCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Retur Pembelian: goods received on an RI go back to the vendor.
 *   DIBUAT    made from an RI — which lines, how many (never more than received
 *             minus what other returns already took), why, and how the vendor settles it
 *   DIKIRIM   sent back to the vendor (optional photo of the shipment): the goods leave the stock here,
 *             an item with serial numbers with the serials of the units going back
 *   SELESAI   the vendor replaced the goods (GANTI_BARANG) or credited them (POTONG_TAGIHAN)
 *   DIBATALKAN only before it is sent
 * STOCKWISE only: nothing is written to Accurate.
 */
class PurchaseReturnService
{
    public const PHOTO_ENTITY = 'purchase_return';

    public const STATUS_LABELS = ['DIBUAT' => 'Belum dikirim', 'DIKIRIM' => 'Dikirim ke vendor', 'SELESAI' => 'Selesai', 'DIBATALKAN' => 'Dibatalkan'];

    public const RESOLUTION_LABELS = ['GANTI_BARANG' => 'Ganti barang', 'POTONG_TAGIHAN' => 'Potong tagihan'];

    public function __construct(private DocumentNumberService $numbers, private TrackingPhotoService $photos) {}

    /**
     * Lines of an RI with how much can still be returned.
     *
     * @return Collection<int, array{ri_id:int,kode_barang:?string,deskripsi_barang:?string,satuan:?string,harga_satuan:float,received:float,returned:float,returnable:float}>
     */
    public function riLines(string $noRi, ?int $exceptReturnId = null): Collection
    {
        $lines = Ri::where('no_ri', $noRi)->orderBy('id')->get();
        $taken = PurchaseReturnLine::query()
            ->whereIn('ri_id', $lines->pluck('id'))
            ->whereHas('purchaseReturn', fn ($q) => $q->where('status', '!=', 'DIBATALKAN')
                ->when($exceptReturnId, fn ($q) => $q->where('id', '!=', $exceptReturnId)))
            ->selectRaw('ri_id, SUM(qty) as qty')->groupBy('ri_id')->pluck('qty', 'ri_id');

        return $lines->map(fn (Ri $r) => [
            'ri_id' => $r->id, 'kode_barang' => $r->kode_barang, 'deskripsi_barang' => $r->deskripsi_barang, 'satuan' => $r->satuan,
            'harga_satuan' => (float) $r->harga_satuan, 'received' => (float) $r->kuantitas, 'returned' => (float) ($taken[$r->id] ?? 0),
            'returnable' => max(0, round((float) $r->kuantitas - (float) ($taken[$r->id] ?? 0), 2)),
        ])->values();
    }

    /**
     * @param  array{no_ri:string,tgl_retur?:?string,resolution?:?string,reason:string,note?:?string,photo?:?string,lines:list<array{ri_id:int,qty:float}>}  $data
     */
    public function create(User $user, array $data): PurchaseReturn
    {
        $made = DB::transaction(function () use ($user, $data) {
            // lock the RI's lines so two returns can't both take the last unit
            $ri = Ri::where('no_ri', $data['no_ri'])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($ri->isEmpty()) {
                throw ValidationException::withMessages(['no_ri' => 'RI tidak ditemukan.']);
            }
            $available = $this->riLines($data['no_ri'])->keyBy('ri_id');
            $wanted = collect($data['lines'])->filter(fn ($l) => (float) $l['qty'] > 0);
            if ($wanted->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Pilih minimal satu barang yang diretur.']);
            }
            foreach ($wanted as $i => $l) {
                $a = $available[$l['ri_id']] ?? null;
                if (! $a) {
                    throw ValidationException::withMessages(["lines.{$i}.ri_id" => 'Barang ini bukan bagian dari RI tersebut.']);
                }
                if ((float) $l['qty'] > $a['returnable'] + 0.0001) {
                    throw ValidationException::withMessages(["lines.{$i}.qty" => "Jumlah retur {$a['deskripsi_barang']} maksimal ".rtrim(rtrim(number_format($a['returnable'], 2, '.', ''), '0'), '.')." {$a['satuan']}."]);
                }
            }
            $first = $ri->first();
            $date = $data['tgl_retur'] ?? \App\Support\DocDate::today();
            if ($first->tgl_ri && $date < $first->tgl_ri->toDateString()) {
                throw ValidationException::withMessages(['tgl_retur' => 'Tanggal retur tidak boleh sebelum tanggal RI ('.$first->tgl_ri->format('d/m/Y').').']);
            }
            $return = PurchaseReturn::create([
                'number' => $this->numbers->nextShort('RTR'),
                'tgl_retur' => $date,
                'no_ri' => $data['no_ri'],
                'no_po' => $ri->pluck('no_po')->filter()->first(),
                'vendor' => $first->vendor,
                'vendor_id' => $first->vendor_id,
                'resolution' => $data['resolution'] ?? 'GANTI_BARANG',
                'reason' => mb_substr(trim($data['reason']), 0, 255),
                'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
                'status' => 'DIBUAT',
                'created_by' => $user->id,
            ]);
            foreach ($wanted as $l) {
                $r = $ri[$l['ri_id']];
                $return->lines()->create([
                    'ri_id' => $r->id, 'kode_barang' => $r->kode_barang, 'deskripsi_barang' => $r->deskripsi_barang,
                    'qty' => round((float) $l['qty'], 2), 'satuan' => $r->satuan, 'harga_satuan' => $r->harga_satuan, 'ri_qty' => $r->kuantitas,
                ]);
            }
            if (filled($data['photo'] ?? null)) {
                $this->photos->putDataUrl(self::PHOTO_ENTITY, $return->id, 'barang', $data['photo'], 'foto-barang', $user->id);
            }

            return $return;
        });

        NotificationDispatcher::toPermission('purchase_return.view', 'purchase', 'info', "Retur pembelian {$made->number}",
            "Ke {$made->vendor}: {$made->reason}", "/purchase-returns/{$made->id}", $user->id);

        return $made;
    }

    /**
     * What a returned line takes out of the stock, in the item's own unit; null when it never was stock
     * (not a Master Produk item, a Jasa, or used goods back).
     *
     * @return array{item:Item, qty:float}|null
     */
    public static function stockOut(PurchaseReturnLine $line): ?array
    {
        $item = filled($line->kode_barang) ? Item::with('unit:id,code')->where('code', $line->kode_barang)->first() : null;
        $ri = $line->ri_id ? Ri::find($line->ri_id) : null;
        if (! $item || $item->product_kind === 'JASA' || $ri?->sumber === 'BEKAS') {
            return null;
        }
        // what the receipt made in stock, for the part going back (1 of 5 BOX that made 10 PCS: 2)
        $made = $ri && ReceiptConversion::ready() && $ri->stock_qty !== null && (float) $ri->kuantitas > 0;
        $qty = $made ? UomConverter::roundDec(bcdiv(bcmul(UomConverter::dec($line->qty), UomConverter::dec($ri->stock_qty), 8), UomConverter::dec($ri->kuantitas), 8), 2)
            : UomConverter::baseQty($line->qty, $ri?->unit_ratio ?? 1);

        return ['item' => $item, 'qty' => (float) $qty];
    }

    /** The goods leave the stock: from the warehouses with the most free stock (never what is held for a request). */
    private function issue(PurchaseReturn $return, User $user, array $serials): void
    {
        $out = $return->lines()->orderBy('id')->get()->map(fn ($l) => [$l, self::stockOut($l)])->filter(fn ($x) => $x[1] && $x[1]['qty'] > 0);
        SerialStock::lock($out->filter(fn ($x) => $x[1]['item']->manage_sn)->map(fn ($x) => $x[1]['item']->code)->unique()->values()->all());
        foreach ($out as [$line, ['item' => $item, 'qty' => $qty]]) {
            // the warehouse the receipt put them in first, then the ones with the most free stock
            $home = SchemaCache::hasColumn('ri', 'warehouse_id') && $line->ri_id ? (int) Ri::whereKey($line->ri_id)->value('warehouse_id') : 0;
            $rows = Inventory::where('item_id', $item->id)->orderBy('id')->lockForUpdate()->get()
                ->sortByDesc(fn ($i) => [(int) $i->warehouse_id === $home ? 1 : 0, (float) $i->actual_qty - (float) $i->reserved_qty]);
            $free = round($rows->sum(fn ($i) => max(0, (float) $i->actual_qty - (float) $i->reserved_qty)), 2);
            if ($qty > $free + 0.0001) {
                $n = fn (float $v) => rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
                throw ValidationException::withMessages(['stock' => "Stok {$item->description} yang bebas hanya {$n($free)} {$item->unit?->code}, tidak cukup untuk retur {$n($qty)}."]);
            }
            if ($item->manage_sn && SchemaCache::hasColumn('purchase_return_lines', 'serials')) {
                $picked = app(SerialStock::class)->pick($item->code, $qty, $serials[$line->id] ?? [], null, "serials.{$line->id}", allowTyped: true);
                $line->update(['serials' => RiSerials::join($picked)]);
            }
            $left = $qty;
            foreach ($rows as $inv) {
                $take = round(min($left, (float) $inv->actual_qty - (float) $inv->reserved_qty), 2);
                if ($take <= 0) {
                    continue;
                }
                app(StockLedgerService::class)->record(['type' => 'RETURN_OUT', 'item_id' => $item->id, 'warehouse_id' => $inv->warehouse_id, 'qty' => $take,
                    'reference' => $return, 'note' => mb_substr("Retur {$return->number} ke {$return->vendor} · RI {$return->no_ri}", 0, 255), 'created_by' => $user->id]);
                $left = round($left - $take, 2);
            }
        }
    }

    /**
     * DIBUAT → DIKIRIM: the goods left for the vendor.
     *
     * @param  array<int, list<string>>  $serials  return line id => the serials of the units going back
     */
    public function send(PurchaseReturn $return, User $user, ?string $note, ?string $photo, array $serials = []): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $user, $note, $photo, $serials) {
            $return = PurchaseReturn::lockForUpdate()->findOrFail($return->id);
            $this->expect($return, 'DIBUAT', 'Retur ini sudah '.self::STATUS_LABELS[$return->status].'.');
            $this->issue($return, $user, $serials);
            if (filled($photo)) {
                $this->photos->putDataUrl(self::PHOTO_ENTITY, $return->id, 'kirim', $photo, 'bukti-kirim', $user->id);
            }
            $return->update(['status' => 'DIKIRIM', 'sent_at' => now(), 'sent_by' => $user->id, 'sent_note' => filled($note) ? mb_substr(trim($note), 0, 255) : null]);

            return $return;
        });
    }

    /** How much of each returned line the vendor already replaced, in the line's unit. @return Collection<int, float> line id => qty */
    public static function replacedQty(iterable $lineIds): Collection
    {
        return SchemaCache::hasColumn('ri', 'purchase_return_line_id')
            ? Ri::whereIn('purchase_return_line_id', $lineIds)->selectRaw('purchase_return_line_id, SUM(kuantitas) as qty')->groupBy('purchase_return_line_id')->pluck('qty', 'purchase_return_line_id')->map(fn ($q) => (float) $q)
            : collect();
    }

    /** The returned line a receipt of $qty replaces: sent to the vendor, and no more than what is still to come. */
    public function replaceable(int $lineId, mixed $qty, ?string $unit, bool $lock = false): PurchaseReturnLine
    {
        $line = SchemaCache::hasColumn('ri', 'purchase_return_line_id') ? PurchaseReturnLine::find($lineId) : null;
        if (! $line) {
            throw ValidationException::withMessages(['purchase_return_line_id' => 'Barang retur ini tidak ditemukan.']);
        }
        $return = PurchaseReturn::when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($line->purchase_return_id);
        $this->expect($return, 'DIKIRIM', $return->status === 'DIBUAT' ? 'Tandai dikirim ke vendor dulu.' : 'Retur ini sudah '.self::STATUS_LABELS[$return->status].'.');
        $left = round((float) $line->qty - (self::replacedQty([$line->id])[$line->id] ?? 0), 2);
        if ((float) $qty > $left + 0.0001) {
            throw ValidationException::withMessages(['kuantitas' => "Pengganti yang belum datang tinggal {$left} {$line->satuan}."]);
        }

        return $line->setRelation('purchaseReturn', $return);
    }

    /** A replacement came in: the return is done once every line is replaced in full. */
    public function replaced(PurchaseReturnLine $line, User $user): void
    {
        $return = PurchaseReturn::with('lines')->findOrFail($line->purchase_return_id);
        $got = self::replacedQty($return->lines->pluck('id'));
        if ($return->lines->every(fn ($l) => ($got[$l->id] ?? 0) + 0.0001 >= (float) $l->qty)) {
            $this->resolve($return, $user, Ri::whereIn('purchase_return_line_id', $return->lines->pluck('id'))->orderBy('id')->pluck('no_ri')->unique()->implode(', '), 'Diganti barang baru');
        }
    }

    /** DIKIRIM → SELESAI: replaced (with the new RI number) or credited (with the credit note number). */
    public function resolve(PurchaseReturn $return, User $user, ?string $ref, ?string $note): PurchaseReturn
    {
        return DB::transaction(function () use ($return, $user, $ref, $note) {
            $return = PurchaseReturn::lockForUpdate()->findOrFail($return->id);
            $this->expect($return, 'DIKIRIM', $return->status === 'DIBUAT' ? 'Tandai dikirim ke vendor dulu.' : 'Retur ini sudah '.self::STATUS_LABELS[$return->status].'.');
            $return->update([
                'status' => 'SELESAI', 'resolved_at' => now(), 'resolved_by' => $user->id,
                'resolution_ref' => filled($ref) ? mb_substr(trim($ref), 0, 100) : null,
                'resolution_note' => filled($note) ? mb_substr(trim($note), 0, 255) : null,
            ]);

            return $return;
        });
    }

    public function cancel(PurchaseReturn $return): PurchaseReturn
    {
        $this->expect($return, 'DIBUAT', 'Retur yang sudah dikirim ke vendor tidak bisa dibatalkan.');
        $return->update(['status' => 'DIBATALKAN', 'cancelled_at' => now()]);

        return $return;
    }

    private function expect(PurchaseReturn $return, string $status, string $message): void
    {
        if ($return->status !== $status) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }
}
