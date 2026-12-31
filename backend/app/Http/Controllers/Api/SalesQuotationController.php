<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ItemAlias;
use App\Models\SalesInformation;
use App\Models\SalesQuotation;
use App\Services\DocumentNumberService;
use App\Services\Mrp\MrpQty;
use App\Services\SalesOrderService;
use App\Services\SalesQuotationSender;
use App\Services\SalesQuotationService;
use App\Support\LooseSearch;
use App\Support\SalesRows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /api/sales-quotations — see SalesQuotationService. Everyone here may see sale prices (sq.view is a price permission). */
class SalesQuotationController extends Controller
{
    /** Only what the Direktur rejected is drafted again; once approved a quotation stays as it is (decided 2026-12-31). */
    private const REVISABLE = ['REJECTED'];

    private const FILE_MIMES = 'pdf,jpg,jpeg,png,webp,heic,doc,docx,xls,xlsx,csv,txt';

    public function __construct(private readonly SalesQuotationService $service)
    {
        abort_unless(SalesQuotation::ready(), 503, 'Migrasi Sales Quotation belum dijalankan.');
    }

    /** One row per quotation: its latest version. */
    public function index(Request $request): JsonResponse
    {
        $q = SalesQuotation::query()->with('responsible:id,name')->withCount('lines')
            ->whereNotExists(fn ($x) => $x->from('sales_quotations as n')->whereColumn('n.root_id', 'sales_quotations.root_id')->whereColumn('n.revision', '>', 'sales_quotations.revision'));
        $request->whenFilled('status', function ($v) use ($q) {
            $want = array_filter(array_map(fn ($s) => strtoupper(trim($s)), explode(',', (string) $v)));
            $today = now()->timezone('Asia/Jakarta')->toDateString();
            $q->where(function ($x) use ($want, $today) {
                // SalesQuotation::isAccepted() / isClosed(): accepted, it does not expire; without an order of its own it is closed
                $accepted = fn ($z) => $z->where('po_status', 'VERIFIED')->orWhere(fn ($w) => $w->where('customer_response', 'ACCEPTED')->whereNull('po_status'));
                $open = fn ($z) => $z->where(fn ($w) => $w->whereNull('customer_response')->orWhere('customer_response', '!=', 'ACCEPTED')->orWhere('po_status', 'MISMATCH'))
                    ->where(fn ($w) => $w->whereNull('po_status')->orWhere('po_status', '!=', 'VERIFIED'));
                $plain = array_values(array_diff($want, ['EXPIRED', 'APPROVED', 'CLOSED']));
                if ($plain) {
                    $x->orWhereIn('status', $plain);
                }
                if (in_array('APPROVED', $want, true)) {
                    $x->orWhere(fn ($y) => $y->where('status', 'APPROVED')->where(fn ($z) => $z->where(fn ($w) => $w->where($open)->whereDate('valid_until', '>=', $today))
                        ->orWhere(fn ($w) => $w->where($accepted)->whereNotNull('sales_order_id'))));
                }
                if (in_array('EXPIRED', $want, true)) {
                    $x->orWhere(fn ($y) => $y->where('status', 'APPROVED')->whereDate('valid_until', '<', $today)->where($open));
                }
                if (in_array('CLOSED', $want, true)) {
                    $x->orWhere(fn ($y) => $y->where('status', 'APPROVED')->whereNull('sales_order_id')->where($accepted));
                }
            });
        });
        $request->whenFilled('customer_id', fn ($v) => $q->where('customer_id', (int) $v));
        foreach (LooseSearch::words($request->string('search')->value()) as $w) {
            $q->where(fn ($x) => $x->where('number', 'like', "%{$w}%")->orWhere('customer_name', 'like', "%{$w}%")->orWhere('po_number', 'like', "%{$w}%")
                ->orWhereHas('responsible', fn ($u) => $u->where('name', 'like', "%{$w}%"))
                ->orWhereHas('lines', fn ($l) => $l->where(fn ($y) => $y->where('item_code', 'like', "%{$w}%")->orWhereLoose('description', $w)->orWhereIn('item_id', ItemAlias::itemIds($w)))));
        }
        $page = $q->orderByDesc('root_id')->paginate(min(max((int) $request->integer('per_page', 20), 1), 100));
        $orders = DB::table('sales_orders')->whereIn('id', collect($page->items())->pluck('sales_order_id')->filter())->pluck('number', 'id');

        return response()->json([
            'data' => collect($page->items())->map(fn (SalesQuotation $s) => $this->summary($s) + ['order_number' => $orders[$s->sales_order_id] ?? null]),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(Request $request, SalesQuotation $quotation): JsonResponse
    {
        $q = $quotation->load('responsible:id,name', 'creator:id,name', 'customer');
        if (SalesQuotation::formReady()) {
            $q->load('workshop:id,name');
        }
        $user = $request->user();
        $order = $this->service->order($q);
        $names = DB::table('users')->whereIn('id', array_filter([$q->submitted_by, $q->decided_by, $q->approved_by, $q->po_checked_by, $q->confirmed_by, $q->cancelled_by]))->pluck('name', 'id');
        $step = fn (string $s, string $by) => $q->{"{$s}_at"} ? ['at' => $this->iso($q->{"{$s}_at"}), 'by' => $names[$q->{$by}] ?? null] : null;
        $editable = in_array($q->status, SalesQuotation::EDITABLE, true);
        $create = $user->hasPermission('sq.create');
        $blockers = $this->service->blockers($q);
        $open = $this->service->openRevision($q);
        $latest = $this->service->latest($q);
        // the order runs on this version, or a later approved one waits to be applied to it
        $applies = $order && $order->status === 'CONFIRMED' && (int) ($order->quotation_version_id ?: $order->sales_quotation_id) !== $q->id;

        return response()->json(['data' => $this->summary($q) + [
            'root_id' => $q->rootId(), 'previous_id' => $q->previous_id, 'revision_reason' => $q->revision_reason, 'is_latest' => $latest->id === $q->id, 'latest_id' => $latest->id,
            'customer_id' => $q->customer_id, 'customer' => $q->customer?->only('id', 'name', 'code', 'address', 'phone', 'email', 'tax_no'),
            'delivery_address' => $q->delivery_address, 'delivery_method' => $q->delivery_method, 'delivery_note' => $q->delivery_note,
            'delivery_terms' => $q->delivery_terms, 'payment_terms' => $q->payment_terms, 'notes' => $q->notes,
            'form_ready' => SalesQuotation::formReady(), 'business_unit' => $q->business_unit, 'contact_person' => $q->contact_person,
            // an older quotation has a workshop in this field
            'billing_ready' => SalesQuotation::billingReady(), 'billing_address' => $q->billing_address ?? ($q->workshop_id ? $q->workshop?->name : null), 'sender_name' => $q->sender_name, 'terms_conditions' => $q->terms_conditions, 'rfq_reference' => $q->rfq_reference,
            'ppn_rate' => (float) $q->ppn_rate, 'subtotal' => (float) $q->subtotal, 'ppn_amount' => (float) $q->ppn_amount,
            'customer_email' => $q->customer_email, 'customer_whatsapp' => $q->customer_whatsapp, 'sending' => $this->sending($q),
            'created_by_name' => $q->creator?->name, 'created_at' => $this->iso($q->created_at),
            'submitted' => $step('submitted', 'submitted_by'), 'approved' => $step('approved', 'approved_by'),
            'decision' => $q->decision ? ['value' => $q->decision, 'note' => $q->decision_note, 'at' => $this->iso($q->decided_at), 'by' => $names[$q->decided_by] ?? null] : null,
            'confirmed' => $step('confirmed', 'confirmed_by'), 'cancelled' => $step('cancelled', 'cancelled_by'), 'cancel_reason' => $q->cancel_reason,
            'customer_response' => $q->customer_response ? ['value' => $q->customer_response, 'name' => $q->customer_response_name, 'note' => $q->customer_response_note, 'at' => $this->iso($q->customer_responded_at)] : null,
            'po' => ['number' => $q->po_number, 'date' => $q->po_date?->toDateString(), 'status' => $q->po_status, 'checked' => $step('po_checked', 'po_checked_by'),
                'differences' => $q->po_mismatch ? json_decode($q->po_mismatch, true) : []],
            'line_actions' => SalesRows::ready(),
            'lines' => $q->rows()->with('item:id,product_kind')->get()->map(fn ($l) => SalesRows::read($l) + [
                'id' => $l->id, 'line_type' => $l->line_type, 'item_id' => $l->item_id, 'item_code' => $l->item_code, 'description' => $l->description, 'kind' => $l->item?->product_kind ?? ($l->line_type === 'ITEM' ? 'BARANG' : $l->line_type),
                'qty' => MrpQty::num($l->qty), 'unit' => $l->unit, 'base_qty' => MrpQty::num($l->base_qty), 'base_unit' => $l->base_unit,
                'price' => (float) $l->price, 'discount_pct' => (float) $l->discount_pct, 'line_total' => (float) $l->line_total, 'note' => $l->note, 'section' => $l->section,
                'po_qty' => $l->po_qty === null ? null : MrpQty::num($l->po_qty), 'po_price' => $l->po_price === null ? null : (float) $l->po_price,
            ]),
            'changes' => $this->service->changes($q),
            'versions' => SalesQuotation::where('root_id', $q->rootId())->orderBy('revision')->get()->map(fn ($v) => [
                'id' => $v->id, 'label' => $v->label(), 'revision' => $v->revision, 'status' => $v->displayStatus(), 'total' => (float) $v->total,
                'approved_at' => $this->iso($v->approved_at), 'reason' => $v->revision_reason, 'in_order' => $order && (int) ($order->quotation_version_id ?: $order->sales_quotation_id) === $v->id,
            ]),
            'order' => $order ? ['id' => $order->id, 'number' => $order->number, 'status' => $order->status, 'review_required' => (bool) $order->review_required,
                'version_id' => (int) ($order->quotation_version_id ?: $order->sales_quotation_id), 'original_id' => (int) $order->sales_quotation_id] : null,
            'open_revision' => $open ? ['id' => $open->id, 'label' => $open->label(), 'status' => $open->displayStatus()] : null,
            'blockers' => $blockers,
            'accepted' => $q->isAccepted(), 'order_apart' => SalesOrderService::standalone() && ! $order,
            'can' => [
                'edit' => $create && $editable,
                'submit' => $create && $editable,
                'decide' => $q->status === 'WAITING' && $user->hasPermission('sq.approve'),
                'revise' => $create && ! $q->isClosed() && in_array($q->status, self::REVISABLE, true) && ! $open && $this->service->standing($q)->id === $q->id,
                'respond' => $create && $q->status === 'APPROVED' && ! $q->isExpired() && ! $q->customer_response && ! $open,
                // a new order is made on its own (Sales Orders), priced from Sales Information; here only a revision is applied to an order made before
                'confirm' => $create && $blockers === [] && ($order || ! SalesOrderService::standalone()),
                'order' => SalesOrderService::standalone() && $user->hasPermission('so.create') && $q->status === 'APPROVED' && $q->isAccepted() && ! $order && ! $open,
                'confirm_applies' => $applies,
                'send' => $create && app(SalesQuotationSender::class)->sendable($q),
                'cancel' => $create && ! $q->isClosed() && in_array($q->status, ['DRAFT', 'WAITING', 'REVISION', 'APPROVED', 'REJECTED'], true),
                'files' => $create && ! in_array($q->status, ['CANCELLED', 'SUPERSEDED'], true),
            ],
            'references' => $this->references($q),
            'attachments' => $this->attachments($q),
            'activity' => DB::table('sales_quotation_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
                ->join('sales_quotations as v', 'v.id', '=', 'e.sales_quotation_id')->where('v.root_id', $q->rootId())->orderByDesc('e.id')
                ->get(['e.id', 'e.action', 'e.note', 'e.created_at', 'u.name as user_name', 'e.actor_name', 'v.revision'])
                ->map(fn ($e) => ['id' => $e->id, 'action' => $e->action, 'note' => $e->note, 'user_name' => $e->user_name ?? ($e->actor_name ? "{$e->actor_name} (pelanggan)" : null),
                    'revision' => (int) $e->revision, 'at' => $this->iso($e->created_at)]),
        ]]);
    }

    /** What the form offers: our business units, the contact persons and the last terms used for a customer. */
    public function formOptions(Request $request): JsonResponse
    {
        $ready = SalesQuotation::formReady();
        $customer = (int) $request->integer('customer_id');
        $past = $ready ? SalesQuotation::query()->where('customer_id', $customer)->whereNotNull('contact_person') : null;

        return response()->json(['data' => [
            'form_ready' => $ready, 'line_actions' => SalesRows::ready(),
            'business_units' => SalesQuotation::BUSINESS_UNITS,
            'billing_ready' => SalesQuotation::billingReady(),
            'contacts' => $customer && $past ? $past->orderByDesc('id')->pluck('contact_person')->prepend(Customer::find($customer)?->contact_person)->filter()->unique()->take(20)->values() : [],
            'contact_ready' => SalesQuotation::contactReady(), 'email_blocked' => SalesQuotationSender::emailBlocked(),
            'send_to' => $this->contactOf($customer),
            'last_terms' => $ready ? SalesQuotation::query()->whereNotNull('terms_conditions')->when($customer, fn ($x) => $x->where('customer_id', $customer))->orderByDesc('id')->value('terms_conditions') : null,
        ]]);
    }

    /** What the customer was last quoted per item and delivery address: the price a new quotation to that address starts with. */
    public function lastPrices(Request $request): JsonResponse
    {
        $data = $request->validate(['customer_id' => ['required', 'integer'], 'except' => ['nullable', 'integer']]);
        $address = "lower(btrim(regexp_replace(coalesce(q.delivery_address, ''), '\\s+', ' ', 'g')))";
        $rows = DB::table('sales_quotation_lines as l')->join('sales_quotations as q', 'q.id', '=', 'l.sales_quotation_id')
            // a draft may be half done; what was refused or cancelled is no price
            ->where('q.customer_id', $data['customer_id'])->whereNotIn('q.status', ['DRAFT', 'REVISION', 'REJECTED', 'CANCELLED'])
            ->when($data['except'] ?? null, fn ($x, $id) => $x->where('q.id', '!=', $id))
            ->whereNotNull('l.item_id')
            ->selectRaw("distinct on (l.item_id, {$address}) l.item_id, q.delivery_address, l.price, l.discount_pct, l.unit, q.id as quotation_id")
            ->orderByRaw("l.item_id, {$address}, q.id desc, l.id desc")->get();
        $quotations = SalesQuotation::whereIn('id', $rows->pluck('quotation_id')->unique())->get()->keyBy('id');

        return response()->json(['data' => $rows->map(fn ($r) => [
            'item_id' => (int) $r->item_id, 'delivery_address' => $r->delivery_address, 'price' => (float) $r->price, 'discount_pct' => (float) $r->discount_pct,
            'unit' => $r->unit, 'label' => $quotations[$r->quotation_id]->label(), 'date' => $quotations[$r->quotation_id]->quotation_date?->toDateString(),
        ])->values()]);
    }

    /** The number a new document will get if it is saved now. Only shown: it is taken when saving. */
    public function nextNumber(DocumentNumberService $numbers): JsonResponse
    {
        return response()->json(['data' => ['number' => $numbers->peekShort('SQ')]]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->show($request, $this->service->create($request->user(), $this->input($request)))->setStatusCode(201);
    }

    public function update(Request $request, SalesQuotation $quotation): JsonResponse
    {
        return $this->show($request, $this->service->update($quotation, $request->user(), $this->input($request)));
    }

    public function submit(Request $request, SalesQuotation $quotation): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->show($request, $this->service->submit($quotation, $request->user(), $data['note'] ?? null));
    }

    public function decide(Request $request, SalesQuotation $quotation): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['APPROVE', 'REJECT', 'REVISION'])], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->show($request, $this->service->decide($quotation, $request->user(), $data['action'], $data['note'] ?? null));
    }

    public function revise(Request $request, SalesQuotation $quotation): JsonResponse
    {
        abort_unless(in_array($quotation->status, self::REVISABLE, true), 422, 'Quotation yang sudah disetujui Direktur tidak bisa direvisi atau diedit lagi. Batalkan, lalu buat quotation baru.');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Isi alasan revisi.']);

        return $this->show($request, $this->service->revise($quotation, $request->user(), $data['reason']))->setStatusCode(201);
    }

    /** The customer's answer, recorded by Sales (by phone, e-mail …). */
    public function respond(Request $request, SalesQuotation $quotation): JsonResponse
    {
        $data = $request->validate(['response' => ['required', Rule::in(array_keys(SalesQuotationService::RESPONSES))], 'name' => ['required', 'string', 'max:150'], 'note' => ['nullable', 'string', 'max:1000'],
            'options' => ['nullable', 'array', 'max:200'], 'options.*' => ['integer']],
            ['name.required' => 'Isi nama orang di pelanggan yang menjawab.']);

        return $this->show($request, $this->service->respond($quotation, $request->user(), $data['response'], $data['name'], $data['note'] ?? null, $data['options'] ?? null));
    }

    public function confirm(Request $request, SalesQuotation $quotation): JsonResponse
    {
        $data = $request->validate(['delivery_date' => ['nullable', 'date']]);
        abort_if(SalesOrderService::standalone() && ! $this->service->order($quotation) && $this->service->blockers($quotation) === [], 422,
            'Sales Order sekarang dibuat sendiri di menu Sales Orders; harganya diambil dari Sales Information.');
        $order = $this->service->confirm($quotation, $request->user(), $data['delivery_date'] ?? null);

        return response()->json(['data' => ['id' => $order->id, 'number' => $order->number]], 201);
    }

    public function cancel(Request $request, SalesQuotation $quotation): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        return $this->show($request, $this->service->cancel($quotation, $request->user(), $data['reason'] ?? null));
    }

