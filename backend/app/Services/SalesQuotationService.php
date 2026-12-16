<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Item;
use App\Models\SalesInformation;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationLine;
use App\Models\Unit;
use App\Models\User;
use App\Services\Mrp\MrpQty;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sales Quotation, as in Odoo Sales, with the Direktur's approval of prices and terms:
 *
 *   create / update   DRAFT (or REVISION) — Sales edits; lines are Product Master items, or text lines (services,
 *                     special descriptions) that never touch stock
 *   submit            → WAITING: locked, the Direktur is told
 *   decide            the Direktur: APPROVE (frozen, its content hashed) / REJECT / REVISION (back to Sales)
 *   respond           the customer accepts, asks changes or declines (Quotation Link, or recorded by Sales)
 *   checkPo           Sales records the customer's PO against the approved version: any difference is listed and
 *                     blocks the order until a revision is approved
 *   confirm           approved + PO verified → ONE Sales Order (SalesOrderService::fromQuotation), or, for a
 *                     revision of an already confirmed quotation, the revision is applied to that order
 *   revise            an approved / rejected / confirmed version is never edited: a new version (revision + 1)
 *                     is drafted with a reason; the older one is SUPERSEDED once the new one is approved
 *
 * One quotation (all its versions) makes at most one Sales Order. Nothing here moves stock.
 */
class SalesQuotationService
{
    public const DOC = 'SQ';

    public const RESPONSES = ['ACCEPTED' => 'Diterima', 'CHANGES' => 'Minta perubahan', 'DECLINED' => 'Ditolak'];

    public function __construct(private readonly DocumentNumberService $numbers, private readonly UomConverter $uom) {}

    // ------------------------------------------------------------------ draft

    public function create(User $user, array $data): SalesQuotation
    {
        [$head, $lines] = $this->values($data);

        return DB::transaction(function () use ($user, $head, $lines) {
            $q = SalesQuotation::create($head + ['number' => $this->numbers->nextShort(self::DOC), 'revision' => 0, 'status' => 'DRAFT',
                'created_by' => $user->id, 'responsible_id' => $user->id]);
            $q->update(['root_id' => $q->id]);
            $q->lines()->createMany($lines);
            $this->log($q, 'CREATED', $user, null, 'DRAFT', null);

            return $q->refresh();
        });
    }

    public function update(SalesQuotation $q, User $user, array $data): SalesQuotation
    {
        [$head, $lines] = $this->values($data);

        return DB::transaction(function () use ($q, $user, $head, $lines) {
            $q = $this->locked($q, SalesQuotation::EDITABLE, 'Quotation ini sudah diajukan atau disetujui: buat revisi untuk mengubahnya.');
            if ((int) $head['customer_id'] !== (int) $q->customer_id && $q->revision > 0) {
                throw ValidationException::withMessages(['customer_id' => 'Pelanggan revisi harus sama dengan quotation awalnya.']);
            }
            $before = $q->total;
            $q->update($head);
            $q->lines()->delete();
            $q->lines()->createMany($lines);
            $this->log($q, 'UPDATED', $user, null, null, (float) $before !== (float) $q->total ? 'Total '.$this->rp($before).' → '.$this->rp($q->total) : null);

            return $q->refresh();
        });
    }

    public function submit(SalesQuotation $q, User $user, ?string $note): SalesQuotation
    {
        return DB::transaction(function () use ($q, $user, $note) {
            $q = $this->locked($q, SalesQuotation::EDITABLE, 'Quotation ini sudah diajukan.');
            if ($q->lines()->count() === 0) {
                throw ValidationException::withMessages(['lines' => 'Quotation belum punya baris.']);
            }
            if ($q->valid_until->toDateString() < $this->today()) {
                throw ValidationException::withMessages(['valid_until' => 'Masa berlaku quotation sudah lewat. Ubah tanggal berlakunya.']);
            }
            $from = $q->status;
            $q->update(['status' => 'WAITING', 'submitted_at' => now(), 'submitted_by' => $user->id]);
            $this->log($q, 'SUBMITTED', $user, $from, 'WAITING', $this->text($note, 500));
            $this->tell(fn () => NotificationDispatcher::toPermission('sq.approve', 'sales', 'info', "{$q->label()} menunggu approval Direktur",
                "{$user->name} mengajukan quotation {$q->customer_name} · {$this->rp($q->total)}.", "/sales-quotations/{$q->id}", $user->id));

            return $q->refresh();
        });
    }

    // ------------------------------------------------------------------ the Direktur

