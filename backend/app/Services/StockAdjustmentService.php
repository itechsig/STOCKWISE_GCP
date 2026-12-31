<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\Item;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentDoc;
use App\Models\StockAdjustmentEvent;
use App\Models\StockAdjustmentLine;
use App\Models\StockOpname;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\RiSerials;
use App\Support\SchemaCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Stock Adjustment: the stock in the system made to match what was found in the warehouse. Approval is a rule, not a
 * setting — nothing here (nor any role, Super Admin included) changes stock without it:
 *
 *   DRAFT ──submit──► SUBMITTED ──approve──► POSTED (approving changes the stock, at once)
 *   SUBMITTED ──reject (reason)──► REJECTED ──(its creator fixes it)──► DRAFT
 *   anything not posted ──cancel──► CANCELLED;  APPROVED exists only for those approved before approving posted
 *   them: still ──post──► POSTED or ──reopen──► DRAFT
 *
 *  - two people: nobody approves (or posts) what they made themselves;
 *  - stock changes only in intoStock(), through StockLedgerService (STOCK_ADJUSTMENT), all lines in one DB transaction:
 *    one line that fails rolls back the whole posting;
 *  - before it posts, everything is checked again on locked rows: the document is not posted yet, the stock is still
 *    what the document was made on, no running Stock Opname counts the item, no stock goes negative;
 *  - POSTED is final: it is corrected by a reversal (a new document through the same approval);
 *  - every step is a stock_adjustment_events row (who, when, from → to, why).
 */
class StockAdjustmentService
{
    public const CREATE = 'adjustment.create';

    public const APPROVE = 'adjustment.approve';

    public const POST = 'adjustment.post';

    private const EPS = 0.005;

    /** the Stock Opname steps that count the item now (its variance is measured on the frozen stock) */
    private const OPNAME_RUNNING = ['COUNTING', 'REVIEW', 'RECOUNT', 'WAITING_APPROVAL'];

    public function __construct(private readonly DocumentNumberService $numbers, private readonly StockLedgerService $ledger) {}

    // ------------------------------------------------------------------ draft

    /**
     * @param  array{adjustment_date:string, warehouse_id:int, reason:string, notes?:?string, stock_opname_id?:?int, lines:list<array{item_id:int, actual_qty:float|string, note?:?string}>}  $data
     */
    public function create(User $user, array $data): StockAdjustmentDoc
    {
        return DB::transaction(function () use ($user, $data) {
            $doc = StockAdjustmentDoc::create($this->header($data) + [
                'number' => $this->numbers->nextShort('ADJ'), 'status' => StockAdjustmentDoc::DRAFT, 'created_by' => $user->id,
            ]);
            $this->writeLines($doc, $data['lines']);
            $this->event($doc, $user, 'CREATED', null, StockAdjustmentDoc::DRAFT, null, ['lines' => count($data['lines']), 'reason' => $doc->reason]);

            return $doc;
        });
    }

    /** Its creator changes a draft (or fixes a rejected one: a draft again). The system quantities are read again. */
    public function update(StockAdjustmentDoc $doc, User $user, array $data): StockAdjustmentDoc
    {
        return DB::transaction(function () use ($doc, $user, $data) {
            $doc = $this->lock($doc, StockAdjustmentDoc::EDITABLE);
            $this->onlyCreator($doc, $user, 'mengubah');
            $from = $doc->status;
            $before = $this->picture($doc);
            $doc->update($this->header($data) + ['status' => StockAdjustmentDoc::DRAFT]);
            $doc->lines()->get()->each->delete();
            $this->writeLines($doc, $data['lines']);
            $after = $this->picture($doc->refresh());
            $changes = collect($after)->filter(fn ($v, $k) => ($before[$k] ?? null) !== $v)->map(fn ($v, $k) => [$before[$k] ?? null, $v])
                ->merge(collect($before)->diffKeys($after)->map(fn ($v) => [$v, null]))->all();
            $this->event($doc, $user, 'UPDATED', $from, StockAdjustmentDoc::DRAFT, null, ['changes' => $changes]);

            return $doc;
        });
    }

