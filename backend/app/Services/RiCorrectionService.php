<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturnLine;
use App\Models\Ri;
use App\Models\RiCorrection;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\RiSerials;
use App\Support\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Koreksi RI: a receipt line written wrong gets another quantity, or is cancelled (quantity 0).
 *   PENDING   asked by the warehouse (ri.correct) with a reason; nothing changes yet
 *   APPROVED  somebody else with ri.correct_approve approved it: the RI line, the stock (RI_CORRECTION_IN / _OUT),
 *             the PO's received quantity and the serial numbers change together
 *   REJECTED  with a reason;  CANCELLED  withdrawn by who asked
 * The line keeps its row (quantity 0 when cancelled): whatever adds up receipts stays right. Not corrected here: a
 * receipt from Accurate, used goods back (BEKAS), an MO leftover, a return's replacement, a line counted in packages
 * (only cancelled), or below what was already returned to the vendor.
 */
class RiCorrectionService
{
    public const COUNTED = [ReceiptConversion::VARIABLE, ReceiptConversion::MANUAL];

    public function __construct(private StockLedgerService $ledger) {}

    /**
     * @param  array{qty:mixed, stock_qty?:mixed, serials_remove?:list<string>, serials_add?:list<string>, reason:string}  $data
     */
    public function request(User $user, Ri $ri, array $data): RiCorrection
    {
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Isi alasan koreksi.']);
        }