    /** APPROVE / REJECT / REVISION (a note is needed for the last two). */
    public function decide(SalesQuotation $q, User $user, string $action, ?string $note): SalesQuotation
    {
        $note = $this->text($note, 500);
        if ($action !== 'APPROVE' && $note === null) {
            throw ValidationException::withMessages(['note' => $action === 'REJECT' ? 'Isi alasan penolakan.' : 'Tulis apa yang harus direvisi.']);
        }

        return DB::transaction(function () use ($q, $user, $action, $note) {
            $q = $this->locked($q, ['WAITING'], 'Quotation ini tidak sedang menunggu approval.');
            $to = ['APPROVE' => 'APPROVED', 'REJECT' => 'REJECTED', 'REVISION' => 'REVISION'][$action];
            $set = ['status' => $to, 'decision' => $to, 'decision_note' => $note, 'decided_at' => now(), 'decided_by' => $user->id];
            if ($to === 'APPROVED') {
                $set += ['approved_at' => now(), 'approved_by' => $user->id, 'approved_hash' => $this->hash($q)];
            }
            $q->update($set);
            $this->log($q, $to === 'APPROVED' ? 'APPROVED' : ($to === 'REJECTED' ? 'REJECTED' : 'REVISION_REQUESTED'), $user, 'WAITING', $to, $note);
            if ($previous = $this->previous($q)) {
                if ($to === 'APPROVED') {
                    // the newer approved version replaces the older one
                    if ($previous->status !== 'SUPERSEDED') {
                        $previous->update(['status' => 'SUPERSEDED']);
                        $this->log($previous, 'SUPERSEDED', $user, null, 'SUPERSEDED', "Diganti {$q->label()}");
                    }
                    // the Sales Order of this quotation waits for the revision to be applied (no silent change)
                    if ($order = $this->order($q)) {
                        $order->update(['review_required' => true, 'review_note' => mb_substr("{$q->label()} disetujui: terapkan revisi ke SO ini.", 0, 255)]);
                    }
                } elseif ($to === 'REJECTED') {
                    $this->revisionEnded($q, $user);
                }
            }
            $this->tell(fn () => NotificationDispatcher::toUser($q->responsible_id, 'sales', $to === 'APPROVED' ? 'success' : 'warning',
                "{$q->label()}: ".['APPROVED' => 'disetujui Direktur', 'REJECTED' => 'ditolak Direktur', 'REVISION' => 'perlu revisi'][$to],
                $note ?? "{$q->customer_name} · {$this->rp($q->total)}", "/sales-quotations/{$q->id}"));

            return $q->refresh();
        });
    }

    // ------------------------------------------------------------------ revisions

    /** A new version of an approved / rejected / confirmed / expired quotation, drafted from it. */
    public function revise(SalesQuotation $q, User $user, ?string $reason): SalesQuotation
    {
        $reason = $this->text($reason, 500);
        if ($reason === null) {
            throw ValidationException::withMessages(['reason' => 'Isi alasan revisi.']);
        }

        return DB::transaction(function () use ($q, $user, $reason) {
            $q = $this->locked($q, ['APPROVED', 'REJECTED', 'CONFIRMED'], 'Hanya quotation yang sudah diputuskan Direktur yang direvisi. Draft diubah langsung.');
            if ($open = $this->openRevision($q)) {
                throw ValidationException::withMessages(['status' => "Revisi {$open->label()} masih berjalan."]);
            }
            if ($this->standing($q)->id !== $q->id) {
                throw ValidationException::withMessages(['status' => 'Revisi dibuat dari versi terakhir.']);
            }
            $copy = collect($q->getAttributes())->only([
                'number', 'root_id', 'customer_id', 'customer_name', 'quotation_date', 'valid_until', 'delivery_address', 'delivery_method', 'delivery_note',
                'delivery_terms', 'payment_terms', 'ppn_rate', 'subtotal', 'ppn_amount', 'total', 'notes', 'responsible_id', 'po_number', 'po_date', 'sales_order_id',
                'business_unit', 'contact_person', 'workshop_id', 'billing_address', 'sender_name', 'terms_conditions', 'rfq_reference',
            ])->all();
            $new = SalesQuotation::create($copy + ['revision' => (int) SalesQuotation::where('number', $q->number)->max('revision') + 1, 'previous_id' => $q->id,
                'revision_reason' => $reason, 'status' => 'DRAFT', 'created_by' => $user->id, 'quotation_date' => $this->today()]);
            $new->lines()->createMany($q->lines->map(fn (SalesQuotationLine $l) => collect($l->getAttributes())->except(['id', 'sales_quotation_id', 'po_qty', 'po_price', 'created_at', 'updated_at'])->all())->all());
            $this->log($new, 'REVISION_CREATED', $user, null, 'DRAFT', "Dari {$q->label()}: {$reason}");
            $this->log($q, 'REVISED', $user, null, null, "{$new->label()} dibuat: {$reason}");
            // an order already made waits until the revision is approved and applied, or withdrawn
            if ($order = $this->order($q)) {
                $order->update(['review_required' => true, 'review_note' => mb_substr("Quotation direvisi ({$new->label()}): {$reason}", 0, 255)]);
                DB::table('sales_order_events')->insert(['sales_order_id' => $order->id, 'action' => 'REVIEW_REQUIRED', 'note' => "{$new->label()}: {$reason}", 'user_id' => $user->id, 'created_at' => now()]);
            }

            return $new->refresh();
        });
    }

    // ------------------------------------------------------------------ the customer

