<?php

namespace App\Services;

use App\Models\ItemRequest;
use App\Models\ItemRequestApproval;
use App\Models\PpbDraft;
use App\Models\TrackingPhoto;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Tracking\TrackingPhotoService;
use App\Support\RequestOrigin;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The approvals of a Request Barang whose lines admin gudang proposed to give from stock (NPBG):
 *
 *   CEK_LAPANGAN      → Ready Order, a Sales Order's goods only: the field warehouse checks them against the system (item_request.handover)
 *   APPROVAL_MANAGER  → Manager approves (item_request.approve_manager)
 *   APPROVAL_DIREKTUR → Direktur approves (item_request.approve_director)
 *   then Gudang fulfils it from real stock — ItemRequestFulfillmentService
 *
 * Each approver may change the approved quantity of a line (lower or higher than asked), send the request back
 * to admin gudang (PERLU_PERBAIKAN), or reject it (DITOLAK). The approved quantity is the official
 * need; once approved the system gives what the stock has (NPBG, maybe partial) and puts the rest
 * in a Draft PPB (ItemRequestFulfillmentService::allocate). The Direktur may act while it still waits
 * for the Manager (bypass: the Manager step is logged as approved automatically); whoever holds both
 * rights (e.g. super_admin) still goes step by step. Every step is logged in item_request_approvals.
 */
class ItemRequestApprovalService
{
    /** Legacy (one serah terima per request, before fulfilments): its photos. */
    public const PHOTO_ENTITY = 'item_request';

    /** Ready Order: verified by the warehouse admin, the goods themselves are looked at before anybody approves (2026-12-31) */
    public const FIELD_CHECK = 'CEK_LAPANGAN';

    /** status => [log stage, permission, who, next status] */
    public const STAGES = [
        self::FIELD_CHECK => ['LAPANGAN', self::HANDOVER_PERMISSION, 'Lapangan Gudang', 'APPROVAL_MANAGER'],
        'APPROVAL_MANAGER' => ['MANAGER', 'item_request.approve_manager', 'Manager', 'APPROVAL_DIREKTUR'],
        'APPROVAL_DIREKTUR' => ['DIREKTUR', 'item_request.approve_director', 'Direktur', 'DISIAPKAN'],
    ];

    public const HANDOVER_PERMISSION = 'item_request.handover';

    /** Every permission that sees the Approval page. */
    public const PERMISSIONS = ['item_request.approve_manager', 'item_request.approve_director', 'item_request.handover'];

    public const STATUS_LABELS = [
        'MENUNGGU' => 'Menunggu admin',
        'DIPROSES' => 'Diproses admin gudang',
        'PERLU_PERBAIKAN' => 'Perlu perbaikan',
        'CEK_LAPANGAN' => 'Ready Order: cek lapangan',
        'APPROVAL_MANAGER' => 'Persetujuan Manajer',
        'APPROVAL_DIREKTUR' => 'Persetujuan Direktur',
        'DISIAPKAN' => 'Siapkan & serah terima gudang',
        'SIAP_DISERAHKAN' => 'Siap serah terima',
        'DIPENUHI_SEBAGIAN' => 'Dipenuhi sebagian',
        'MENUNGGU_PENGADAAN' => 'Menunggu pengadaan',
        'MENUNGGU_BARANG' => 'Menunggu barang',
        'SELESAI' => 'Selesai',
        'DITOLAK' => 'Ditolak',
        'DIBATALKAN' => 'Dibatalkan',
        // a line whose rest was closed officially
        'DITUTUP' => 'Ditutup',
    ];

    /** The statuses this user acts on: the approval steps they hold, and Gudang's preparing / serah terima. */
    public static function actionableStatuses(User $user): array
    {
        $out = [];
        foreach (self::STAGES as $status => [, $perm]) {
            if ($user->hasPermission($perm)) {
                $out[] = $status;
            }
        }
        // the Direktur also sees what still waits for the Manager (bypass)
        if (self::bypassesManager($user) && ! in_array('APPROVAL_MANAGER', $out, true)) {
            array_unshift($out, 'APPROVAL_MANAGER');
        }
        if ($user->hasPermission(self::HANDOVER_PERMISSION)) {
            array_push($out, 'DISIAPKAN', 'SIAP_DISERAHKAN');
        }

        return $out;
    }

