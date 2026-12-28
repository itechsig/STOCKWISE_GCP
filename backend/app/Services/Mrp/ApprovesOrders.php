<?php

namespace App\Services\Mrp;

use App\Models\MrpProduction;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A Manufacturing / Disassembly / Sales Order (that one by the Direktur only: stageOf) is approved before anything starts: DRAFT → WAITING (Manager, then Direktur) →
 * CONFIRMED, or back to DRAFT with a note. A Direktur without the Manager right may approve at the Manager step
 * (it then skips the Manager), as for an Item Request and a Purchase Request.
 */
trait ApprovesOrders
{
    /** Until the migration has run, an order is confirmed at once (as before) and always has a BoM. */
    public static function approvalReady(): bool
    {
        return SchemaCache::hasColumn('mrp_productions', 'approval_stage') && SchemaCache::hasColumn('disassembly_orders', 'approval_stage');
    }

    /** permission prefix: mrp / disassembly / so */
    abstract public static function approvalModule(): string;

    abstract private function logStep(Model $order, string $action, User $user, ?string $from, ?string $to, ?string $note): void;

    /** Whose turn it is while it waits. An order the Manager has no say in always waits for the Direktur. */
    public static function stageOf(Model $order): ?string
    {
        return $order->status === 'WAITING' ? $order->approval_stage : null;
    }

    /** May this user decide it now? */
    public static function canDecide(User $user, Model $order): bool
    {
        if ($order->status !== 'WAITING') {
            return false;
        }
        $module = static::approvalModule();

        return $user->hasPermission("{$module}.approve_director")
            || (static::stageOf($order) === 'MANAGER' && $user->hasPermission("{$module}.approve_manager"));
    }

    /** What the pages show of the approval (null until the migration has run). */
    public static function approvalInfo(Model $order, User $user): ?array
    {
        if (! self::approvalReady()) {
            return null;
        }
        $names = DB::table('users')->whereIn('id', array_filter([$order->submitted_by, $order->approved_manager_by, $order->approved_director_by]))->pluck('name', 'id');
        $step = fn (string $s) => ['at' => $order->{"{$s}_at"}?->copy()->timezone(config('app.timezone'))->toIso8601String(), 'by' => $names[$order->{"{$s}_by"}] ?? null];
        $module = static::approvalModule();

        return [
            'stage' => static::stageOf($order),
            'can_decide' => static::canDecide($user, $order),
            'skips_manager' => static::stageOf($order) === 'MANAGER' && ! $user->hasPermission("{$module}.approve_manager"),
            'submitted' => $step('submitted'), 'manager' => $step('approved_manager'), 'director' => $step('approved_director'),
            'return_note' => $order->status === 'DRAFT' ? $order->return_note : null,
        ];
    }

    /** DRAFT → WAITING for the Manager (or at once for the Direktur). $order is locked and checked by the caller. */
    private function submitToApproval(Model $order, User $user, ?string $note): void
    {
        $order->update([
            'status' => 'WAITING', 'approval_stage' => 'MANAGER', 'submitted_at' => now(), 'submitted_by' => $user->id, 'return_note' => null,
            'approved_manager_at' => null, 'approved_manager_by' => null, 'approved_director_at' => null, 'approved_director_by' => null,
        ]);
        $direct = static::stageOf($order) === 'DIREKTUR';
        if ($direct) {
            $order->update(['approval_stage' => 'DIREKTUR']);
        }
        $this->logStep($order, 'SUBMITTED', $user, 'DRAFT', 'WAITING', $note);
        $module = static::approvalModule();
        $this->tell(fn () => NotificationDispatcher::toPermission($module.($direct ? '.approve_director' : '.approve_manager'), $module, 'info', "{$order->number} menunggu approval ".($direct ? 'Direktur' : 'Manager'),
            "{$user->name} mengajukan ".$this->approvalSubject($order).'.', $this->approvalLink($order), $user->id));
    }

    /** The Manager / Direktur approves, or returns it to draft (a note is required). */
    public function decide(Model $order, User $user, bool $approve, ?string $note): Model
    {
        abort_unless(self::approvalReady(), 409, 'Migrasi approval produksi belum dijalankan.');
        $note = ($note = trim((string) $note)) === '' ? null : mb_substr($note, 0, 500);

        return DB::transaction(function () use ($order, $user, $approve, $note) {
            $order = $order::lockForUpdate()->findOrFail($order->id);
            if ($order->status !== 'WAITING') {
                throw ValidationException::withMessages(['status' => "{$order->number} tidak sedang menunggu approval."]);
            }
            abort_unless(static::canDecide($user, $order), 403, 'Dokumen ini menunggu approval dari pihak lain.');
            $module = static::approvalModule();
            $owner = $order->submitted_by ?? $order->created_by;
            if (! $approve) {
                if ($note === null) {
                    throw ValidationException::withMessages(['note' => 'Tulis apa yang perlu diperbaiki.']);
                }
                $order->update(['status' => 'DRAFT', 'approval_stage' => null, 'return_note' => $note]);
                $this->logStep($order, 'RETURNED', $user, 'WAITING', 'DRAFT', $note);
                $this->tell(fn () => NotificationDispatcher::toUser($owner, $module, 'warning', "{$order->number} dikembalikan", "{$user->name}: {$note}", $this->orderLink($order)));

                return $order->refresh();
            }
            // the Manager's step; a Direktur without the Manager right approves it straight away
            if (static::stageOf($order) === 'MANAGER' && $user->hasPermission("{$module}.approve_manager")) {
                $order->update(['approval_stage' => 'DIREKTUR', 'approved_manager_at' => now(), 'approved_manager_by' => $user->id]);
                $this->logStep($order, 'APPROVED_MANAGER', $user, 'WAITING', 'WAITING', $note);
                $this->tell(fn () => NotificationDispatcher::toPermission("{$module}.approve_director", $module, 'info', "{$order->number} menunggu approval Direktur",
                    "Disetujui Manager ({$user->name}).", $this->approvalLink($order), $user->id));

                return $order->refresh();
            }
            $order->update(['status' => 'CONFIRMED', 'approval_stage' => null, 'approved_director_at' => now(), 'approved_director_by' => $user->id,
                'confirmed_at' => now(), 'confirmed_by' => $user->id]);
            $this->logStep($order, 'APPROVED_DIRECTOR', $user, 'WAITING', 'CONFIRMED', $note);
            $this->tell(fn () => NotificationDispatcher::toUser($owner, $module, 'success', "{$order->number} disetujui",
                "Disetujui {$user->name}: bisa dimulai.".($note ? " Catatan: {$note}" : ''), $this->orderLink($order)));

            return $order->refresh();
        });
    }

    /** what is asked, in a few words */
    private function approvalSubject(Model $order): string
    {
        return "{$order->product_name} × ".MrpQty::show($order->planned_qty)." {$order->base_unit}";
    }

    private function orderLink(Model $order): string
    {
        return $order instanceof MrpProduction ? "/mrp/orders/{$order->id}" : "/disassembly/orders/{$order->id}";
    }

    private function approvalLink(Model $order): string
    {
        return '/approvals?sel='.($order instanceof MrpProduction ? 'MO' : 'DSA')."-{$order->id}";
    }

    /** a notification never stops the step itself */
    private function tell(callable $send): void
    {
        DB::afterCommit(fn () => rescue($send, null, false));
    }
}