    /** A link the customer opens without an account: it always shows the quotation's latest approved version. */
    public function link(SalesQuotation $q, User $user, bool $renew = false): SalesQuotation
    {
        return DB::transaction(function () use ($q, $user, $renew) {
            $root = SalesQuotation::lockForUpdate()->findOrFail($q->rootId());
            if (! $root->link_token || $renew) {
                $root->update(['link_token' => Str::random(48), 'link_created_at' => now(), 'link_viewed_at' => null]);
                $this->log($q, $renew ? 'LINK_RENEWED' : 'LINK_CREATED', $user, null, null, null);
            }

            return $q->refresh();
        });
    }

    public function revokeLink(SalesQuotation $q, User $user): SalesQuotation
    {
        DB::transaction(function () use ($q, $user) {
            SalesQuotation::whereKey($q->rootId())->update(['link_token' => null]);
            $this->log($q, 'LINK_REVOKED', $user, null, null, null);
        });

        return $q->refresh();
    }

    /** The version a link shows: the latest one approved or confirmed (null while none is). */
    public function forLink(string $token): ?SalesQuotation
    {
        $root = SalesQuotation::where('link_token', $token)->first();
        if (! $root) {
            return null;
        }

        return SalesQuotation::where('root_id', $root->id)->whereIn('status', ['APPROVED', 'CONFIRMED'])->orderByDesc('revision')->first();
    }

    /** The customer's answer on an approved, valid version: once per version. $user null = through the link. */
    public function respond(SalesQuotation $q, ?User $user, string $response, string $name, ?string $note, ?string $poNumber = null): SalesQuotation
    {
        if (! isset(self::RESPONSES[$response])) {
            throw ValidationException::withMessages(['response' => 'Jawaban tidak dikenal.']);
        }

        return DB::transaction(function () use ($q, $user, $response, $name, $note, $poNumber) {
            $q = $this->locked($q, ['APPROVED'], 'Quotation ini tidak sedang menunggu jawaban pelanggan.');
            if ($q->isExpired()) {
                throw ValidationException::withMessages(['status' => 'Masa berlaku quotation ini sudah lewat.']);
            }
            if ($q->customer_response) {
                throw ValidationException::withMessages(['status' => 'Jawaban pelanggan untuk versi ini sudah dicatat.']);
            }
            if ($this->openRevision($q)) {
                throw ValidationException::withMessages(['status' => 'Quotation ini sedang direvisi.']);
            }
            $name = mb_substr(trim($name), 0, 150);
            $q->update(['customer_response' => $response, 'customer_response_name' => $name, 'customer_response_note' => $this->text($note, 1000), 'customer_responded_at' => now()]
                + ($poNumber && ! $q->po_number ? ['po_number' => mb_substr(trim($poNumber), 0, 60)] : []));
            if ($q->isAccepted()) {
                $this->recordInformation($q, $user);
            }
            $this->log($q, 'CUSTOMER_'.$response, $user, null, null, trim(($poNumber ? "PO {$poNumber}. " : '').($note ?? '')) ?: null, $user ? null : $name);
            $this->tell(fn () => NotificationDispatcher::toUser($q->responsible_id, 'sales', $response === 'ACCEPTED' ? 'success' : 'warning',
                "{$q->label()}: pelanggan ".mb_strtolower(self::RESPONSES[$response]), "{$name}".($note ? ": {$note}" : ''), "/sales-quotations/{$q->id}"));

            return $q->refresh();
        });
    }

    // ------------------------------------------------------------------ the customer's PO