    /** A Direktur without the Manager right approves over the Manager's head. */
    public static function bypassesManager(User $user): bool
    {
        return $user->hasPermission('item_request.approve_director') && ! $user->hasPermission('item_request.approve_manager');
    }

    /** Who this user approves as on the request's current step: MANAGER / DIREKTUR, or null. */
    public static function actsAs(User $user, ItemRequest $request): ?string
    {
        if ($request->status === 'APPROVAL_MANAGER' && self::bypassesManager($user)) {
            return 'DIREKTUR';
        }
        $stage = self::STAGES[$request->status] ?? null;

        return $stage && $user->hasPermission($stage[1]) ? $stage[0] : null;
    }

    public static function canAct(User $user, ItemRequest $request): bool
    {
        return in_array($request->status, self::actionableStatuses($user), true) && ! self::ownVerification($user, $request);
    }

    /** The goods are checked by somebody else than who verified the request. */
    public static function ownVerification(User $user, ItemRequest $request): bool
    {
        return $request->status === self::FIELD_CHECK && (int) $request->processed_by === (int) $user->id && ! $user->hasRole('super_admin');
    }

    /** What waits for this user: their steps, without the goods they verified themselves. */
    public static function waitingFor($query, User $user, array $statuses)
    {
        return $query->whereIn('status', $statuses)->when(! $user->hasRole('super_admin'), fn ($q) => $q->where(fn ($w) => $w->where('status', '!=', self::FIELD_CHECK)
            ->orWhereNull('processed_by')->orWhere('processed_by', '!=', $user->id)));
    }

    /**
     * The goods the field warehouse has to find: per line what the system says can be given from stock now.
     *
     * @return list<array{line_id:int, name:string, code:?string, qty:float, unit:?string, short:float}>
     */
    public static function toCheck(ItemRequest $request): array
    {
        return collect(app(ItemRequestFulfillmentService::class)->plan($request))->filter(fn ($p) => $p['suggested'] > 0)->map(fn ($p) => [
            'line_id' => $p['line_id'], 'name' => $p['item_description'] ?? $p['deskripsi'], 'code' => $p['kode_barang'], 'qty' => $p['suggested'], 'unit' => $p['satuan'],
            'short' => round($p['remaining'] - $p['suggested'], 2), // not in stock: bought after the approval
        ])->values()->all();
    }

    /** What was found in the warehouse, as the log of the check says it. @param array<int, array{0:string, 1:float}> $goods line id => item, quantity */
    public static function goodsNote(array $goods): string
    {
        ksort($goods);

        $note = 'Barang sesuai: '.implode(', ', array_map(fn ($g) => $g[0].' '.rtrim(rtrim(number_format($g[1], 2, ',', '.'), '0'), ','), $goods));

        // the log keeps 500 characters: a long list ends with its fingerprint, so it still tells two lists apart
        return mb_strlen($note) > 500 ? mb_substr($note, 0, 480).'… #'.substr(md5($note), 0, 12) : $note;
    }

    /** Whether the goods now taken from stock are the ones that were checked: stock may have come or gone since. */
    public static function wasChecked(ItemRequest $request, string $goods): bool
    {
        return ItemRequestApproval::where(['item_request_id' => $request->id, 'stage' => 'LAPANGAN', 'action' => 'APPROVE'])->orderByDesc('id')->value('note') === $goods;
    }

    /** Who checked the goods of a Sales Order after its last verification, or null. @return array{by:string, at:?string, photo:bool}|null */
    public static function readyCheck(ItemRequest $request): ?array
    {
        $log = ItemRequestApproval::where('item_request_id', $request->id)->whereIn('stage', ['ADMIN', 'LAPANGAN'])->orderByDesc('id')->first();

        return $log?->stage === 'LAPANGAN' && $log->action === 'APPROVE' ? ['by' => $log->user_name, 'at' => $log->created_at?->copy()->timezone(config('app.timezone'))->toIso8601String(),
            'photo' => TrackingPhoto::where(['entity' => self::PHOTO_ENTITY, 'entity_id' => $request->id, 'slot' => 'ready'])->exists()] : null;
    }

