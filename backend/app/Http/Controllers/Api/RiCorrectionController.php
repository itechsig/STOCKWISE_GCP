<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Ri;
use App\Models\RiCorrection;
use App\Models\User;
use App\Services\RiCorrectionService;
use App\Services\SerialStock;
use App\Support\RiSerials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Koreksi RI: asked by the warehouse, applied when somebody else approves it (RiCorrectionService). */
class RiCorrectionController extends Controller
{
    public function __construct(private RiCorrectionService $service) {}

    /** GET /ri/{ri}/corrections — the lines of this RI, what each may still become, and every correction asked */
    public function index(Request $request, Ri $ri): JsonResponse
    {
        $this->ready();
        $user = $request->user();
        $lines = $ri->no_ri ? Ri::where('no_ri', $ri->no_ri)->orderBy('id')->get() : collect([$ri]);
        $all = RiCorrection::with('requester:id,name', 'decider:id,name')->whereIn('ri_id', $lines->pluck('id'))->orderByDesc('id')->get();
        $managed = array_flip(SerialStock::managedCodes($lines->pluck('kode_barang')->filter()));

        return response()->json(['data' => [
            'lines' => $lines->map(function (Ri $l) use ($user, $all, $managed) {
                $why = RiCorrectionService::refusal($l) ?? ($all->contains(fn ($c) => $c->ri_id === $l->id && $c->status === RiCorrection::PENDING) ? 'Sudah ada koreksi yang menunggu persetujuan.' : null);

                return ['id' => $l->id, 'kode_barang' => $l->kode_barang, 'deskripsi_barang' => $l->deskripsi_barang, 'kuantitas' => (float) $l->kuantitas, 'satuan' => $l->satuan,
                    'base_satuan' => $l->base_satuan, 'stock_qty' => $l->stock_qty !== null ? (float) $l->stock_qty : null,
                    'counted' => in_array($l->conversion_mode, RiCorrectionService::COUNTED, true), 'manage_sn' => isset($managed[$l->kode_barang]),
                    'serials' => RiSerials::split($l->no_seri), 'refusal' => $why, 'can_request' => $why === null && $user->hasPermission('ri.correct')];
            })->values(),
            'corrections' => $all->map(fn (RiCorrection $c) => $this->row($c, $user))->values(),
        ]]);
    }

    /** POST /ri/{ri}/corrections */
    public function store(Request $request, Ri $ri): JsonResponse
    {
        $this->ready();
        $data = $request->validate([
            'qty' => ['required'], 'stock_qty' => ['nullable'], 'reason' => ['required', 'string', 'max:500'],
            'serials_remove' => ['nullable', 'array', 'max:5000'], 'serials_remove.*' => ['nullable', 'string', 'max:100'],
            'serials_add' => ['nullable', 'array', 'max:5000'], 'serials_add.*' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json(['data' => $this->row($this->service->request($request->user(), $ri, $data), $request->user())], 201);
    }

    /** GET /ri-corrections/{id} — one correction with its line (the Approval page) */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->ready();
        $c = RiCorrection::with('requester:id,name', 'decider:id,name', 'ri')->findOrFail($id);
        $ri = $c->ri;
        $item = $ri && filled($ri->kode_barang) ? Item::with('unit:id,code')->where('code', $ri->kode_barang)->first() : null;

        return response()->json(['data' => $this->row($c, $request->user()) + ['ri' => $ri ? [
            'id' => $ri->id, 'no_ri' => $ri->no_ri, 'tgl_ri' => $ri->tgl_ri?->toDateString(), 'sumber' => $ri->sumber, 'vendor' => $ri->vendor, 'no_po' => $ri->no_po,
            'kode_barang' => $ri->kode_barang, 'deskripsi_barang' => $ri->deskripsi_barang, 'kuantitas' => (float) $ri->kuantitas, 'satuan' => $ri->satuan,
            'base_satuan' => $ri->base_satuan ?: $item?->unit?->code, 'lokasi_gudang' => $ri->lokasi_gudang,
            'free_stock' => $item ? round((float) \App\Models\Inventory::where('item_id', $item->id)->selectRaw('SUM(actual_qty - reserved_qty) q')->value('q'), 2) : null,
        ] : null]]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->ready();
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->row($this->service->approve(RiCorrection::findOrFail($id), $request->user(), $data['note'] ?? null), $request->user())]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->ready();
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $this->row($this->service->reject(RiCorrection::findOrFail($id), $request->user(), $data['reason']), $request->user())]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->ready();

        return response()->json(['data' => $this->row($this->service->cancel(RiCorrection::findOrFail($id), $request->user()), $request->user())]);
    }

    private function row(RiCorrection $c, User $user): array
    {
        $c->loadMissing('requester:id,name', 'decider:id,name');

        return ['id' => $c->id, 'ri_id' => $c->ri_id, 'no_ri' => $c->no_ri, 'status' => $c->status, 'cancels' => $c->new_qty == 0.0,
            'old_qty' => $c->old_qty, 'new_qty' => $c->new_qty, 'old_stock_qty' => $c->old_stock_qty, 'new_stock_qty' => $c->new_stock_qty,
            'serials_remove' => RiSerials::split($c->serials_remove), 'serials_add' => RiSerials::split($c->serials_add), 'reason' => $c->reason,
            'requested_by' => $c->requester?->name, 'requested_at' => $c->created_at?->toIso8601String(),
            'decided_by' => $c->decider?->name, 'decided_at' => $c->decided_at?->toIso8601String(), 'decision_note' => $c->decision_note,
            'can' => ['decide' => RiCorrectionService::canDecide($user, $c), 'cancel' => $c->status === RiCorrection::PENDING && (int) $c->requested_by === (int) $user->id]];
    }

    private function ready(): void
    {
        abort_unless(RiCorrection::ready(), 503, 'Koreksi RI belum siap: migrasinya belum dijalankan.');
    }
}
