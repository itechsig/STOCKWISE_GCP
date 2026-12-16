<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SalesQuotation;
use App\Services\Mrp\MrpQty;
use App\Services\SalesOrderService;
use App\Services\SalesQuotationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * /api/public/quotations/{token} — the customer's Quotation Link (no account). The customer sees the latest approved
 * version of the quotation and answers it (accept, ask for changes, decline), optionally with its PO number and PO
 * document. It never makes a Sales Order: Sales checks the PO and confirms inside the app.
 */
class PublicQuotationController extends Controller
{
    public function __construct(private readonly SalesQuotationService $service)
    {
        abort_unless(SalesQuotation::ready(), 404);
    }

    public function show(string $token): JsonResponse
    {
        $root = $this->root($token);
        $q = $this->service->forLink($token);
        if (! $root->link_viewed_at) {
            $root->forceFill(['link_viewed_at' => now()])->saveQuietly();
        }
        $latest = $this->service->latest($root);
        if (! $q) {
            return response()->json(['data' => ['state' => 'PENDING', 'number' => $root->number, 'customer_name' => $root->customer_name, 'company' => $this->company()]]);
        }
        $state = match (true) {
            $q->status === 'CONFIRMED' => 'CONFIRMED',
            $latest->id !== $q->id && in_array($latest->status, ['DRAFT', 'WAITING', 'REVISION'], true) => 'UPDATING',
            in_array($latest->status, ['CANCELLED'], true) && $latest->id === $q->id => 'CANCELLED',
            $q->displayStatus() === 'EXPIRED' => 'EXPIRED',
            $q->customer_response !== null => 'ANSWERED',
            default => 'OPEN',
        };

        return response()->json(['data' => [
            'state' => $state, 'number' => $q->label(), 'customer_name' => $q->customer_name, 'company' => $this->company(),
            'quotation_date' => $q->quotation_date?->toDateString(), 'valid_until' => $q->valid_until?->toDateString(),
            'payment_terms' => $q->payment_terms, 'delivery_terms' => $q->delivery_terms, 'delivery_address' => $q->delivery_address,
            'billing_address' => $q->billing_address,
            'delivery' => SalesOrderService::deliveryText($q->delivery_method, $q->delivery_note), 'notes' => $q->notes,
            'ppn_rate' => (float) $q->ppn_rate, 'subtotal' => (float) $q->subtotal, 'ppn_amount' => (float) $q->ppn_amount, 'total' => (float) $q->total,
            'lines' => $q->lines->map(fn ($l) => ['description' => $l->description, 'code' => $l->item_code, 'qty' => MrpQty::num($l->qty), 'unit' => $l->unit,
                'price' => (float) $l->price, 'discount_pct' => (float) $l->discount_pct, 'line_total' => (float) $l->line_total, 'note' => $l->note])->values(),
            'response' => $q->customer_response ? ['value' => $q->customer_response, 'name' => $q->customer_response_name, 'at' => $q->customer_responded_at?->toIso8601String()] : null,
        ]]);
    }

    /** the letterhead: name, address, phone, email, website (config stockwise.company) */
    private function company(): array
    {
        return array_map(fn ($v) => filled($v) ? (string) $v : null, (array) config('stockwise.company'));
    }

    public function respond(Request $request, string $token): JsonResponse
    {
        abort_if(filled($request->input('website')), 422, 'Permintaan ditolak.'); // honeypot
        $this->root($token);
        $q = $this->service->forLink($token);
        abort_unless($q && $q->status === 'APPROVED', 422, 'Quotation ini tidak sedang menunggu jawaban.');
        $data = $request->validate([
            'response' => ['required', Rule::in(array_keys(SalesQuotationService::RESPONSES))],
            'name' => ['required', 'string', 'max:150'],
            'note' => [Rule::requiredIf(fn () => $request->input('response') === 'CHANGES'), 'nullable', 'string', 'max:1000'],
            'po_number' => ['nullable', 'string', 'max:60'],
            'files' => ['nullable', 'array', 'max:5'],
            'files.*' => ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,heic,doc,docx,xls,xlsx'],
        ], ['name.required' => 'Isi nama Anda.', 'note.required' => 'Tulis perubahan yang Anda minta.', 'files.*.max' => 'Ukuran tiap dokumen maksimal 10 MB.']);
        DB::transaction(function () use ($q, $data, $request) {
            $this->service->respond($q, null, $data['response'], $data['name'], $data['note'] ?? null, $data['po_number'] ?? null);
            if ($request->hasFile('files')) {
                SalesQuotationController::storeFiles($q, $request->file('files'), $data['response'] === 'ACCEPTED' ? 'PO' : 'OTHER', null, mb_substr(trim($data['name']), 0, 150));
            }
        });

        return $this->show($token);
    }

    private function root(string $token): SalesQuotation
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{40,64}$/', $token) === 1, 404);
        $root = SalesQuotation::where('link_token', $token)->first();
        abort_unless($root, 404, 'Link quotation tidak ditemukan atau sudah dicabut.');

        return $root;
    }
}