    public function log(ItemRequest $request, string $stage, string $action, ?User $user, ?string $note = null): void
    {
        ItemRequestApproval::create([
            'item_request_id' => $request->id, 'stage' => $stage, 'action' => $action,
            'note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null,
            'user_id' => $user?->id, 'user_name' => $user?->name ?? 'Sistem', 'created_at' => now(),
        ]);
    }

    /** Admin gudang finished validating: a request with NPBG lines goes to the Manager. */
    public function submitted(ItemRequest $request, User $admin): void
    {
        $this->log($request, 'ADMIN', 'VALIDASI', $admin);
        $this->notifyStage($request, $admin->id, false); // the requester already hears "diproses"
    }

    /**
     * APPROVE (optionally changing line quantities) moves the request one step on; RETURN sends it
     * back to admin gudang to fix (with a reason); REJECT (with a reason) ends it.
     *
     * @param  array<int, float>  $quantities  line id => approved quantity (any amount above 0)
     * @param  list<int>  $checked  Ready Order: the lines whose goods were found as the system says
     */
    public function decide(ItemRequest $request, User $user, string $action, ?string $note, array $quantities = [], array $checked = [], ?string $photo = null): ItemRequest
    {
        $approvalNote = null;
        $bypassed = false;
        DB::transaction(function () use (&$request, $user, $action, $note, $quantities, $checked, $photo, &$approvalNote, &$bypassed) {
            $request = ItemRequest::lockForUpdate()->findOrFail($request->id);
            $stage = self::STAGES[$request->status] ?? null;
            if (! $stage) {
                throw ValidationException::withMessages(['status' => 'Request ini sedang tidak menunggu approval ('.self::label($request->status).').']);
            }
            [$logStage, $perm, $who, $next] = $stage;
            // Direktur at the Manager step: acts as Direktur, the Manager step is approved for them
            $bypass = $request->status === 'APPROVAL_MANAGER' && self::bypassesManager($user);
            $bypassed = $bypass && $action === 'APPROVE';
            if ($bypass) {
                [$logStage, , , $next] = self::STAGES['APPROVAL_DIREKTUR'];
            } elseif (! $user->hasPermission($perm)) {
                throw ValidationException::withMessages(['status' => "Tahap ini menunggu {$who}. Anda tidak punya hak approval {$who}."]);
            }
            if (in_array($action, ['REJECT', 'RETURN'], true) && trim((string) $note) === '') {
                throw ValidationException::withMessages(['note' => $action === 'REJECT' ? 'Tulis alasan penolakan.' : 'Tulis apa yang perlu diperbaiki.']);
            }
            if ($request->status === self::FIELD_CHECK) {
                if (self::ownVerification($user, $request)) {
                    throw ValidationException::withMessages(['status' => 'Barang dicek orang lapangan lain, bukan yang memverifikasi request ini.']);
                }
                if ($action === 'REJECT') {
                    throw ValidationException::withMessages(['status' => 'Kalau barangnya tidak sesuai, kembalikan ke admin gudang.']);
                }
                if ($action === 'APPROVE') {
                    $goods = self::toCheck($request);
                    if ($left = array_filter($goods, fn ($g) => ! in_array($g['line_id'], $checked, true))) {
                        throw ValidationException::withMessages(['checked' => 'Cek dulu: '.implode(', ', array_column($left, 'name')).'.']);
                    }
                    $quantities = [];
                    $note = self::goodsNote(collect($goods)->mapWithKeys(fn ($g) => [$g['line_id'] => [$g['code'] ?: $g['name'], $g['qty']]])->all());
                    $photos = app(TrackingPhotoService::class);
                    // the photo of an earlier check does not count any more
                    ($old = TrackingPhoto::where(['entity' => self::PHOTO_ENTITY, 'entity_id' => $request->id, 'slot' => 'ready'])->first()) && $photos->delete($old);
                    $photo && $photos->putDataUrl(self::PHOTO_ENTITY, $request->id, 'ready', $photo, 'bukti-ready-order', $user->id);
                }
            }

            if ($action === 'REJECT') {
                $this->log($request, $logStage, 'REJECT', $user, $note);
                // nothing was issued yet (NPBG comes with Gudang's fulfilment); its open drafts go too
                PpbDraft::where('item_request_id', $request->id)->where('status', 'DRAFT')->update(['status' => 'DIBATALKAN']);
                $request->update(['status' => 'DITOLAK']);
            } elseif ($action === 'RETURN') {
                $this->log($request, $logStage, 'RETURN', $user, $note);
                // the proposed (NPBG) lines are decided again; the PPB ones already follow purchasing
                // back to what was asked: the verification converts again, at the ratio of that moment
                $request->lines()->where('decision', 'NPBG')->whereNotNull('requested_qty')->get()->each(fn ($l) => $l->update(['qty' => $l->requested_qty, 'satuan' => $l->requested_unit, 'requested_qty' => null, 'requested_unit' => null, 'unit_ratio' => null]));
                $request->lines()->where('decision', 'NPBG')->update(['decision' => null, 'approved_qty' => null, 'decided_by' => null, 'decided_at' => null]);
                $request->update(['status' => 'PERLU_PERBAIKAN']);
            } else {
                SalesOrderService::assertNotUnderReview($request);
                $changed = [];
                foreach ($request->lines()->where('decision', 'NPBG')->get() as $l) {
                    if (! array_key_exists($l->id, $quantities)) {
                        continue;
                    }
                    $q = round((float) $quantities[$l->id], 2);
                    if ($q <= 0) {
                        throw ValidationException::withMessages(["quantities.{$l->id}" => "Jumlah disetujui {$l->deskripsi_barang} harus lebih dari 0."]);
                    }
                    if ($q > (float) $l->qty + 0.0001 && RequestOrigin::isSale($request)) {
                        throw ValidationException::withMessages(["quantities.{$l->id}" => "{$l->deskripsi_barang}: tidak boleh lebih dari jumlah di Sales Order."]);
                    }
                    if (abs($q - (float) $l->approved_qty) > 0.0001) {
                        $changed[] = "{$l->deskripsi_barang} {$this->num($l->approved_qty)}→{$this->num($q)}";
                        $l->update(['approved_qty' => $q]);
                    }
                }
                $logNote = trim(($changed ? 'Jumlah disetujui diubah: '.implode(', ', $changed).'. ' : '').(string) $note);
                $approvalNote = $logNote !== '' && $logStage !== 'LAPANGAN' ? $logNote : null;
                if ($bypass) {
                    $this->log($request, 'MANAGER', 'APPROVE', $user, "Disetujui otomatis: Direktur {$user->name} langsung approve (bypass)");
                }
                $this->log($request, $logStage, 'APPROVE', $user, $logNote);
                $request->update(['status' => $next]);
                if ($next === 'DISIAPKAN') {
                    // approved: the system gives from the real stock (NPBG, maybe partial) and buys the rest (Draft PPB)
                    $request = app(ItemRequestFulfillmentService::class)->allocate($request)->refresh();
                    // a Sales Order's goods were checked before the approvals: they may be picked up at once
                    if (RequestOrigin::isSale($request) && self::readyCheck($request)) {
                        $request = app(ItemRequestFulfillmentService::class)->readyAsChecked($request)->refresh();
                    }
                }
            }
        });

        if ($request->status === 'DITOLAK') {
            NotificationDispatcher::toUser($request->requester_id, 'request', 'warning', "Request {$request->number} ditolak",
                'Alasan: '.trim((string) $note), "/item-requests/{$request->id}");
            NotificationDispatcher::toPermission('item_request.process', 'request', 'warning', "Request {$request->number} ditolak",
                "{$user->name}: ".trim((string) $note), "/item-requests/{$request->id}", $user->id);
        } elseif ($request->status === 'PERLU_PERBAIKAN') {
            NotificationDispatcher::toPermission('item_request.process', 'request', 'warning', "Request {$request->number} perlu perbaikan",
                "{$user->name}: ".trim((string) $note), "/item-requests/{$request->id}", $user->id);
            NotificationDispatcher::toUser($request->requester_id, 'request', 'info', "Request {$request->number}: perlu perbaikan",
                'Admin gudang sedang memperbaiki permintaan Anda.', "/item-requests/{$request->id}");
        } else {
            $this->notifyStage($request, $user->id);
            if ($bypassed) {
                // the Manager knows their step was approved for them
                NotificationDispatcher::toPermission('item_request.approve_manager', 'request', 'info', "{$request->number} disetujui langsung oleh Direktur",
                    "Tahap Manajer disetujui otomatis (bypass oleh {$user->name}).", "/item-requests/{$request->id}", $user->id);
            }
            // a note / changed quantities from the approver: admin gudang and the requester know it too
            if ($approvalNote) {
                $who = $user->hasPermission('item_request.approve_director') && ! $user->hasPermission('item_request.approve_manager') ? 'Direktur' : 'Manager';
                NotificationDispatcher::toPermission('item_request.process', 'request', 'info', "Catatan {$who} untuk {$request->number}",
                    "{$user->name}: {$approvalNote}", "/item-requests/{$request->id}", $user->id);
                NotificationDispatcher::toUser($request->requester_id, 'request', 'info', "Catatan {$who} untuk request {$request->number}",
                    "{$user->name}: {$approvalNote}", "/item-requests/{$request->id}");
            }
        }

        return $request;
    }