    /**
     * Sales records the customer's PO against the approved version and says what it orders per line. Differences
     * (quantity, price, a line missing, items added, other terms, another customer) are listed and nothing is accepted
     * silently: the quotation then needs a revision, approved again.
     *
     * @param  array{po_number:string, po_date:string, customer_matches:bool, terms_match:bool, extra_items:?string, lines:array<int|string, array{qty:mixed, price:mixed}>}  $data
     */
    public function checkPo(SalesQuotation $q, User $user, array $data): SalesQuotation
    {
        return DB::transaction(function () use ($q, $user, $data) {
            $q = $this->locked($q, ['APPROVED'], 'PO pelanggan dicatat pada quotation yang sudah disetujui Direktur.');
            if ($q->isExpired()) {
                throw ValidationException::withMessages(['status' => 'Masa berlaku quotation ini sudah lewat: buat revisi.']);
            }
            if ($q->customer_response === 'DECLINED') {
                throw ValidationException::withMessages(['status' => 'Pelanggan menolak quotation ini.']);
            }
            if ($this->openRevision($q)) {
                throw ValidationException::withMessages(['status' => 'Quotation ini sedang direvisi.']);
            }
            $poDate = Carbon::parse($data['po_date'])->toDateString();
            if ($poDate > $this->today()) {
                throw ValidationException::withMessages(['po_date' => 'Tanggal PO tidak boleh setelah hari ini.']);
            }
            if (! DB::table('sales_quotation_attachments')->where(['sales_quotation_root_id' => $q->rootId(), 'kind' => 'PO'])->exists()) {
                throw ValidationException::withMessages(['files' => 'Unggah dokumen PO pelanggan dulu.']);
            }
            $given = $data['lines'] ?? [];
            $diff = [];
            if (empty($data['customer_matches'])) {
                $diff[] = ['type' => 'CUSTOMER', 'label' => "PO tidak diterbitkan oleh {$q->customer_name}"];
            }
            if (empty($data['terms_match'])) {
                $diff[] = ['type' => 'TERMS', 'label' => 'Syarat pembayaran / pengiriman di PO berbeda dengan quotation'];
            }
            foreach ($q->lines as $l) {
                $g = $given[$l->id] ?? null;
                $name = $l->item_code ? "{$l->item_code} {$l->description}" : (string) $l->description;
                $qty = $g === null ? null : trim((string) ($g['qty'] ?? ''));
                if ($qty === null || $qty === '' || ! is_numeric($qty) || (float) $qty <= 0) {
                    if ($qty !== null && $qty !== '' && (! is_numeric($qty) || (float) $qty < 0)) {
                        throw ValidationException::withMessages(["lines.{$l->id}.qty" => "Jumlah PO {$name} tidak valid."]);
                    }
                    $diff[] = ['type' => 'MISSING', 'line_id' => $l->id, 'label' => "{$name} tidak ada di PO", 'quotation' => MrpQty::show($l->qty)." {$l->unit}", 'po' => null];
                    $l->update(['po_qty' => 0, 'po_price' => null]);

                    continue;
                }
                $price = trim((string) ($g['price'] ?? ''));
                if ($price !== '' && (! is_numeric($price) || (float) $price < 0)) {
                    throw ValidationException::withMessages(["lines.{$l->id}.price" => "Harga PO {$name} tidak valid."]);
                }
                $qty = MrpQty::dec($qty);
                if (MrpQty::cmp($qty, $l->qty) !== 0) {
                    $diff[] = ['type' => 'QTY', 'line_id' => $l->id, 'label' => "Jumlah {$name} berbeda", 'quotation' => MrpQty::show($l->qty)." {$l->unit}", 'po' => MrpQty::show($qty)." {$l->unit}"];
                }
                if ($price !== '' && bccomp(UomConverter::roundDec($price, 2), MrpQty::dec($l->price), 2) !== 0) {
                    $diff[] = ['type' => 'PRICE', 'line_id' => $l->id, 'label' => "Harga {$name} berbeda", 'quotation' => $this->rp($l->price), 'po' => $this->rp($price)];
                }
                $l->update(['po_qty' => $qty, 'po_price' => $price === '' ? null : UomConverter::roundDec($price, 2)]);
            }
            if ($extra = $this->text($data['extra_items'] ?? null, 500)) {
                $diff[] = ['type' => 'EXTRA', 'label' => "Barang di PO yang tidak ada di quotation: {$extra}"];
            }
            $status = $diff === [] ? 'VERIFIED' : 'MISMATCH';
            $q->update(['po_number' => mb_substr(trim((string) $data['po_number']), 0, 60), 'po_date' => $poDate, 'po_status' => $status,
                'po_mismatch' => $diff === [] ? null : json_encode($diff, JSON_UNESCAPED_UNICODE), 'po_checked_at' => now(), 'po_checked_by' => $user->id]);
            if ($q->isAccepted()) {
                $this->recordInformation($q, $user);
            }
            $this->log($q, $status === 'VERIFIED' ? 'PO_VERIFIED' : 'PO_MISMATCH', $user, null, null,
                "PO {$q->po_number}".($diff ? ': '.collect($diff)->pluck('label')->implode('; ') : ' sesuai quotation'));

            return $q->refresh();
        });
    }

    // ------------------------------------------------------------------ to the Sales Order

    /**
     * Why this version cannot be confirmed now (empty = it can): approved by the Direktur and unchanged since,
     * valid, the PO verified, no revision running, and no order yet (or a revision to apply to it).
     *
     * @return list<string>
     */
    public function blockers(SalesQuotation $q): array
    {
        $why = [];
        if ($q->status !== 'APPROVED') {
            $why[] = match ($q->status) {
                'DRAFT', 'REVISION' => 'Quotation belum diajukan ke Direktur.',
                'WAITING' => 'Menunggu approval Direktur.',
                'REJECTED' => 'Quotation ditolak Direktur.',
                'CONFIRMED' => 'Sales Order-nya sudah dibuat.',
                'SUPERSEDED' => 'Versi ini sudah diganti revisi yang lebih baru.',
                default => 'Quotation dibatalkan.',
            };

            return $why;
        }
        if ($q->isExpired()) {
            $why[] = 'Masa berlaku quotation sudah lewat ('.$q->valid_until->format('d/m/Y').'): buat revisi.';
        }
        if ($q->approved_hash !== $this->hash($q)) {
            $why[] = 'Isi quotation berubah setelah disetujui Direktur.';
        }
        if ($this->openRevision($q)) {
            $why[] = 'Revisi quotation ini masih berjalan.';
        }
        if ($q->customer_response === 'DECLINED') {
            $why[] = 'Pelanggan menolak quotation ini.';
        }
        if ($q->po_status === null) {
            $why[] = 'PO pelanggan belum dicatat dan dicek.';
        } elseif ($q->po_status === 'MISMATCH') {
            $why[] = 'PO pelanggan berbeda dengan quotation: revisi quotation dan minta approval Direktur lagi.';
        }

        return $why;
    }