    // ------------------------------------------------------------------ approval

    public function submit(StockAdjustmentDoc $doc, User $user): StockAdjustmentDoc
    {
        $doc = DB::transaction(function () use ($doc, $user) {
            $doc = $this->lock($doc, [StockAdjustmentDoc::DRAFT]);
            $this->onlyCreator($doc, $user, 'mengirim');
            $lines = $doc->lines()->with('item:id,code,is_active')->get();
            if ($lines->every(fn ($l) => abs($l->difference) < self::EPS)) {
                throw ValidationException::withMessages(['lines' => 'Tidak ada selisih: stok aktual semua barang sama dengan stok sistem.']);
            }
            $this->refuse($this->conflicts($doc, $lines), 'Simpan ulang draft untuk mengambil stok terbaru, lalu kirim lagi.');
            $doc->update(['status' => StockAdjustmentDoc::SUBMITTED, 'submitted_by' => $user->id, 'submitted_at' => now(), 'reject_reason' => null, 'rejected_by' => null, 'rejected_at' => null,
                'approved_by' => null, 'approved_at' => null, 'approval_note' => null]);
            $this->event($doc, $user, 'SUBMITTED', StockAdjustmentDoc::DRAFT, StockAdjustmentDoc::SUBMITTED, null, $this->totals($lines));

            return $doc;
        });
        $this->notify(fn () => NotificationDispatcher::toPermission(self::APPROVE, 'stock_adjustment', 'info', "Stock Adjustment {$doc->number} menunggu approval",
            "{$user->name} mengajukan penyesuaian stok (".(StockAdjustmentDoc::REASONS[$doc->reason] ?? $doc->reason).').', "/approvals?sel=SADJ-{$doc->id}", $user->id));

        return $doc;
    }

    /**
     * Approved: the stock changes at once, all of it; when it cannot, the document is not approved either.
     *
     * @param  array<int, list<string>>  $serials  line id => the serials no longer there (items with serial numbers)
     */
    public function approve(StockAdjustmentDoc $doc, User $user, ?string $note, array $serials = []): StockAdjustmentDoc
    {
        return $this->intoStock($doc, $user, $serials, 'Belum disetujui dan stok tidak berubah. Tolak dengan alasan supaya pembuatnya memakai stok terbaru.', function () use ($doc, $user, $note) {
            $doc = $this->lock($doc, [StockAdjustmentDoc::SUBMITTED]);
            $this->notTheCreator($doc, $user);
            $doc->update(['status' => StockAdjustmentDoc::APPROVED, 'approved_by' => $user->id, 'approved_at' => now(), 'approval_note' => $this->text($note)]);
            $this->event($doc, $user, 'APPROVED', StockAdjustmentDoc::SUBMITTED, StockAdjustmentDoc::APPROVED, $note);

            return $doc;
        });
    }

    /** Rejected, with a reason: the stock does not change; its creator may fix it and submit it again. */
    public function reject(StockAdjustmentDoc $doc, User $user, string $reason): StockAdjustmentDoc
    {
        $reason = $this->required($reason, 'Alasan penolakan wajib diisi.');
        $doc = DB::transaction(function () use ($doc, $user, $reason) {
            $doc = $this->lock($doc, [StockAdjustmentDoc::SUBMITTED]);
            $this->notTheCreator($doc, $user);
            $doc->update(['status' => StockAdjustmentDoc::REJECTED, 'rejected_by' => $user->id, 'rejected_at' => now(), 'reject_reason' => $reason]);
            $this->event($doc, $user, 'REJECTED', StockAdjustmentDoc::SUBMITTED, StockAdjustmentDoc::REJECTED, $reason);

            return $doc;
        });
        $this->notify(fn () => NotificationDispatcher::toUser($doc->created_by, 'stock_adjustment', 'warning', "Stock Adjustment {$doc->number} ditolak", "{$user->name}: {$reason}", "/stock-adjustments/{$doc->id}"));

        return $doc;
    }