    /** Tell whoever acts next (and the requester) that the request moved on. */
    private function notifyStage(ItemRequest $request, ?int $actorId, bool $tellRequester = true): void
    {
        $link = "/approvals?focus={$request->id}";
        $sale = RequestOrigin::isSale($request) ? RequestOrigin::of($request) : null;
        $what = $sale ? "{$request->number} ({$sale['number']} · {$sale['customer']})" : "{$request->number} dari {$request->requester_name}";
        match ($request->status) {
            self::FIELD_CHECK => NotificationDispatcher::toPermission(self::HANDOVER_PERMISSION, 'request', 'info', 'Ready Order: cek barang', "{$what} sudah diverifikasi. Pastikan barang dan jumlahnya sesuai sistem.", $link, $actorId),
            'APPROVAL_MANAGER' => [
                NotificationDispatcher::toPermission('item_request.approve_manager', 'request', 'info', 'Persetujuan Manajer dibutuhkan', "{$what} menunggu persetujuan Anda.", $link, $actorId),
                // the Direktur sees it at once too and may approve it straight away (bypass)
                NotificationDispatcher::toPermission('item_request.approve_director', 'request', 'info', 'Request masuk (menunggu Manajer)', "{$what} menunggu Manajer. Anda bisa langsung approve (bypass).", $link, $actorId),
            ],
            'APPROVAL_DIREKTUR' => NotificationDispatcher::toPermission('item_request.approve_director', 'request', 'info', 'Persetujuan Direktur dibutuhkan', "{$what} sudah disetujui Manajer, menunggu persetujuan Anda.", $link, $actorId),
            'DISIAPKAN' => NotificationDispatcher::toPermission(self::HANDOVER_PERMISSION, 'request', 'info', $sale ? 'Siapkan pengiriman' : 'Siapkan barang', $sale ? "{$what} sudah disetujui. Siapkan barangnya untuk dikirim ke pelanggan." : "{$what} sudah disetujui. Tentukan jumlah yang diserahkan dari stok.", "/item-requests/{$request->id}", $actorId),
            'SIAP_DISERAHKAN' => NotificationDispatcher::toPermission(self::HANDOVER_PERMISSION, 'request', 'info', $sale ? 'Barang siap dikirim' : 'Barang siap diserahkan', "{$what} sudah disetujui, NPBG dibuat dari stok. ".($sale ? 'Kirim ke pelanggan.' : 'Lakukan serah terima.'), "/item-requests/{$request->id}", $actorId),
            default => null,
        };
        if ($tellRequester) {
            NotificationDispatcher::toUser($request->requester_id, 'request', 'info', "Request {$request->number}: ".RequestOrigin::worded($request, self::label($request->status)),
                'Status permintaan Anda diperbarui.', "/item-requests/{$request->id}");
        }
    }