    /** {channel: email|whatsapp, to}: an approved quotation to its customer, see SalesQuotationSender. */
    public function send(Request $request, SalesQuotation $quotation, SalesQuotationSender $sender): JsonResponse
    {
        $data = $request->validate(['channel' => ['required', Rule::in(['email', 'whatsapp'])], 'to' => ['required', 'string', 'max:150']], ['to.required' => 'Isi alamat tujuan.']);
        $url = null;
        if ($data['channel'] === 'email') {
            abort_unless($sender->email($quotation, $request->user(), $data['to']), 422, 'Email gagal terkirim. Periksa alamatnya, lalu coba lagi.');
        } else {
            $url = $sender->whatsapp($quotation, $request->user(), $data['to']);
        }

        return response()->json(['data' => $this->show($request, $quotation->refresh())->getData(true)['data'], 'whatsapp_url' => $url]);
    }

    // ------------------------------------------------------------------ documents (shared by all versions)

    public function addAttachments(Request $request, SalesQuotation $quotation): JsonResponse
    {
        abort_if(in_array($quotation->status, ['CANCELLED', 'SUPERSEDED'], true), 422, 'Versi quotation ini sudah tidak berlaku.');
        $request->validate(['files' => ['required', 'array', 'min:1', 'max:10'], 'files.*' => ['file', 'max:10240', 'mimes:'.self::FILE_MIMES]],
            ['files.*.max' => 'Ukuran tiap dokumen maksimal 10 MB.', 'files.*.mimes' => 'Dokumen harus PDF, gambar, Word, Excel, CSV, atau TXT.']);
        self::storeFiles($quotation, $request->file('files'), 'OTHER', $request->user()->id, null);
        DB::table('sales_quotation_events')->insert(['sales_quotation_id' => $quotation->id, 'action' => 'FILES_ADDED', 'user_id' => $request->user()->id,
            'note' => collect($request->file('files'))->map(fn ($f) => $f->getClientOriginalName())->implode(', '), 'created_at' => now()]);

        return $this->show($request, $quotation->refresh());
    }