    /** Approved + PO verified → the one Sales Order (or the revision applied to it). Its goods are asked from the warehouse at once. */
    public function confirm(SalesQuotation $q, User $user, ?string $deliveryDate = null): SalesOrder
    {
        if ($deliveryDate !== null) {
            $deliveryDate = Carbon::parse($deliveryDate)->toDateString();
            if ($deliveryDate < $this->today()) {
                throw ValidationException::withMessages(['delivery_date' => 'Tanggal kirim tidak boleh sebelum hari ini.']);
            }
        }

        return DB::transaction(function () use ($q, $user, $deliveryDate) {
            $q = SalesQuotation::lockForUpdate()->findOrFail($q->id);
            if ($why = $this->blockers($q)) { // says why: not approved, rejected, expired, PO not checked …
                throw ValidationException::withMessages(['status' => implode(' ', $why)]);
            }
            $orders = app(SalesOrderService::class);
            $existing = $this->order($q);
            $order = $existing ? $orders->applyQuotation($existing, $q, $user) : $orders->fromQuotation($q, $user, $deliveryDate);
            $q->update(['status' => 'CONFIRMED', 'sales_order_id' => $order->id, 'confirmed_at' => now(), 'confirmed_by' => $user->id]);
            SalesQuotation::whereKey($q->rootId())->update(['sales_order_id' => $order->id]);
            $this->log($q, $existing ? 'REVISION_APPLIED' : 'CONFIRMED', $user, 'APPROVED', 'CONFIRMED', $order->number);

            return $order->refresh();
        });
    }