    public static function label(?string $status): string
    {
        return self::STATUS_LABELS[$status] ?? (string) $status;
    }

    private function num(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    }

    /**
     * The steps of a request for the status tracker (app + Cek Permintaan), each
     * done / current / rejected / cancelled / todo / skipped, with when and by whom.
     *
     * @return list<array{key:string,label:string,state:string,at:?string,by:?string,note:?string}>
     */
    public static function timeline(ItemRequest $request): array
    {
        $request->loadMissing(['lines', 'approvals', 'processor:id,name']);
        $logs = $request->approvals;
        $lines = $request->lines;
        $iso = fn ($t) => $t?->copy()->timezone(config('app.timezone'))->toIso8601String();
        $last = fn (string $stage, ?string $action = null) => $logs->where('stage', $stage)
            ->when($action, fn ($c) => $c->where('action', $action))->sortByDesc('id')->first();
        // not decided yet: the full flow is shown (most requests are given from stock)
        $hasNpbg = in_array($request->status, ['MENUNGGU', 'DIPROSES'], true) || $lines->contains(fn ($l) => $l->decision === 'NPBG')
            || $logs->contains(fn ($a) => in_array($a->stage, ['MANAGER', 'DIREKTUR'], true));
        // finished before the fulfilment flow existed (no log of its own)
        $legacy = $request->status === 'SELESAI' && $logs->isEmpty();
        $approved = (float) $lines->sum(fn ($l) => in_array($l->decision, ['NPBG', 'PPB'], true) ? (float) $l->approved_qty : 0);
        $given = (float) $lines->sum('fulfilled_qty');
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');

        $steps = [['key' => 'DIKIRIM', 'label' => 'Request dikirim', 'at' => $iso($request->created_at), 'by' => $request->requester_name, 'note' => null]];
        $valid = $last('ADMIN');
        $steps[] = ['key' => 'VALIDASI', 'label' => 'Divalidasi admin gudang', 'at' => $iso($valid?->created_at ?? (in_array($request->status, ['MENUNGGU', 'DIPROSES', 'PERLU_PERBAIKAN'], true) ? null : $request->processed_at)),
            'by' => $valid?->user_name ?? $request->processor?->name, 'note' => $request->status === 'PERLU_PERBAIKAN' ? $logs->where('action', 'RETURN')->sortByDesc('id')->first()?->note : null];

        // a Sales Order's goods are looked at before the approvals (requests from before 2026-12-31 have no such step)
        if ($request->status === self::FIELD_CHECK || ($last('LAPANGAN') && ! $legacy)) {
            $c = $last('LAPANGAN', 'APPROVE');
            $steps[] = ['key' => 'LAPANGAN', 'label' => 'Ready Order', 'at' => $iso($c?->created_at), 'by' => $c?->user_name, 'note' => null];
        }

        // Gudang prepares and hands over in one step
        $handLabel = RequestOrigin::worded($request, $request->status === 'SIAP_DISERAHKAN' ? 'Siap serah terima' : 'Siapkan & serah terima gudang').($given > 0 && $given + 0.0001 < $approved ? " (sebagian {$num($given)} dari {$num($approved)})" : '');
        if ($legacy) {
            $onlyPpb = $lines->isNotEmpty() && $lines->every(fn ($l) => in_array($l->decision, ['PPB', 'TOLAK'], true)) && $lines->contains(fn ($l) => $l->decision === 'PPB');
            $steps[] = ['key' => 'SELESAI', 'label' => $onlyPpb ? 'Diteruskan ke pembelian (PPB)' : 'Selesai', 'at' => $iso($request->processed_at), 'by' => null, 'note' => null];
        } elseif ($hasNpbg) {
            // until 2026-12-28 the approval of the Sales Order counted for its request too
            $sale = ! $last('MANAGER') && str_starts_with((string) $last('DIREKTUR')?->note, 'Sudah disetujui lewat');
            foreach ($sale ? ['DIREKTUR' => 'Disetujui lewat Sales Order'] : ['MANAGER' => 'Persetujuan Manajer', 'DIREKTUR' => 'Persetujuan Direktur'] as $stage => $label) {
                $log = $last($stage);
                $auto = $stage === 'MANAGER' && $log?->action === 'APPROVE' && str_starts_with((string) $log->note, 'Disetujui otomatis');
                $steps[] = ['key' => $stage, 'label' => $auto ? 'Persetujuan Manajer (otomatis, bypass Direktur)' : $label, 'at' => $iso($log?->created_at),
                    'by' => $auto ? 'bypass Direktur' : $log?->user_name, 'note' => $auto ? null : $log?->note];
            }
            $h = $last('SERAH_TERIMA');
            $steps[] = ['key' => 'SERAH_TERIMA', 'label' => $handLabel, 'at' => $iso($h?->created_at), 'by' => $h?->user_name, 'note' => null];
        } else {
            // only goods to buy: purchasing first, then Gudang hands them over when they arrive
            $s = $last('GUDANG', 'SHORTAGE');
            $steps[] = ['key' => 'PENGADAAN', 'label' => 'Pengadaan (PPB)', 'at' => $iso($s?->created_at ?? $request->processed_at), 'by' => null, 'note' => null];
            $h = $last('SERAH_TERIMA');
            $steps[] = ['key' => 'SERAH_TERIMA', 'label' => $handLabel, 'at' => $iso($h?->created_at), 'by' => $h?->user_name, 'note' => null];
        }

        $keys = array_column($steps, 'key');
        $current = match ($request->status) {
            'MENUNGGU', 'DIPROSES', 'PERLU_PERBAIKAN' => 'VALIDASI',
            self::FIELD_CHECK => 'LAPANGAN',
            'APPROVAL_MANAGER' => 'MANAGER',
            'APPROVAL_DIREKTUR' => 'DIREKTUR',
            // Gudang prepares and hands over: one step
            'DISIAPKAN' => 'SERAH_TERIMA',
            'MENUNGGU_PENGADAAN' => in_array('PENGADAAN', $keys, true) && $given <= 0 ? 'PENGADAAN' : 'SERAH_TERIMA',
            'SIAP_DISERAHKAN', 'DIPENUHI_SEBAGIAN', 'MENUNGGU_BARANG' => 'SERAH_TERIMA',
            'DITOLAK' => ($r = $logs->where('action', 'REJECT')->sortByDesc('id')->first()) ? $r->stage : 'VALIDASI',
            default => null,
        };
        $at = $current !== null ? array_search($current, $keys, true) : false;
        foreach ($steps as $i => &$s) {
            if ($request->status === 'SELESAI' || $at === false) {
                $s['state'] = $request->status === 'DIBATALKAN' && $i > 0 ? ($i === 1 ? 'cancelled' : 'skipped') : 'done';
            } elseif ($i < $at) {
                $s['state'] = 'done';
            } elseif ($i === $at) {
                $s['state'] = $request->status === 'DITOLAK' ? 'rejected' : 'current';
            } else {
                $s['state'] = $request->status === 'DITOLAK' ? 'skipped' : 'todo';
            }
            if ($s['state'] === 'rejected') {
                $r = $logs->where('action', 'REJECT')->sortByDesc('id')->first();
                [$s['at'], $s['by'], $s['note']] = [$iso($r?->created_at ?? $request->processed_at), $r?->user_name ?? $request->processor?->name, $r?->note];
            }
        }

        return $steps;
    }
}