        return DB::transaction(function () use ($user, $ri, $data, $reason) {
            $ri = Ri::lockForUpdate()->findOrFail($ri->id);
            if (RiCorrection::where('ri_id', $ri->id)->where('status', RiCorrection::PENDING)->exists()) {
                throw ValidationException::withMessages(['ri' => 'RI ini sudah punya koreksi yang menunggu persetujuan.']);
            }
            $plan = $this->plan($ri, $data['qty'] ?? null, $data['stock_qty'] ?? null, $data['serials_remove'] ?? [], $data['serials_add'] ?? []);
            $c = RiCorrection::create([
                'ri_id' => $ri->id, 'no_ri' => $ri->no_ri, 'old_qty' => $plan['old_qty'], 'new_qty' => $plan['new_qty'],
                'old_stock_qty' => $plan['old_stock'], 'new_stock_qty' => $plan['new_stock'],
                'serials_remove' => $plan['remove'] ? RiSerials::join($plan['remove']) : null, 'serials_add' => $plan['add'] ? RiSerials::join($plan['add']) : null,
                'reason' => mb_substr($reason, 0, 500), 'status' => RiCorrection::PENDING, 'requested_by' => $user->id,
            ]);
            $what = (float) $plan['new_qty'] === 0.0 ? 'pembatalan' : 'koreksi';
            NotificationDispatcher::toPermission('ri.correct_approve', 'ri', 'info', "RI {$ri->no_ri} menunggu persetujuan {$what}",
                "{$user->name}: {$ri->deskripsi_barang} ".self::num($plan['old_qty']).' → '.self::num($plan['new_qty'])." {$ri->satuan}. {$reason}", "/approvals?sel=RIC-{$c->id}", $user->id);

            return $c;
        });
    }

    /** Approved: everything changes now, or nothing (the stock may have moved since it was asked). */
    public function approve(RiCorrection $c, User $user, ?string $note): RiCorrection
    {
        return DB::transaction(function () use ($c, $user, $note) {
            $c = $this->pending($c, $user);
            $ri = Ri::lockForUpdate()->findOrFail($c->ri_id);
            $item = filled($ri->kode_barang) && $ri->sumber !== 'BEKAS' ? Item::where('code', $ri->kode_barang)->first() : null;
            if ($item?->manage_sn) {
                SerialStock::lock([$item->code]);
            }
            $plan = $this->plan($ri, $c->new_qty, $c->new_stock_qty, RiSerials::split($c->serials_remove), RiSerials::split($c->serials_add), $c->old_qty);
            $label = "Koreksi RI {$ri->no_ri}";

            // 1. the stock: what the line put in becomes what really came
            $delta = round((float) ($plan['new_stock'] ?? 0) - (float) ($plan['old_stock'] ?? 0), 2);
            if ($item && $item->product_kind !== 'JASA' && abs($delta) >= 0.005) {
                $delta > 0 ? $this->put($item, $ri, $delta, $label, $user) : $this->take($item, $ri, -$delta, $label, $user);
            }
            // 2. the PO line's received quantity
            if ($ri->accurate_po_item_id && ($line = PurchaseOrderItem::lockForUpdate()->find($ri->accurate_po_item_id))) {
                $got = round((float) $line->qty_received + (float) $plan['new_qty'] - (float) $plan['old_qty'], 2);
                $line->update(['qty_received' => max(0, $got), 'line_status' => $got + 0.0001 >= (float) $line->qty ? 'RECEIVED' : ($got > 0 ? 'PARTIAL_RECEIVED' : 'PENDING')]);
                $po = PurchaseOrder::lockForUpdate()->find($line->purchase_order_id);
                if ($po) {
                    $open = $po->items()->whereColumn('qty_received', '<', 'qty')->exists();
                    $any = $po->items()->where('qty_received', '>', 0)->exists();
                    $po->update(['status' => ! $open ? 'RECEIVED' : ($any ? 'PARTIAL_RECEIVED' : 'DIBELI')]);
                }
            }
            // 3. the line itself
            $ri->update(['kuantitas' => $plan['new_qty'], 'no_seri' => $plan['serials'] ? RiSerials::join($plan['serials']) : ($plan['touched_serials'] ? null : $ri->no_seri)]
                + (SchemaCache::hasColumn('ri', 'stock_qty') && $ri->stock_qty !== null ? ['stock_qty' => $plan['new_stock']] : []));

            $c->update(['status' => RiCorrection::APPROVED, 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => self::text($note)]);
            NotificationDispatcher::toUser($c->requested_by, 'ri', 'success', "Koreksi RI {$ri->no_ri} disetujui",
                "{$ri->deskripsi_barang}: ".self::num($plan['old_qty']).' → '.self::num($plan['new_qty'])." {$ri->satuan}.", "/ri/{$ri->id}");

            return $c->refresh();
        });
    }

    public function reject(RiCorrection $c, User $user, ?string $reason): RiCorrection
    {
        $reason = self::text($reason);
        if ($reason === null) {
            throw ValidationException::withMessages(['reason' => 'Isi alasan penolakan.']);
        }

        return DB::transaction(function () use ($c, $user, $reason) {
            $c = $this->pending($c, $user);
            $c->update(['status' => RiCorrection::REJECTED, 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $reason]);
            NotificationDispatcher::toUser($c->requested_by, 'ri', 'warning', "Koreksi RI {$c->no_ri} ditolak", "{$user->name}: {$reason}", "/ri/{$c->ri_id}");

            return $c->refresh();
        });
    }

    /** Withdrawn by who asked it, while it waits. */
    public function cancel(RiCorrection $c, User $user): RiCorrection
    {
        return DB::transaction(function () use ($c, $user) {
            $c = RiCorrection::lockForUpdate()->findOrFail($c->id);
            if ($c->status !== RiCorrection::PENDING) {
                throw ValidationException::withMessages(['status' => 'Koreksi ini sudah diputuskan.']);
            }
            if ((int) $c->requested_by !== (int) $user->id) {
                throw ValidationException::withMessages(['status' => 'Hanya yang mengajukan yang bisa menarik koreksi ini.']);
            }
            $c->update(['status' => RiCorrection::CANCELLED, 'decided_by' => $user->id, 'decided_at' => now()]);

            return $c->refresh();
        });
    }

    /** Whether $user may decide $c: the permission, and never their own request. */
    public static function canDecide(User $user, RiCorrection $c): bool
    {
        return $c->status === RiCorrection::PENDING && $user->hasPermission('ri.correct_approve') && (int) $c->requested_by !== (int) $user->id;
    }

    /** Why this line cannot be corrected at all; null when it can. */
    public static function refusal(Ri $ri): ?string
    {
        return match (true) {
            $ri->accurate_apinvoice_id !== null || $ri->created_by === null => 'RI dari Accurate: koreksi di Accurate.',
            $ri->sumber === 'BEKAS' => 'Pengembalian bekas tidak dikoreksi di sini.',
            $ri->sumber === 'MO' => 'Sisa material MO: koreksi lewat MO-nya.',
            SchemaCache::hasColumn('ri', 'purchase_return_line_id') && $ri->purchase_return_line_id !== null => 'RI pengganti retur tidak bisa dikoreksi.',
            default => null,
        };
    }

    /**
     * What the correction would make of the line, or why it cannot.
     *
     * @return array{old_qty:float, new_qty:float, old_stock:?float, new_stock:?float, remove:list<string>, add:list<string>, serials:list<string>, touched_serials:bool}
     */
    private function plan(Ri $ri, mixed $qty, mixed $stockQty, array $remove, array $add, mixed $expectOld = null): array
    {
        if ($why = self::refusal($ri)) {
            throw ValidationException::withMessages(['ri' => $why]);
        }
        $old = round((float) $ri->kuantitas, 2);
        if ($expectOld !== null && abs($old - (float) $expectOld) >= 0.005) {
            throw ValidationException::withMessages(['ri' => 'Jumlah RI sudah berubah sejak koreksi diajukan. Tolak, lalu ajukan lagi.']);
        }
        $q = str_replace(',', '.', trim((string) $qty));
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $q)) {
            throw ValidationException::withMessages(['qty' => 'Jumlah baru 0 atau lebih, paling banyak 2 angka di belakang koma (0 = batalkan).']);
        }
        $new = round((float) $q, 2);

        // what the line made in stock, before and after
        $ratio = (float) ($ri->unit_ratio ?? 1) ?: 1.0;
        $oldStock = $ri->stock_qty !== null ? round((float) $ri->stock_qty, 2) : round($old * $ratio, 2);
        $counted = in_array($ri->conversion_mode, self::COUNTED, true);
        if ($new === 0.0) {
            $newStock = 0.0;
        } elseif ($counted) {
            $s = str_replace(',', '.', trim((string) $stockQty));
            if (! preg_match('/^\d+(\.\d{1,2})?$/', $s) || (float) $s <= 0) {
                throw ValidationException::withMessages(['stock_qty' => "Baris ini dihitung saat diterima: isi hasil hitung baru dalam {$ri->base_satuan}."]);
            }
            $newStock = round((float) $s, 2);
        } else {
            $newStock = round($new * $ratio, 2);
        }
        if ($new === $old && abs($newStock - $oldStock) < 0.005 && $remove === [] && $add === []) {
            throw ValidationException::withMessages(['qty' => 'Tidak ada yang berubah.']);
        }
        if ($new > 0 && ReceiptConversion::ready() && $ri->packages()->exists()) {
            throw ValidationException::withMessages(['qty' => 'Baris ini dihitung per kemasan: hanya bisa dibatalkan (jumlah 0), lalu terima ulang dengan RI baru.']);
        }

        // never below what already went back to the vendor
        $returned = (float) PurchaseReturnLine::where('ri_id', $ri->id)->whereHas('purchaseReturn', fn ($r) => $r->where('status', '!=', 'DIBATALKAN'))->sum('qty');
        if ($new + 0.0001 < $returned) {
            throw ValidationException::withMessages(['qty' => self::num($returned)." {$ri->satuan} dari baris ini sudah diretur ke vendor: jumlah baru tidak boleh kurang dari itu."]);
        }
        // a PO line: never more than ordered
        if ($ri->accurate_po_item_id && ($line = PurchaseOrderItem::with('purchaseOrder:id,status')->find($ri->accurate_po_item_id))) {
            if (in_array($line->purchaseOrder?->status, ['CLOSED', 'CANCELLED'], true)) {
                throw ValidationException::withMessages(['ri' => 'PO-nya sudah ditutup / dibatalkan.']);
            }
            $max = round((float) $line->qty - ((float) $line->qty_received - $old), 2);
            if ($new > $max + 0.0001) {
                throw ValidationException::withMessages(['qty' => 'PO ini memesan '.self::num((float) $line->qty).", paling banyak {$this->num($max)} {$ri->satuan} untuk baris ini."]);
            }
        }

        // serial numbers: one per unit in stock
        $item = filled($ri->kode_barang) ? Item::where('code', $ri->kode_barang)->first() : null;
        $had = RiSerials::split($ri->no_seri);
        $remove = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $remove), fn ($s) => $s !== ''));
        $add = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $add), fn ($s) => $s !== ''));
        $key = fn (string $s) => SerialStock::key($s);
        $hadKeys = array_map($key, $had);
        if ($bad = array_values(array_filter($remove, fn ($s) => ! in_array($key($s), $hadKeys, true)))) {
            throw ValidationException::withMessages(['serials_remove' => 'Nomor seri bukan dari RI ini: '.implode(', ', array_slice($bad, 0, 5)).'.']);
        }
        $removeKeys = array_map($key, $remove);
        $kept = array_values(array_filter($had, fn ($s) => ! in_array($key($s), $removeKeys, true)));
        if ($twice = RiSerials::firstRepeated($remove) ?? RiSerials::firstRepeated([...$kept, ...$add])) {
            throw ValidationException::withMessages(['serials_add' => "Nomor seri {$twice} ditulis lebih dari sekali atau sudah ada di RI ini."]);
        }
        $serials = [...$kept, ...$add];
        $touched = $remove !== [] || $add !== [];
        if ($item?->manage_sn && ($had !== [] || $add !== [])) {
            // a cancelled line takes all its serials away
            if ($new === 0.0 && $serials !== []) {
                throw ValidationException::withMessages(['serials_remove' => 'Baris dibatalkan: semua nomor serinya ikut dihapus. Centang semuanya.']);
            }
            $units = (int) round($newStock);
            if ($new > 0 && (abs($newStock - $units) > 0.0001 || count($serials) !== $units)) {
                throw ValidationException::withMessages(['serials_remove' => "{$item->code} memakai nomor seri: setelah koreksi harus ada {$this->num($newStock)} nomor seri (sekarang ".count($serials).'). Hapus atau tambahkan nomor serinya.']);
            }
            if ($remove !== []) {
                $free = array_map(fn ($r) => $key($r['serial']), app(SerialStock::class)->available($item->code));
                if ($gone = array_values(array_filter($remove, fn ($s) => ! in_array($key($s), $free, true)))) {
                    throw ValidationException::withMessages(['serials_remove' => 'Nomor seri sudah keluar atau sedang dipesan, tidak bisa dihapus dari RI: '.implode(', ', array_slice($gone, 0, 5)).'.']);
                }
            }
            if ($add !== []) {
                app(SerialStock::class)->checkReceived($item, $add, $ri->deskripsi_barang);
            }
        }

        return ['old_qty' => $old, 'new_qty' => $new, 'old_stock' => $oldStock, 'new_stock' => $newStock, 'remove' => $remove, 'add' => $add, 'serials' => $serials, 'touched_serials' => $touched];
    }

    /** More came in: into the receipt's warehouse (else the first active one). */
    private function put(Item $item, Ri $ri, float $qty, string $note, User $user): void
    {
        $wh = (SchemaCache::hasColumn('ri', 'warehouse_id') ? $ri->warehouse_id : null) ?? Warehouse::where('is_active', true)->orderBy('id')->value('id') ?? Warehouse::query()->orderBy('id')->value('id');
        $this->ledger->record(['type' => 'RI_CORRECTION_IN', 'item_id' => $item->id, 'warehouse_id' => (int) $wh, 'qty' => $qty, 'reference' => $ri, 'note' => $note, 'created_by' => $user->id]);
    }

    /** Less came in: out of the receipt's warehouse first, then those with the most free stock (never what is held). */
    private function take(Item $item, Ri $ri, float $qty, string $note, User $user): void
    {
        $home = SchemaCache::hasColumn('ri', 'warehouse_id') ? (int) $ri->warehouse_id : 0;
        $rows = Inventory::where('item_id', $item->id)->orderBy('id')->lockForUpdate()->get()
            ->sortByDesc(fn ($i) => [(int) $i->warehouse_id === $home ? 1 : 0, (float) $i->actual_qty - (float) $i->reserved_qty]);
        $free = round($rows->sum(fn ($i) => max(0, (float) $i->actual_qty - (float) $i->reserved_qty)), 2);
        if ($qty > $free + 0.0001) {
            throw ValidationException::withMessages(['stock' => "Stok {$item->code} yang bebas tinggal ".self::num($free).' '.($ri->base_satuan ?: $ri->satuan).', koreksi mengurangi '.self::num($qty).'. Barangnya sudah dipakai atau dipesan.']);
        }
        $left = $qty;
        foreach ($rows as $inv) {
            $part = round(min($left, (float) $inv->actual_qty - (float) $inv->reserved_qty), 2);
            if ($part <= 0) {
                continue;
            }
            $this->ledger->record(['type' => 'RI_CORRECTION_OUT', 'item_id' => $item->id, 'warehouse_id' => $inv->warehouse_id, 'qty' => $part, 'reference' => $ri, 'note' => $note, 'created_by' => $user->id]);
            $left = round($left - $part, 2);
            if ($left <= 0) {
                break;
            }
        }
    }

    private function pending(RiCorrection $c, User $user): RiCorrection
    {
        $c = RiCorrection::lockForUpdate()->findOrFail($c->id);
        if ($c->status !== RiCorrection::PENDING) {
            throw ValidationException::withMessages(['status' => 'Koreksi ini sudah diputuskan.']);
        }
        if (! self::canDecide($user, $c)) {
            throw ValidationException::withMessages(['status' => 'Koreksi tidak bisa disetujui / ditolak oleh yang mengajukannya.']);
        }

        return $c;
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }

    private static function text(mixed $v): ?string
    {
        $t = trim((string) $v);

        return $t === '' ? null : mb_substr($t, 0, 500);
    }
}