    public function cancel(SalesQuotation $q, User $user, ?string $reason): SalesQuotation
    {
        return DB::transaction(function () use ($q, $user, $reason) {
            $q = $this->locked($q, ['DRAFT', 'WAITING', 'REVISION', 'APPROVED', 'REJECTED'], 'Quotation yang sudah jadi Sales Order tidak dibatalkan di sini.');
            $reason = $this->text($reason, 255);
            if ($q->status !== 'DRAFT' && $reason === null) {
                throw ValidationException::withMessages(['reason' => 'Isi alasan pembatalan.']);
            }
            if ($q->status === 'APPROVED' && $q->previous_id && $this->order($q)) {
                // it already replaced the version the order runs on: apply it, or revise it again
                throw ValidationException::withMessages(['status' => 'Revisi ini sudah disetujui dan menggantikan versi sebelumnya. Terapkan ke Sales Order, atau buat revisi baru.']);
            }
            $from = $q->status;
            $q->update(['status' => 'CANCELLED', 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            $this->log($q, 'CANCELLED', $user, $from, 'CANCELLED', $reason);
            if ($this->previous($q)) {
                $this->revisionEnded($q, $user);
            }

            return $q->refresh();
        });
    }

    // ------------------------------------------------------------------ reading

    public function previous(SalesQuotation $q): ?SalesQuotation
    {
        return $q->previous_id ? SalesQuotation::find($q->previous_id) : null;
    }

    public function latest(SalesQuotation $q): SalesQuotation
    {
        return SalesQuotation::where('root_id', $q->rootId())->orderByDesc('revision')->firstOrFail();
    }

    /** the latest version not withdrawn: a revision cancelled leaves the one before it standing */
    public function standing(SalesQuotation $q): SalesQuotation
    {
        return SalesQuotation::where('root_id', $q->rootId())->where('status', '!=', 'CANCELLED')->orderByDesc('revision')->first() ?? $this->latest($q);
    }

    /** a newer version still being drafted / approved */
    public function openRevision(SalesQuotation $q): ?SalesQuotation
    {
        return SalesQuotation::where('root_id', $q->rootId())->where('revision', '>', $q->revision)
            ->whereIn('status', ['DRAFT', 'WAITING', 'REVISION', 'APPROVED'])->orderByDesc('revision')->first();
    }

    /** the Sales Order of this quotation (any version), if made */
    public function order(SalesQuotation $q): ?SalesOrder
    {
        $id = SalesQuotation::whereKey($q->rootId())->value('sales_order_id');

        return $id ? SalesOrder::find($id) : null;
    }

    /**
     * What a version changed against the one before it: header fields and lines.
     *
     * @return list<array{field:string, before:?string, after:?string}>
     */
    public function changes(SalesQuotation $q): array
    {
        $old = $this->previous($q);
        if (! $old) {
            return [];
        }
        $out = [];
        $fields = ['valid_until' => 'Berlaku sampai', 'payment_terms' => 'Syarat pembayaran', 'delivery_terms' => 'Syarat pengiriman', 'delivery_method' => 'Cara kirim',
            'delivery_note' => 'Catatan kirim', 'delivery_address' => 'Alamat kirim', 'billing_address' => 'Alamat penagihan', 'ppn_rate' => 'PPN %', 'total' => 'Total', 'notes' => 'Catatan',
            'contact_person' => 'Contact person', 'terms_conditions' => 'Terms & Condition', 'rfq_reference' => 'Referensi RFQ'];
        foreach ($fields as $f => $label) {
            $a = $this->plain($old->{$f});
            $b = $this->plain($q->{$f});
            if ($a !== $b) {
                $out[] = ['field' => $label, 'before' => $f === 'total' ? $this->rp($a) : $a, 'after' => $f === 'total' ? $this->rp($b) : $b];
            }
        }
        $key = fn (SalesQuotationLine $l) => $l->item_id ? "i{$l->item_id}" : 't'.mb_strtolower(trim((string) $l->description));
        $before = $old->lines->keyBy($key);
        $after = $q->lines->keyBy($key);
        $show = fn (SalesQuotationLine $l) => MrpQty::show($l->qty)." {$l->unit} × ".$this->rp($l->price).((float) $l->discount_pct ? ' − '.MrpQty::show($l->discount_pct).'%' : '');
        foreach ($after as $k => $l) {
            $name = $l->item_code ? "{$l->item_code} {$l->description}" : (string) $l->description;
            if (! $before->has($k)) {
                $out[] = ['field' => "Baris baru: {$name}", 'before' => null, 'after' => $show($l)];
            } elseif ($show($before[$k]) !== $show($l)) {
                $out[] = ['field' => $name, 'before' => $show($before[$k]), 'after' => $show($l)];
            }
        }
        foreach ($before as $k => $l) {
            if (! $after->has($k)) {
                $out[] = ['field' => 'Baris dihapus: '.($l->item_code ? "{$l->item_code} {$l->description}" : $l->description), 'before' => $show($l), 'after' => null];
            }
        }

        return $out;
    }

    /** A fingerprint of everything commercial on the version: approved = this fingerprint at the approval. */
    public function hash(SalesQuotation $q): string
    {
        $q->unsetRelation('lines');
        $d = fn ($v, int $s) => number_format((float) $v, $s, '.', '');

        return hash('sha256', json_encode([
            $q->customer_id, $q->valid_until?->toDateString(), $q->payment_terms, $q->delivery_terms, $q->delivery_method, $q->delivery_note, $q->delivery_address,
            $d($q->ppn_rate, 2), $d($q->total, 2),
            $q->lines->map(fn ($l) => [$l->line_type, $l->item_id, $l->description, $d($l->qty, 6), $l->unit, $d($l->price, 2), $d($l->discount_pct, 2)])->all(),
        ]));
    }

    // ------------------------------------------------------------------ internals

    /**
     * The Direktur approved it and the customer accepted it: each line becomes a Sales Information row, the price this
     * customer buys at from now on (SalesPrices). $user null = accepted through the link.
     */
    private function recordInformation(SalesQuotation $q, ?User $user): void
    {
        if (! SalesInformation::fromQuotationReady() || SalesInformation::where('sales_quotation_id', $q->id)->exists()) {
            return;
        }
        $terms = $q->terms_conditions ?? null;
        foreach ($q->lines()->get() as $l) {
            $si = SalesInformation::create([
                'kind' => 'PRICE', 'customer_id' => $q->customer_id, 'item_id' => $l->item_id,
                'title' => mb_substr("{$q->label()} · ".($l->item_code ? "{$l->item_code} " : '').$l->description, 0, 150),
                'content' => $this->text(implode("\n", array_filter([$l->note, $terms])), 5000),
                'price' => $l->price, 'unit' => $l->unit, 'qty' => $l->qty, 'discount_pct' => $l->discount_pct,
                'payment_terms' => $q->payment_terms, 'delivery_terms' => $q->delivery_terms,
                'valid_from' => $q->quotation_date?->toDateString(), 'valid_until' => $q->valid_until?->toDateString(), 'is_active' => true,
                'sales_quotation_id' => $q->id, 'created_by' => $user?->id, 'updated_by' => $user?->id,
            ]);
            DB::table('sales_information_events')->insert(['sales_information_id' => $si->id, 'action' => 'FROM_SQ', 'changes' => null, 'user_id' => $user?->id, 'created_at' => now()]);
        }
    }

    /** A revision rejected or withdrawn: the version before it stands again; its order, if any, may go on. */
    private function revisionEnded(SalesQuotation $q, User $user): void
    {
        $order = $this->order($q);
        $current = $order ? SalesQuotation::find($order->quotation_version_id ?: $order->sales_quotation_id) : null;
        if ($order && $current && $order->review_required && ! $this->openRevision($current)) {
            $order->update(['review_required' => false, 'review_note' => null]);
            DB::table('sales_order_events')->insert(['sales_order_id' => $order->id, 'action' => 'REVIEW_CLEARED', 'note' => "{$q->label()} tidak dipakai", 'user_id' => $user->id, 'created_at' => now()]);
        }
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    private function values(array $data): array
    {
        $customer = Customer::find((int) ($data['customer_id'] ?? 0));
        if (! $customer || ! $customer->is_active) {
            throw ValidationException::withMessages(['customer_id' => 'Pilih pelanggan yang aktif.']);
        }
        $date = Carbon::parse($data['quotation_date'] ?? now())->toDateString();
        $valid = ! empty($data['valid_until']) ? Carbon::parse($data['valid_until'])->toDateString() : null;
        if (! $valid) {
            throw ValidationException::withMessages(['valid_until' => 'Isi masa berlaku quotation.']);
        }
        if ($valid < $date) {
            throw ValidationException::withMessages(['valid_until' => 'Masa berlaku tidak boleh sebelum tanggal quotation.']);
        }
        $ppn = (float) ($data['ppn_rate'] ?? 0);
        if (! in_array($ppn, array_map('floatval', SalesOrder::PPN_RATES), true)) {
            throw ValidationException::withMessages(['ppn_rate' => 'PPN harus 0%, 11% atau 12%.']);
        }
        $method = $data['delivery_method'] ?? null;
        if ($method !== null && ! isset(SalesOrderService::DELIVERY_METHODS[$method])) {
            throw ValidationException::withMessages(['delivery_method' => 'Cara pengiriman tidak dikenal.']);
        }
        $form = SalesQuotation::formReady();
        $head = [];
        if ($form) {
            $unit = $this->text($data['business_unit'] ?? null, 100) ?? SalesQuotation::BUSINESS_UNITS[0];
            if (! in_array($unit, SalesQuotation::BUSINESS_UNITS, true)) {
                throw ValidationException::withMessages(['business_unit' => 'Business unit tidak dikenal.']);
            }
            $head = ['business_unit' => $unit, 'contact_person' => $this->text($data['contact_person'] ?? null, 150),
                'sender_name' => $this->text($data['sender_name'] ?? null, 150), 'terms_conditions' => $this->text($data['terms_conditions'] ?? null, 5000),
                'rfq_reference' => $this->text($data['rfq_reference'] ?? null, 100)];
        }
        if (SalesQuotation::billingReady()) {
            // one of the customer's addresses, kept as text; it replaces the workshop older quotations had in this field
            $head += ['billing_address' => $this->text($data['billing_address'] ?? null, 255), 'workshop_id' => null];
        }
        $given = $data['lines'] ?? [];
        ksort($given);
        $items = Item::whereIn('id', collect($given)->pluck('item_id')->filter())->get()->keyBy('id');
        $units = Unit::all()->keyBy('code');
        $lines = [];
        $seen = [];
        $subtotal = '0';
        foreach (array_values($given) as $i => $l) {
            $type = $l['line_type'] ?? (empty($l['item_id']) ? 'TEXT' : 'ITEM');
            [$price, $disc] = $this->money($l, $i);
            if ($type === 'TEXT' || $type === 'FREE') {
                // TEXT: a service or a special description: priced, never asked from the warehouse.
                // FREE: goods named freely, not bound to the Product Master: admin gudang matches the item when the
                // Sales Order's Item Request is verified.
                $name = $this->text($l['description'] ?? null, 400);
                if ($name === null) {
                    throw ValidationException::withMessages(["lines.{$i}.description" => 'Isi uraian baris '.($i + 1).'.']);
                }
                $qty = MrpQty::positive($l['qty'] ?? null, "lines.{$i}.qty", MrpQty::SCALE, "Jumlah {$name}");
                $unit = $this->text($l['unit'] ?? null, 20);
                $row = ['line_type' => $type, 'item_id' => null, 'item_code' => null, 'description' => $name, 'qty' => $qty, 'unit' => $unit ? mb_strtoupper($unit) : null,
                    'unit_ratio' => 1, 'base_qty' => 0, 'base_unit' => null];
            } else {
                $item = $items->get((int) ($l['item_id'] ?? 0));
                if (! $item || ! $item->is_active) {
                    throw ValidationException::withMessages(["lines.{$i}.item_id" => 'Barang baris '.($i + 1).' tidak ditemukan di Master Produk atau tidak aktif.']);
                }
                if (isset($seen[$item->id])) {
                    throw ValidationException::withMessages(["lines.{$i}.item_id" => "{$item->code} tercantum dua kali. Gabungkan jumlahnya di satu baris."]);
                }
                $seen[$item->id] = true;
                $base = $item->unit_id ? $units->firstWhere('id', $item->unit_id) : null;
                if (! $base) {
                    throw ValidationException::withMessages(["lines.{$i}.item_id" => "{$item->code} belum punya satuan. Atur dulu di menu UOM."]);
                }
                $unit = $units->get(mb_strtoupper(trim((string) ($l['unit'] ?? ''))) ?: $base->code);
                if (! $unit) {
                    throw ValidationException::withMessages(["lines.{$i}.unit" => "Satuan {$l['unit']} tidak ada di Master UOM."]);
                }
                $item->setRelation('unit', $base);
                try {
                    $ratio = $this->uom->documentRatio($item, $unit);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(["lines.{$i}.unit" => "{$item->code}: ".collect($e->errors())->flatten()->first()]);
                }
                $qty = MrpQty::positive($l['qty'] ?? null, "lines.{$i}.qty", MrpQty::SCALE, "Jumlah {$item->code}");
                $baseQty = MrpQty::mul($qty, $ratio, 8);
                if (! MrpQty::fitsStock($baseQty)) {
                    throw ValidationException::withMessages(["lines.{$i}.qty" => MrpQty::show($qty)." {$unit->code} = ".MrpQty::show($baseQty)." {$base->code}; stok dicatat dengan 2 desimal. Sesuaikan jumlahnya."]);
                }
                $row = ['line_type' => 'ITEM', 'item_id' => $item->id, 'item_code' => $item->code, 'description' => $this->text($l['description'] ?? null, 400) ?? mb_substr((string) $item->description, 0, 400),
                    'qty' => $qty, 'unit' => $unit->code, 'unit_ratio' => $ratio, 'base_qty' => MrpQty::floor2($baseQty), 'base_unit' => $base->code];
            }
            $total = UomConverter::roundDec(bcmul(bcmul(MrpQty::dec($row['qty']), MrpQty::dec($price), 8), bcdiv(bcsub('100', MrpQty::dec($disc), 4), '100', 8), 8), 2);
            $subtotal = bcadd($subtotal, $total, 2);
            $lines[] = $row + ['price' => $price, 'discount_pct' => $disc, 'line_total' => $total, 'note' => $this->text($l['note'] ?? null, 255), 'sort' => $i]
                + ($form ? ['section' => $this->text($l['section'] ?? null, 100)] : []);
        }
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Tambahkan minimal satu baris.']);
        }
        $tax = UomConverter::roundDec(bcdiv(bcmul($subtotal, (string) $ppn, 8), '100', 8), 2);

        return [[
            'customer_id' => $customer->id, 'customer_name' => $customer->name, 'quotation_date' => $date, 'valid_until' => $valid,
            'delivery_address' => $this->text($data['delivery_address'] ?? null, 255), 'delivery_method' => $method, 'delivery_note' => $this->text($data['delivery_note'] ?? null, 150),
            'delivery_terms' => $this->text($data['delivery_terms'] ?? null, 255), 'payment_terms' => $this->text($data['payment_terms'] ?? null, 100),
            'ppn_rate' => $ppn, 'notes' => $this->text($data['notes'] ?? null), 'subtotal' => $subtotal, 'ppn_amount' => $tax, 'total' => bcadd($subtotal, $tax, 2),
        ] + $head, $lines];
    }

    /** @return array{0:string, 1:string} the price and the discount of a line, checked */
    private function money(array $l, int $i): array
    {
        $price = trim((string) ($l['price'] ?? ''));
        $disc = trim((string) ($l['discount_pct'] ?? '0')) ?: '0';
        if ($price === '' || ! is_numeric($price) || (float) $price < 0) {
            throw ValidationException::withMessages(["lines.{$i}.price" => 'Harga baris '.($i + 1).' tidak valid.']);
        }
        if (! is_numeric($disc) || (float) $disc < 0 || (float) $disc > 100) {
            throw ValidationException::withMessages(["lines.{$i}.discount_pct" => 'Diskon baris '.($i + 1).' harus 0–100%.']);
        }

        return [UomConverter::roundDec($price, 2), UomConverter::roundDec($disc, 2)];
    }

    private function locked(SalesQuotation $q, array $allowed, string $message): SalesQuotation
    {
        $fresh = SalesQuotation::lockForUpdate()->findOrFail($q->id);
        if (! in_array($fresh->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $fresh;
    }

    private function log(SalesQuotation $q, string $action, ?User $user, ?string $from, ?string $to, ?string $note, ?string $actor = null): void
    {
        DB::table('sales_quotation_events')->insert(['sales_quotation_id' => $q->id, 'action' => $action, 'from_status' => $from, 'to_status' => $to,
            'note' => $note, 'user_id' => $user?->id, 'actor_name' => $actor, 'created_at' => now()]);
    }

    private function tell(callable $send): void
    {
        DB::afterCommit(fn () => rescue($send, null, false));
    }

    private function plain(mixed $v): ?string
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        if (is_numeric($v)) {
            return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
        }
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : $s;
    }

    private function today(): string
    {
        return now()->timezone('Asia/Jakarta')->toDateString();
    }

    private function rp(mixed $n): string
    {
        return 'Rp '.number_format((float) $n, 0, ',', '.');
    }

    private function text(mixed $v, int $max = 2000): ?string
    {
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : mb_substr($s, 0, $max);
    }
}