    /** @param  list<UploadedFile>  $files */
    public static function storeFiles(SalesQuotation $q, array $files, string $kind, ?int $userId, ?string $byName): void
    {
        abort_if(DB::table('sales_quotation_attachments')->where('sales_quotation_root_id', $q->rootId())->count() + count($files) > 30, 422, 'Paling banyak 30 dokumen per quotation.');
        DB::transaction(function () use ($q, $files, $kind, $userId, $byName) {
            foreach ($files as $file) {
                $path = $file->store("sales-quotations/{$q->rootId()}", 'local');
                DB::table('sales_quotation_attachments')->insert(['sales_quotation_root_id' => $q->rootId(), 'kind' => $kind, 'path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'mime' => $file->getClientMimeType(), 'size' => $file->getSize(),
                    'uploaded_by' => $userId, 'uploaded_by_name' => $byName, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    public function attachment(SalesQuotation $quotation, int $attachment): StreamedResponse
    {
        $a = DB::table('sales_quotation_attachments')->where(['id' => $attachment, 'sales_quotation_root_id' => $quotation->rootId()])->first();
        abort_unless($a && Storage::disk('local')->exists($a->path), 404);

        return Storage::disk('local')->response($a->path, $a->original_name, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'], 'attachment');
    }

    public function deleteAttachment(Request $request, SalesQuotation $quotation, int $attachment): JsonResponse
    {
        $a = DB::table('sales_quotation_attachments')->where(['id' => $attachment, 'sales_quotation_root_id' => $quotation->rootId()])->first();
        abort_unless($a, 404);
        // the PO a verified version was checked against stays
        abort_if($a->kind === 'PO' && SalesQuotation::where('root_id', $quotation->rootId())->where('po_status', 'VERIFIED')->exists(), 422, 'Dokumen PO sudah dipakai untuk pengecekan PO: tidak bisa dihapus.');
        DB::transaction(function () use ($a, $quotation, $request) {
            DB::table('sales_quotation_attachments')->where('id', $a->id)->delete();
            DB::table('sales_quotation_events')->insert(['sales_quotation_id' => $quotation->id, 'action' => 'FILE_REMOVED', 'user_id' => $request->user()->id, 'note' => $a->original_name, 'created_at' => now()]);
        });
        Storage::disk('local')->delete($a->path);

        return $this->show($request, $quotation->refresh());
    }

    // ------------------------------------------------------------------ internals

    /** What was sent to the customer of this version (the last of each channel), and why emails do not leave this server. */
    private function sending(SalesQuotation $q): ?array
    {
        if (! SalesQuotation::contactReady()) {
            return null;
        }
        $last = fn (array $actions) => ($e = DB::table('sales_quotation_events')->where('sales_quotation_id', $q->id)->whereIn('action', $actions)->orderByDesc('id')->first())
            ? ['status' => $e->action, 'to' => $e->note, 'at' => $this->iso($e->created_at)] : null;

        return ['email' => $last(['EMAIL_SENT', 'EMAIL_FAILED']), 'whatsapp' => $last(['WHATSAPP_OPENED']),
            'email_blocked' => SalesQuotationSender::emailBlocked()];
    }

    /** Where this customer's quotations go: its last one, else Master Customer (a landline is no WhatsApp number). */
    private function contactOf(int $customerId): array
    {
        $c = $customerId ? Customer::find($customerId) : null;
        if (! $c || ! SalesQuotation::contactReady()) {
            return ['email' => null, 'whatsapp' => null];
        }
        $past = fn (string $column) => SalesQuotation::where('customer_id', $c->id)->whereNotNull($column)->orderByDesc('id')->value($column);
        $mobile = preg_match('/^(\+?62|0)\s*-?8/', trim((string) $c->phone)) === 1 ? trim((string) $c->phone) : null;

        return ['email' => $past('customer_email') ?? ($c->email ?: null), 'whatsapp' => $past('customer_whatsapp') ?? $mobile];
    }

    private function attachments(SalesQuotation $q): array
    {
        return DB::table('sales_quotation_attachments as a')->leftJoin('users as u', 'u.id', '=', 'a.uploaded_by')->where('a.sales_quotation_root_id', $q->rootId())->orderBy('a.id')
            ->get(['a.id', 'a.kind', 'a.original_name', 'a.mime', 'a.size', 'a.created_at', 'u.name as by', 'a.uploaded_by_name'])
            ->map(fn ($a) => ['id' => $a->id, 'kind' => $a->kind, 'name' => $a->original_name, 'mime' => $a->mime, 'size' => (int) $a->size,
                'by' => $a->by ?? ($a->uploaded_by_name ? "{$a->uploaded_by_name} (pelanggan)" : null), 'at' => $this->iso($a->created_at)])->all();
    }

    /** Sales Information for this customer and these items: a reference only, never copied by itself. */
    private function references(SalesQuotation $q): array
    {
        if (! SalesInformation::ready()) {
            return [];
        }

        return SalesInformationController::referenceRows($q->customer_id, $q->lines()->pluck('item_id')->filter()->all());
    }

    private function input(Request $request): array
    {
        return $request->validate([
            'customer_id' => ['required', 'integer'],
            'quotation_date' => ['required', 'date'],
            'valid_until' => ['required', 'date'],
            'delivery_address' => ['nullable', 'string', 'max:255'],
            'delivery_method' => ['nullable', Rule::in(array_keys(SalesOrderService::DELIVERY_METHODS))],
            'delivery_note' => ['nullable', 'string', 'max:150'],
            'delivery_terms' => ['nullable', 'string', 'max:255'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'ppn_rate' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'business_unit' => ['nullable', 'string', 'max:100'],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'billing_address' => ['nullable', 'string', 'max:255'],
            'customer_email' => ['nullable', 'string', 'max:150'],
            'customer_whatsapp' => ['nullable', 'string', 'max:40'],
            'sender_name' => ['nullable', 'string', 'max:150'],
            'terms_conditions' => ['nullable', 'string', 'max:5000'],
            'rfq_reference' => ['nullable', 'string', 'max:100'],
            'lines.*.section' => ['nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            ...SalesRows::rules(),
            'lines.*.item_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:400'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.price' => [SalesRows::requiredForItems()],
            'lines.*.discount_pct' => ['nullable'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
            'lines.*.alias' => ['nullable', 'string', 'max:400'], // optional: another name of the item, kept in its master
        ], ['customer_id.required' => 'Pilih pelanggan.', 'valid_until.required' => 'Isi masa berlaku quotation.', 'lines.required' => 'Tambahkan minimal satu baris.', 'lines.*.qty.required_unless' => 'Isi jumlah tiap baris.', 'lines.*.price.required_unless' => 'Isi harga tiap baris.']);
    }

    private function summary(SalesQuotation $q): array
    {
        return [
            'id' => $q->id, 'number' => $q->number, 'revision' => (int) $q->revision, 'label' => $q->label(), 'status' => $q->displayStatus(),
            'customer_name' => $q->customer_name, 'quotation_date' => $q->quotation_date?->toDateString(), 'valid_until' => $q->valid_until?->toDateString(),
            'total' => (float) $q->total, 'po_number' => $q->po_number, 'po_status' => $q->po_status, 'customer_answer' => $q->customer_response,
            'responsible_name' => $q->responsible?->name, 'lines_count' => $q->lines_count ?? null, 'sales_order_id' => $q->sales_order_id,
        ];
    }

    private function iso(mixed $t): ?string
    {
        return $t ? Carbon::parse($t)->timezone(config('app.timezone'))->toIso8601String() : null;
    }
}
