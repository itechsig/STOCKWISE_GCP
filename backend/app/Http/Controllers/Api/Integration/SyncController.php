<?php

namespace App\Http\Controllers\Api\Integration;

use App\Http\Controllers\Controller;
use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationSync;
use App\Models\Integration\IntegrationSyncError;
use App\Models\Integration\IntegrationSyncRun;
use App\Services\Integration\ApiCatalog;
use App\Services\Integration\EntityWriter;
use App\Services\Integration\IntegrationEvents;
use App\Services\Integration\SyncEngine;
use App\Services\Integration\Worker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Synchronizations: what is fetched or sent, when, and how each run went. */
class SyncController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = IntegrationSync::with('integration', 'endpoint', 'mapping', 'runs')->whereHas('integration')
            ->when($request->integer('integration_id'), fn ($q, $id) => $q->where('integration_id', $id))->orderBy('integration_id')->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn ($s) => $this->sync($s)), 'meta' => ['worker_seen_at' => ($t = Worker::lastSeen()) ? date(DATE_ATOM, $t) : null]]);
    }

    public function store(Request $request): JsonResponse
    {
        $integration = Integration::findOrFail($request->validate(['integration_id' => ['required', 'integer']])['integration_id']);
        $sync = IntegrationSync::create(['integration_id' => $integration->id] + $this->validated($request, $integration));
        $this->plan($sync);

        return response()->json(['data' => $this->sync($sync->refresh())], 201);
    }

    public function update(Request $request, IntegrationSync $sync): JsonResponse
    {
        $data = $this->validated($request, $sync->integration);
        // another source or another meaning of the fields: what was done before says nothing any more
        if ((int) $data['endpoint_id'] !== (int) $sync->endpoint_id || (int) $data['mapping_id'] !== (int) $sync->mapping_id) {
            $data['cursor_at'] = null;
        }
        $sync->update($data);
        $this->plan($sync);

        return response()->json(['data' => $this->sync($sync->refresh())]);
    }

    public function toggle(Request $request, IntegrationSync $sync): JsonResponse
    {
        $sync->update(['is_active' => $request->validate(['is_active' => ['required', 'boolean']])['is_active']]);
        $this->plan($sync);

        return response()->json(['data' => $this->sync($sync->refresh())]);
    }

    public function destroy(IntegrationSync $sync): JsonResponse
    {
        $sync->delete();
        IntegrationEvents::forget();

        return response()->json(null, 204);
    }

    /** Runs now, in this request for a while; a longer run is finished by the worker (or by asking again). */
    public function run(Request $request, IntegrationSync $sync, SyncEngine $engine): JsonResponse
    {
        $mode = $request->validate(['mode' => ['nullable', Rule::in(['FULL', 'INCREMENTAL'])]])['mode'] ?? null;
        $run = $engine->work($engine->start($sync, 'MANUAL', $request->user(), $mode));

        return response()->json(['data' => $this->present($run)]);
    }

    public function continue(IntegrationSyncRun $run, SyncEngine $engine): JsonResponse
    {
        return response()->json(['data' => $this->present($engine->work($run))]);
    }

    public function stop(IntegrationSyncRun $run): JsonResponse
    {
        IntegrationSyncRun::whereKey($run->id)->where('status', 'RUNNING')->update(['status' => 'FAILED', 'message' => 'Dihentikan pengguna.', 'finished_at' => now()]);

        return response()->json(['data' => $this->present($run->refresh())]);
    }

    public function runs(IntegrationSync $sync): JsonResponse
    {
        $page = $sync->runs()->paginate(20);

        return response()->json(['data' => collect($page->items())->map(fn ($r) => $this->present($r)), 'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function errors(IntegrationSyncRun $run): JsonResponse
    {
        return response()->json(['data' => $run->errors()->orderBy('id')->limit(500)->get()->map(fn ($e) => $e->only('id', 'kind', 'external_id', 'message', 'payload'))]);
    }

    /** A record changed on both sides: a person picks the one that stays. */
    public function resolve(Request $request, IntegrationSyncError $error, EntityWriter $writer): JsonResponse
    {
        $keep = $request->validate(['keep' => ['required', Rule::in(['EXTERNAL', 'STOCKWISE'])]])['keep'];
        abort_unless($error->kind === 'CONFLICT', 422, 'Baris ini bukan konflik.');
        $sync = IntegrationSyncRun::findOrFail($error->run_id)->sync()->with('integration', 'mapping')->first();
        $keep === 'EXTERNAL'
            ? $writer->write($sync->integration, $sync->mapping->entity, (array) $error->payload, force: true)
            : $writer->keepOurs($sync->integration, $sync->mapping->entity, (array) $error->payload);
        // the same record may have been reported by several runs
        IntegrationSyncError::where(['kind' => 'CONFLICT', 'external_id' => $error->external_id])->whereIn('run_id', $sync->runs()->select('id')->reorder())->update(['kind' => 'RESOLVED']);

        return response()->json(null, 204);
    }

    private function plan(IntegrationSync $sync): void
    {
        $sync->update(['next_run_at' => $sync->is_active && $sync->every_minutes ? ($sync->last_run_at ? max(now(), $sync->last_run_at->copy()->addMinutes($sync->every_minutes)) : now()) : null]);
        IntegrationEvents::forget();
    }

    private function validated(Request $request, Integration $i): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'endpoint_id' => ['required', 'integer', Rule::exists('integration_endpoints', 'id')->where('integration_id', $i->id)],
            'mapping_id' => ['required', 'integer', Rule::exists('integration_mappings', 'id')->where('integration_id', $i->id)],
            'mode' => ['required', Rule::in(['FULL', 'INCREMENTAL'])], 'every_minutes' => ['nullable', 'integer', 'min:1', 'max:43200'],
            'events' => ['nullable', 'array'], 'events.*' => ['string', 'distinct', Rule::in(array_keys(ApiCatalog::EVENTS))],
            'batch_size' => ['required', 'integer', 'min:1', 'max:1000'], 'retry_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'conflict_rule' => ['required', Rule::in(['EXTERNAL_WINS', 'STOCKWISE_WINS', 'MANUAL'])], 'is_active' => ['sometimes', 'boolean'],
        ]);
        $method = $i->endpoints()->whereKey($data['endpoint_id'])->value('method');
        $out = $i->mappings()->whereKey($data['mapping_id'])->value('direction') === 'OUT';
        if ($out === ($method === 'GET') || (! $out && $method !== 'POST' && $method !== 'GET')) {
            throw ValidationException::withMessages(['endpoint_id' => $out ? 'Mengirim data butuh request POST, PUT, PATCH, atau DELETE.' : 'Mengambil data butuh request GET (atau POST untuk pencarian).']);
        }
        $data['events'] = $out && ! empty($data['events']) ? array_values($data['events']) : null;

        return $data + ['every_minutes' => null];
    }

    private function sync(IntegrationSync $s): array
    {
        $last = $s->runs()->first();

        return $s->only('id', 'integration_id', 'name', 'endpoint_id', 'mapping_id', 'mode', 'every_minutes', 'events', 'batch_size', 'retry_minutes', 'conflict_rule', 'is_active') + [
            'integration' => $s->integration->name, 'integration_status' => $s->integration->status, 'endpoint' => $s->endpoint?->name, 'mapping' => $s->mapping?->name,
            'direction' => $s->mapping?->direction, 'entity' => $s->mapping?->entity, 'last_run' => $last ? $this->present($last) : null, 'next_run_at' => $s->next_run_at?->toIso8601String(),
        ];
    }

    private function present(IntegrationSyncRun $r): array
    {
        return $r->only('id', 'sync_id', 'trigger', 'mode', 'status', 'page', 'created', 'updated', 'skipped', 'conflicts', 'failed', 'message')
            + ['started_at' => $r->started_at?->toIso8601String(), 'finished_at' => $r->finished_at?->toIso8601String()];
    }
}