    /**
     * Cancelled (never once posted): the creator takes back what is theirs; the approver or the poster may cancel what
     * waits for them.
     */
    public function cancel(StockAdjustmentDoc $doc, User $user, string $reason): StockAdjustmentDoc
    {
        $reason = $this->required($reason, 'Alasan pembatalan wajib diisi.');

        return DB::transaction(function () use ($doc, $user, $reason) {
            $doc = $this->lock($doc, [...StockAdjustmentDoc::EDITABLE, ...StockAdjustmentDoc::PENDING]);
            if (! $this->canCancel($doc, $user)) {
                throw ValidationException::withMessages(['status' => 'Anda tidak berhak membatalkan Stock Adjustment ini.']);
            }
            $from = $doc->status;
            $doc->update(['status' => StockAdjustmentDoc::CANCELLED, 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
            $this->event($doc, $user, 'CANCELLED', $from, StockAdjustmentDoc::CANCELLED, $reason);

            return $doc;
        });
    }

    /** An approved one whose stock moved meanwhile goes back to its creator: new quantities need a new approval. */
    public function reopen(StockAdjustmentDoc $doc, User $user, string $reason): StockAdjustmentDoc
    {
        $reason = $this->required($reason, 'Tulis kenapa dikembalikan ke draft.');
        $doc = DB::transaction(function () use ($doc, $user, $reason) {
            $doc = $this->lock($doc, [StockAdjustmentDoc::APPROVED]);
            if ((int) $doc->created_by !== (int) $user->id && ! $user->hasPermission(self::POST) && ! $user->hasPermission(self::APPROVE)) {
                throw ValidationException::withMessages(['status' => 'Anda tidak berhak mengembalikan Stock Adjustment ini.']);
            }
            $doc->update(['status' => StockAdjustmentDoc::DRAFT, 'submitted_by' => null, 'submitted_at' => null, 'approved_by' => null, 'approved_at' => null, 'approval_note' => null]);
            $this->event($doc, $user, 'REOPENED', StockAdjustmentDoc::APPROVED, StockAdjustmentDoc::DRAFT, $reason);

            return $doc;
        });
        $this->notify(fn () => NotificationDispatcher::toUser($doc->created_by, 'stock_adjustment', 'warning', "Stock Adjustment {$doc->number} dikembalikan ke draft", "{$user->name}: {$reason}", "/stock-adjustments/{$doc->id}"));

        return $doc;
    }

    // ------------------------------------------------------------------ posting

    /**
     * One approved before approving posted it: into the stock now, by anyone who may but its creator.
     *
     * @param  array<int, list<string>>  $serials  line id => the serials no longer there (items with serial numbers)
     */
    public function post(StockAdjustmentDoc $doc, User $user, array $serials = []): StockAdjustmentDoc
    {
        return $this->intoStock($doc, $user, $serials, 'Posting dibatalkan, stok tidak berubah. Kembalikan ke draft untuk memakai stok terbaru.', function () use ($doc, $user) {
            $doc = StockAdjustmentDoc::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($doc->status === StockAdjustmentDoc::POSTED || $doc->posting_batch !== null) {
                throw ValidationException::withMessages(['status' => "{$doc->number} sudah diposting: tidak diposting dua kali."]);
            }
            $this->assertStatus($doc, [StockAdjustmentDoc::APPROVED]);
            if (in_array((int) $user->id, array_map('intval', [$doc->created_by, $doc->submitted_by]), true)) {
                throw ValidationException::withMessages(['status' => 'Pembuat tidak boleh memposting Stock Adjustment-nya sendiri.']);
            }

            return $doc;
        });
    }

    /**
     * The only place a Stock Adjustment touches the stock. All of it, or none of it.
     *
     * @param  array<int, list<string>>  $serials
     * @param  string  $then  what to do when something is in the way
     * @param  \Closure(): StockAdjustmentDoc  $allow  the document, locked and allowed to go into the stock
     */
    private function intoStock(StockAdjustmentDoc $doc, User $user, array $serials, string $then, \Closure $allow): StockAdjustmentDoc
    {
        $from = $doc->status;
        try {
            $doc = DB::transaction(function () use ($user, $serials, $then, $allow) {
                $doc = $allow();
                $lines = $doc->lines()->with('item:id,code,is_active,manage_sn')->orderBy('item_id')->get();
                SerialStock::lock($lines->filter(fn ($l) => $l->item?->manage_sn)->map(fn ($l) => $l->item->code)->values()->all());
                // the stock rows of these items, locked until the end of the posting
                Inventory::where('warehouse_id', $doc->warehouse_id)->whereIn('item_id', $lines->pluck('item_id'))->orderBy('item_id')->lockForUpdate()->get(['id']);
                $this->refuse($this->conflicts($doc, $lines), $then, 'posting');

                $batch = (string) Str::uuid();
                foreach ($lines as $line) {
                    $this->postLine($doc, $line, $batch, $user, $serials[$line->id] ?? []);
                }
                $doc->update(['status' => StockAdjustmentDoc::POSTED, 'posted_by' => $user->id, 'posted_at' => now(), 'posting_batch' => $batch]);
                $this->event($doc, $user, 'POSTED', StockAdjustmentDoc::APPROVED, StockAdjustmentDoc::POSTED, null, ['batch' => $batch] + $this->totals($lines));

                return $doc;
            });
        } catch (ValidationException $e) {
            // the refusal itself is in the audit trail (its transaction was rolled back)
            $why = collect($e->errors())->flatten()->implode(' ');
            rescue(fn () => $this->event($doc, $user, 'POST_REFUSED', $from, null, $why), null, false);
            throw $e;
        } catch (Throwable $e) {
            report($e);
            rescue(fn () => $this->event($doc, $user, 'POST_REFUSED', $from, null, $e->getMessage()), null, false);
            throw ValidationException::withMessages(['posting' => 'Posting dibatalkan, stok tidak berubah: '.$e->getMessage()]);
        }
        $this->notify(fn () => NotificationDispatcher::toUser($doc->created_by, 'stock_adjustment', 'success', "Stock Adjustment {$doc->number} disetujui", "Oleh {$user->name}: stok sudah disesuaikan.", "/stock-adjustments/{$doc->id}"));
        // goods found may serve the requests that wait for them, as with any goods that come in
        rescue(fn () => app(ItemRequestFulfillmentService::class)->refreshWaiting(), null, true);

        return $doc;
    }

    private function postLine(StockAdjustmentDoc $doc, StockAdjustmentLine $line, string $batch, User $user, array $picked): void
    {
        if (abs($line->difference) < self::EPS) {
            return; // nothing differs: no movement
        }
        $serials = $this->serials($doc, $line, $picked);
        try {
            $movement = $this->ledger->record([
                'type' => 'STOCK_ADJUSTMENT', 'item_id' => $line->item_id, 'warehouse_id' => $doc->warehouse_id, 'absolute' => $line->actual_qty,
                'reference' => $line, 'batch_uuid' => $batch, 'created_by' => $user->id,
                'note' => mb_substr("Stock Adjustment {$doc->number}: ".(StockAdjustmentDoc::REASONS[$doc->reason] ?? $doc->reason).($line->note ? " — {$line->note}" : ''), 0, 255),
            ]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['posting' => "Posting dibatalkan, stok tidak berubah: {$line->item?->code} — {$e->getMessage()}"]);
        }
        StockAdjustment::create([
            'stock_adjustment_line_id' => $line->id, 'item_id' => $line->item_id, 'warehouse_id' => $doc->warehouse_id,
            'qty_before' => $movement->actual_before, 'qty_after' => $movement->actual_after, 'difference' => $movement->actual_after - $movement->actual_before,
            'reason' => mb_substr((StockAdjustmentDoc::REASONS[$doc->reason] ?? $doc->reason)." ({$doc->number})", 0, 255), 'stock_movement_id' => $movement->id,
            'approved_by' => $doc->approved_by, 'approved_at' => $doc->approved_at, 'created_by' => $user->id,
        ] + ($serials ? ['serials' => RiSerials::join($serials)] : []));
        $line->update(['stock_before' => $movement->actual_before, 'stock_after' => $movement->actual_after, 'stock_movement_id' => $movement->id]);
    }

    /**
     * Stock down: the serials picked as gone. Stock up by a reversal: the ones the first document wrote off.
     *
     * @return list<string>
     */
    private function serials(StockAdjustmentDoc $doc, StockAdjustmentLine $line, array $picked): array
    {
        if (! $line->item?->manage_sn || ! SchemaCache::hasColumn('stock_adjustments', 'serials')) {
            return [];
        }
        $stock = app(SerialStock::class);
        if ($line->difference < 0) {
            return $stock->lost($line->item->code, abs($line->difference), $picked, "serials.{$line->id}");
        }
        if (! $doc->reversal_of_id) {
            return [];
        }
        $first = StockAdjustment::where('item_id', $line->item_id)
            ->whereIn('stock_adjustment_line_id', StockAdjustmentLine::where('stock_adjustment_doc_id', $doc->reversal_of_id)->pluck('id'))->value('serials');

        return array_slice($stock->stillLost($line->item->code, $first, (string) $doc->reversalOf?->number), 0, (int) floor($line->difference + 0.0001));
    }

    /**
     * A posted one is never edited: a reversal is a new draft that takes its difference back off the stock of today,
     * through the whole approval. One live reversal per document.
     */
    public function reverse(StockAdjustmentDoc $doc, User $user, string $reason): StockAdjustmentDoc
    {
        $reason = $this->required($reason, 'Tulis alasan reversal.');

        return DB::transaction(function () use ($doc, $user, $reason) {
            $doc = $this->lock($doc, [StockAdjustmentDoc::POSTED]);
            if ($live = $doc->reversals()->whereNotIn('status', [StockAdjustmentDoc::CANCELLED])->first()) {
                throw ValidationException::withMessages(['status' => "{$doc->number} sudah punya reversal: {$live->number}."]);
            }
            $lines = $doc->lines()->get()->filter(fn ($l) => abs($l->difference) >= self::EPS);
            $now = $this->stock($doc->warehouse_id, $lines->pluck('item_id')->all());
            $made = StockAdjustmentDoc::create([
                'number' => $this->numbers->nextShort('ADJ'), 'adjustment_date' => now()->toDateString(), 'warehouse_id' => $doc->warehouse_id, 'reason' => $doc->reason,
                'notes' => mb_substr("Reversal {$doc->number}: {$reason}", 0, 2000), 'status' => StockAdjustmentDoc::DRAFT, 'reversal_of_id' => $doc->id, 'created_by' => $user->id,
            ]);
            $this->writeLines($made, $lines->map(function ($l) use ($now) {
                $target = round(($now[$l->item_id] ?? 0.0) - $l->difference, 2);
                if ($target < 0) {
                    throw ValidationException::withMessages(['lines' => "Stok {$l->item?->code} tinggal ".($now[$l->item_id] ?? 0).', tidak cukup untuk reversal.']);
                }

                return ['item_id' => $l->item_id, 'actual_qty' => $target, 'note' => 'Reversal'];
            })->values()->all());
            $this->event($made, $user, 'CREATED', null, StockAdjustmentDoc::DRAFT, "Reversal dari {$doc->number}: {$reason}", ['reversal_of' => $doc->number]);
            $this->event($doc, $user, 'REVERSAL_CREATED', null, null, $reason, ['reversal' => $made->number]);

            return $made;
        });
    }

    /** Entered in Accurate too: from now on Accurate's own quantity carries it (StockwiseNet stops adding it). */
    public function markAccurate(StockAdjustmentDoc $doc, User $user): StockAdjustmentDoc
    {
        return DB::transaction(function () use ($doc, $user) {
            $doc = $this->lock($doc, [StockAdjustmentDoc::POSTED]);
            if ($doc->accurate_recorded_at) {
                throw ValidationException::withMessages(['status' => "{$doc->number} sudah ditandai tercatat di Accurate."]);
            }
            $doc->update(['accurate_recorded_by' => $user->id, 'accurate_recorded_at' => now()]);
            $this->event($doc, $user, 'ACCURATE_RECORDED', null, null, null);

            return $doc;
        });
    }

    // ------------------------------------------------------------------ who may do what now

    public function canCancel(StockAdjustmentDoc $doc, User $user): bool
    {
        return match (true) {
            in_array($doc->status, [StockAdjustmentDoc::POSTED, StockAdjustmentDoc::CANCELLED], true) => false,
            (int) $doc->created_by === (int) $user->id => true,
            $doc->status === StockAdjustmentDoc::SUBMITTED => $user->hasPermission(self::APPROVE),
            $doc->status === StockAdjustmentDoc::APPROVED => $user->hasPermission(self::APPROVE) || $user->hasPermission(self::POST),
            default => false,
        };
    }

    /** @return array<string, bool> */
    public function abilities(StockAdjustmentDoc $doc, User $user): array
    {
        $mine = (int) $doc->created_by === (int) $user->id;
        $creator = $mine || (int) $doc->submitted_by === (int) $user->id;

        return [
            'edit' => $mine && $user->hasPermission(self::CREATE) && in_array($doc->status, StockAdjustmentDoc::EDITABLE, true),
            'submit' => $mine && $user->hasPermission(self::CREATE) && $doc->status === StockAdjustmentDoc::DRAFT,
            'decide' => $doc->status === StockAdjustmentDoc::SUBMITTED && ! $creator && $user->hasPermission(self::APPROVE),
            'post' => $doc->status === StockAdjustmentDoc::APPROVED && ! $creator && $user->hasPermission(self::POST),
            'reopen' => $doc->status === StockAdjustmentDoc::APPROVED && ($mine || $user->hasPermission(self::POST) || $user->hasPermission(self::APPROVE)),
            'cancel' => $this->canCancel($doc, $user),
            'reverse' => $doc->status === StockAdjustmentDoc::POSTED && $user->hasPermission(self::CREATE),
            'mark_accurate' => $doc->status === StockAdjustmentDoc::POSTED && ! $doc->accurate_recorded_at && $user->hasPermission(self::POST),
        ];
    }

    /**
     * Why this document cannot go on now, in words (empty: nothing in the way).
     *
     * @param  Collection<int, StockAdjustmentLine>|null  $lines
     * @return list<string>
     */
    public function conflicts(StockAdjustmentDoc $doc, ?Collection $lines = null): array
    {
        $lines ??= $doc->lines()->with('item:id,code,is_active')->get();
        $ids = $lines->pluck('item_id')->all();
        $rows = Inventory::where('warehouse_id', $doc->warehouse_id)->whereIn('item_id', $ids)->get(['item_id', 'actual_qty', 'reserved_qty'])->keyBy('item_id');
        $other = DB::table('stock_adjustment_lines as l')->join('stock_adjustment_docs as d', 'd.id', '=', 'l.stock_adjustment_doc_id')
            ->where('d.warehouse_id', $doc->warehouse_id)->where('d.id', '!=', $doc->id)->whereIn('d.status', StockAdjustmentDoc::PENDING)
            ->whereIn('l.item_id', $ids)->pluck('d.number', 'l.item_id');
        // an internal opname only (an Accurate mirror counts nothing here)
        $statuses = collect(self::OPNAME_RUNNING)->flatMap(fn ($s) => StockOpname::statusesFor($s))->unique()->all();
        $opname = DB::table('stock_opname_items as l')->join('stock_opnames as o', 'o.id', '=', 'l.stock_opname_id')
            ->where('l.warehouse_id', $doc->warehouse_id)->whereNull('o.accurate_itemadj_id')->whereIn('o.status', $statuses)
            ->whereIn('l.item_id', $ids)->pluck('o.number', 'l.item_id');
        $out = [];
        foreach ($lines as $l) {
            $code = $l->item?->code ?? "#{$l->item_id}";
            $actual = round((float) ($rows[$l->item_id]->actual_qty ?? 0), 2);
            $reserved = round((float) ($rows[$l->item_id]->reserved_qty ?? 0), 2);
            if (abs($actual - $l->system_qty) >= self::EPS) {
                $out[] = "Stok {$code} berubah dari {$this->num($l->system_qty)} menjadi {$this->num($actual)}.";
            }
            if ($l->actual_qty < 0) {
                $out[] = "Stok {$code} tidak boleh negatif.";
            } elseif ($l->actual_qty + self::EPS < $reserved && abs($l->difference) >= self::EPS) {
                $out[] = "{$this->num($reserved)} {$code} sedang dipesan Delivery Order: stok tidak bisa menjadi {$this->num($l->actual_qty)}.";
            }
            if (isset($other[$l->item_id])) {
                $out[] = "{$code} masih ada di {$other[$l->item_id]} yang belum diposting.";
            }
            if (isset($opname[$l->item_id])) {
                $out[] = "{$code} sedang dihitung di Stock Opname {$opname[$l->item_id]}.";
            }
        }

        return $out;
    }

    /** @return array{lines:int, differ:int, plus_qty:float, minus_qty:float, net_qty:float} */
    public function totals(Collection $lines): array
    {
        $plus = round((float) $lines->filter(fn ($l) => $l->difference > 0)->sum('difference'), 2);
        $minus = round((float) $lines->filter(fn ($l) => $l->difference < 0)->sum('difference'), 2);

        return ['lines' => $lines->count(), 'differ' => $lines->filter(fn ($l) => abs($l->difference) >= self::EPS)->count(), 'plus_qty' => $plus, 'minus_qty' => $minus, 'net_qty' => round($plus + $minus, 2)];
    }

    /**
     * The stock of these items in a warehouse now (0 for an item it never had).
     *
     * @param  list<int>  $itemIds
     * @return array<int, float>
     */
    public function stock(int $warehouseId, array $itemIds): array
    {
        $rows = Inventory::where('warehouse_id', $warehouseId)->whereIn('item_id', $itemIds)->pluck('actual_qty', 'item_id');

        return collect($itemIds)->mapWithKeys(fn ($id) => [(int) $id => round((float) ($rows[$id] ?? 0), 2)])->all();
    }

    // ------------------------------------------------------------------ inside

    private function header(array $data): array
    {
        if (! Warehouse::whereKey($data['warehouse_id'])->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['warehouse_id' => 'Gudang tidak ditemukan atau tidak aktif.']);
        }
        if ($data['reason'] === 'OTHER' && blank($data['notes'] ?? null)) {
            throw ValidationException::withMessages(['notes' => 'Alasan Other: tulis penjelasannya di Notes.']);
        }

        return ['adjustment_date' => $data['adjustment_date'], 'warehouse_id' => (int) $data['warehouse_id'], 'reason' => $data['reason'],
            'notes' => filled($data['notes'] ?? null) ? mb_substr(trim($data['notes']), 0, 2000) : null, 'stock_opname_id' => $data['stock_opname_id'] ?? null];
    }

    /** @param  list<array{item_id:int, actual_qty:float|string, note?:?string}>  $rows */
    private function writeLines(StockAdjustmentDoc $doc, array $rows): void
    {
        $ids = array_map(fn ($r) => (int) $r['item_id'], $rows);
        $items = Item::whereIn('id', $ids)->get(['id', 'code', 'unit_id', 'is_active', 'product_kind'])->keyBy('id');
        $stock = $this->stock($doc->warehouse_id, $ids);
        foreach ($rows as $i => $r) {
            $item = $items->get((int) $r['item_id']);
            if (! $item || ! $item->is_active) {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => 'Barang tidak ditemukan atau tidak aktif di Master Item.']);
            }
            if ($item->product_kind === 'JASA') {
                throw ValidationException::withMessages(["lines.{$i}.item_id" => "{$item->code} adalah Jasa: tidak punya stok."]);
            }
            $actual = round((float) $r['actual_qty'], 2);
            if ($actual < 0) {
                throw ValidationException::withMessages(["lines.{$i}.actual_qty" => "Stok aktual {$item->code} tidak boleh negatif."]);
            }
            // the system's own figure, never what the browser says
            $system = $stock[$item->id];
            $doc->lines()->create(['item_id' => $item->id, 'unit_id' => $item->unit_id, 'system_qty' => $system, 'actual_qty' => $actual,
                'difference' => round($actual - $system, 2), 'note' => filled($r['note'] ?? null) ? mb_substr(trim($r['note']), 0, 255) : null]);
        }
    }

    /** what a change is compared on, for the audit trail */
    private function picture(StockAdjustmentDoc $doc): array
    {
        return ['date' => $doc->adjustment_date?->toDateString(), 'warehouse' => Warehouse::whereKey($doc->warehouse_id)->value('code'), 'reason' => $doc->reason, 'notes' => $doc->notes]
            + $doc->lines()->with('item:id,code')->get()->mapWithKeys(fn ($l) => [($l->item?->code ?? "#{$l->item_id}") => "{$this->num($l->system_qty)} → {$this->num($l->actual_qty)}".($l->note ? " ({$l->note})" : '')])->all();
    }

    /** @param  list<string>  $allowed */
    private function lock(StockAdjustmentDoc $doc, array $allowed): StockAdjustmentDoc
    {
        $locked = StockAdjustmentDoc::whereKey($doc->id)->lockForUpdate()->firstOrFail();
        $this->assertStatus($locked, $allowed);

        return $locked;
    }

    /** @param  list<string>  $allowed */
    private function assertStatus(StockAdjustmentDoc $doc, array $allowed): void
    {
        if (! in_array($doc->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => "Aksi ini tidak bisa dilakukan pada status {$doc->status}."]);
        }
    }

    private function onlyCreator(StockAdjustmentDoc $doc, User $user, string $what): void
    {
        if ((int) $doc->created_by !== (int) $user->id) {
            throw ValidationException::withMessages(['status' => "Hanya pembuatnya yang bisa {$what} Stock Adjustment ini."]);
        }
    }

    /** No self-approval, for anyone. */
    private function notTheCreator(StockAdjustmentDoc $doc, User $user): void
    {
        if (in_array((int) $user->id, array_map('intval', [$doc->created_by, $doc->submitted_by]), true)) {
            throw ValidationException::withMessages(['status' => 'Pembuat tidak boleh menyetujui / menolak Stock Adjustment-nya sendiri.']);
        }
    }

    /** @param  list<string>  $conflicts */
    private function refuse(array $conflicts, string $then, string $field = 'lines'): void
    {
        if ($conflicts !== []) {
            $more = count($conflicts) - 5;
            throw ValidationException::withMessages([$field => implode(' ', array_slice($conflicts, 0, 5)).($more > 0 ? " (+{$more} lagi)" : '')." {$then}"]);
        }
    }

    private function event(StockAdjustmentDoc $doc, User $user, string $event, ?string $from, ?string $to, ?string $note = null, array $meta = []): void
    {
        StockAdjustmentEvent::create([
            'stock_adjustment_doc_id' => $doc->id, 'event' => $event, 'from_status' => $from, 'to_status' => $to, 'note' => $this->text($note), 'meta' => $meta ?: null,
            'user_id' => $user->id, 'user_name' => mb_substr((string) $user->name, 0, 120), 'ip' => request()?->ip(), 'created_at' => now(),
        ]);
    }

    /** a notification never stops a step */
    private function notify(\Closure $send): void
    {
        rescue($send, null, true);
    }

    private function required(string $text, string $message): string
    {
        return $this->text($text) ?? throw ValidationException::withMessages(['reason' => $message]);
    }

    private function text(?string $text): ?string
    {
        return filled($text) ? mb_substr(trim($text), 0, 500) : null;
    }

    private function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }
}
