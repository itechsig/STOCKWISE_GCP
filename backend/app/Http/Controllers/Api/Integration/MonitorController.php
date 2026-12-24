<?php

namespace App\Http\Controllers\Api\Integration;

use App\Http\Controllers\Controller;
use App\Models\Integration\ApiLog;
use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationSync;
use App\Models\Integration\IntegrationSyncRun;
use App\Models\Integration\WebhookDelivery;
use App\Services\Integration\ApiCatalog;
use App\Services\Integration\Connectors\ConnectorRegistry;
use App\Services\Integration\Integrations;
use App\Services\Integration\OpenApi;
use App\Services\Integration\SyncEngine;
use App\Services\Integration\Webhooks;
use App\Services\Integration\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Dashboard, logs, the published endpoints and their documentation. */
class MonitorController extends Controller
{
    private const ZONE = 'Asia/Jakarta';

    public function status(): JsonResponse
    {
        return response()->json(['data' => ['ready' => Integrations::ready()]]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['nullable', Rule::in(['7', '30', '90', 7, 30, 90])]])['days'] ?? 7);
        $from = now(self::ZONE)->subDays($days - 1)->toDateString();
        $sum = 'COALESCE(SUM(requests), 0) as requests, COALESCE(SUM(failed), 0) as failed, COALESCE(SUM(duration_ms), 0) as ms';
        $usage = fn () => DB::table('api_usage_daily')->where('date', '>=', $from);
        $all = $usage()->selectRaw($sum)->first();
        $perDay = $usage()->groupBy('date')->selectRaw("date, {$sum}")->get()->keyBy(fn ($r) => substr((string) $r->date, 0, 10));
        $per = $usage()->groupBy('integration_id')->selectRaw("integration_id, {$sum}")->get()->keyBy('integration_id');
        // the last day decides how an integration is doing
        $recent = DB::table('api_logs')->where('created_at', '>=', now()->subDay())->whereNotNull('integration_id')->groupBy('integration_id')
            ->selectRaw('integration_id, COUNT(*) as n, SUM(CASE WHEN ok THEN 0 ELSE 1 END) as bad')->get()->keyBy('integration_id');
        $lastSync = DB::table('integration_sync_runs as r')->join('integration_syncs as s', 's.id', '=', 'r.sync_id')->where('r.status', '!=', 'RUNNING')->groupBy('s.integration_id')
            ->selectRaw('s.integration_id, MAX(r.finished_at) as at')->pluck('at', 'integration_id');
        $rows = Integration::orderBy('name')->get();
        $list = $rows->map(function (Integration $i) use ($per, $recent, $lastSync) {
            $u = $per->get($i->id);
            $r = $recent->get($i->id);
            $rate = $r && $r->n ? $r->bad / $r->n : 0;

            return $i->only('id', 'name', 'system_name', 'status') + [
                'requests' => (int) ($u->requests ?? 0), 'failed' => (int) ($u->failed ?? 0), 'avg_ms' => ($u->requests ?? 0) ? (int) round($u->ms / $u->requests) : null,
                'last_sync_at' => isset($lastSync[$i->id]) ? Carbon::parse($lastSync[$i->id])->toIso8601String() : null,
                'health' => match (true) {
                    ! $i->active() => 'OFF', $rate >= 0.5 => 'DOWN', $rate >= 0.1 || (! $r && $i->last_test_status === 'FAILED') => 'WARNING', (bool) $r || $i->last_test_status === 'OK' => 'HEALTHY', default => 'NO_TRAFFIC',
                },
            ];
        });
        $trend = [];
        for ($d = $days - 1; $d >= 0; $d--) {
            $date = now(self::ZONE)->subDays($d)->toDateString();
            $trend[] = ['date' => $date, 'ok' => (int) (($perDay[$date]->requests ?? 0) - ($perDay[$date]->failed ?? 0)), 'failed' => (int) ($perDay[$date]->failed ?? 0)];
        }
        $seen = Worker::lastSeen();

        return response()->json(['data' => [
            'connections' => $rows->count(), 'active' => $rows->where('status', 'ACTIVE')->count(), 'inactive' => $rows->where('status', '!=', 'ACTIVE')->count(),
            'failing' => $list->whereIn('health', ['DOWN', 'WARNING'])->count(),
            'requests' => (int) $all->requests, 'successful' => (int) ($all->requests - $all->failed), 'failed' => (int) $all->failed, 'avg_ms' => $all->requests ? (int) round($all->ms / $all->requests) : null,
            'last_sync_at' => $lastSync->max() ? Carbon::parse($lastSync->max())->toIso8601String() : null,
            'unknown_callers' => (int) ($per->get(0)->requests ?? 0),
            'waiting_deliveries' => WebhookDelivery::whereIn('status', ['PENDING', 'SENDING'])->count(), 'running_syncs' => IntegrationSyncRun::where('status', 'RUNNING')->count(),
            // needed only once something has to happen by itself
            'worker' => ['needed' => IntegrationSync::where('is_active', true)->where(fn ($q) => $q->whereNotNull('every_minutes')->orWhereNotNull('events'))->exists() || DB::table('webhook_subscriptions')->where(['direction' => 'OUT', 'is_active' => true])->exists(),
                'seen_at' => $seen ? date(DATE_ATOM, $seen) : null, 'alive' => $seen !== null && time() - $seen < 600],
            'trend' => $trend, 'integrations' => $list->values(),
        ]]);
    }

    // --- logs ---

    public function logs(Request $request): JsonResponse
    {
        $page = $this->query($request)->with('integration:id,name')->orderByDesc('id')->paginate(min(100, max(1, $request->integer('per_page', 50))), ['*'], 'page', max(1, $request->integer('page', 1)));

        return response()->json(['data' => collect($page->items())->map(fn (ApiLog $l) => $this->line($l)), 'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function log(ApiLog $log): JsonResponse
    {
        return response()->json(['data' => $this->line($log) + ['request_body' => self::json($log->request_body), 'response_body' => self::json($log->response_body), 'diagnosis' => self::diagnosis($log), 'can_retry' => self::retryable($log)]]);
    }

    public function export(Request $request): StreamedResponse
    {
        $q = $this->query($request)->with('integration:id,name')->orderByDesc('id')->limit(50000);

        return response()->streamDownload(function () use ($q) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Time (WIB)', 'Integration', 'Direction', 'Kind', 'Method', 'Endpoint', 'Path', 'Status', 'Duration (ms)', 'IP', 'Request size', 'Response size', 'Retries', 'Error', 'Request ID'], escape: '');
            foreach ($q->cursor() as $l) {
                $row = [$l->created_at->setTimezone(self::ZONE)->format('Y-m-d H:i:s'), $l->integration?->name, $l->direction, $l->kind, $l->method, $l->endpoint, $l->path, $l->status, $l->duration_ms, $l->ip, $l->request_size, $l->response_size, $l->retry_count, $l->error, $l->request_id];
                // text from outside must not become a formula in Excel
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'{$v}" : $v, $row), escape: '');
            }
            fclose($out);
        }, 'api-logs-'.now(self::ZONE)->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function retry(Request $request, ApiLog $log, Webhooks $webhooks, SyncEngine $engine): JsonResponse
    {
        if (! self::retryable($log)) {
            throw ValidationException::withMessages(['log' => 'Request ini tidak bisa diulang dari sini.']);
        }
        if ($log->delivery_id) {
            $d = WebhookController::again(WebhookDelivery::findOrFail($log->delivery_id), $webhooks);

            return response()->json(['data' => ['ok' => $d->status === 'DELIVERED', 'message' => $d->error]]);
        }
        $integration = Integration::findOrFail($log->integration_id);
        $endpoint = $integration->endpoints()->findOrFail($log->endpoint_id);
        if ($log->kind === 'SYNC') {
            // the whole synchronization: records that went well are skipped
            $runs = IntegrationSync::with('integration', 'mapping')->where('endpoint_id', $endpoint->id)->get()->map(fn ($s) => $engine->work($engine->start($s, 'MANUAL', $request->user())));
            if ($runs->isEmpty()) {
                throw ValidationException::withMessages(['log' => 'Sinkronisasinya sudah dihapus.']);
            }

            return response()->json(['data' => ['ok' => $runs->every(fn ($r) => $r->status !== 'FAILED'), 'message' => $runs->pluck('message')->filter()->implode(' ') ?: null]]);
        }
        $r = ConnectorRegistry::for($integration)->send($integration, $endpoint, ['page' => 1, 'size' => 10], null, 'TEST');

        return response()->json(['data' => ['ok' => $r->ok, 'message' => $r->error]]);
    }

    private static function retryable(ApiLog $l): bool
    {
        return $l->direction === 'OUT' && ! $l->ok && ($l->delivery_id || ($l->endpoint_id && ($l->kind === 'SYNC' || $l->method === 'GET')));
    }

    private function query(Request $request): Builder
    {
        $f = $request->validate([
            'integration_id' => ['nullable', 'integer'], 'direction' => ['nullable', Rule::in(['IN', 'OUT'])], 'kind' => ['nullable', Rule::in(['API', 'WEBHOOK', 'SYNC', 'TEST', 'TOKEN'])],
            'result' => ['nullable', Rule::in(['ok', 'failed'])], 'status' => ['nullable', 'integer', 'between:100,599'], 'date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d'], 'search' => ['nullable', 'string', 'max:200'],
        ]);
        $day = fn (string $d) => Carbon::createFromFormat('!Y-m-d', $d, self::ZONE);

        return ApiLog::query()
            ->when($f['integration_id'] ?? null, fn ($q, $v) => $q->where('integration_id', $v))->when($f['direction'] ?? null, fn ($q, $v) => $q->where('direction', $v))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))->when($f['result'] ?? null, fn ($q, $v) => $q->where('ok', $v === 'ok'))->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['date_from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $day($v)->utc()))->when($f['date_to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', $day($v)->addDay()->utc()))
            ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => \Illuminate\Support\Str::isUuid($v) ? $w->where('request_id', $v) : $w->where('path', 'like', "%{$v}%")->orWhere('endpoint', 'like', "%{$v}%")->orWhere('error', 'like', "%{$v}%")->orWhere('ip', 'like', "{$v}%")));
    }

    private function line(ApiLog $l): array
    {
        return $l->only('id', 'request_id', 'integration_id', 'direction', 'kind', 'method', 'endpoint', 'path', 'status', 'ok', 'duration_ms', 'ip', 'request_size', 'response_size', 'retry_count', 'error')
            + ['integration' => $l->integration?->name, 'created_at' => $l->created_at->toIso8601String()];
    }

    private static function json(?string $body): mixed
    {
        return $body === null ? null : (json_decode($body, true) ?? $body);
    }

    /** What to do about a failure, in the words of the administrator. */
    private static function diagnosis(ApiLog $l): ?string
    {
        if ($l->ok) {
            return null;
        }
        $in = $l->direction === 'IN';

        return match (true) {
            $l->status === null => 'The other system could not be reached. Check its address, the network, the SSL certificate and the timeout.',
            $l->status === 401 && $in && $l->kind === 'WEBHOOK' => 'Use the same secret on both sides, and check the clock of the sending server.',
            $l->status === 401 => $in ? 'Check the key the system sends; create or rotate one when needed.' : 'The other system refused the credentials. Enter them again on the integration.',
            $l->status === 403 => $in ? 'Check the status, the rights and the IP addresses of the integration.' : 'The credentials are known there, but may not do this.',
            $l->status === 404 => $in ? 'There is no such record, or the endpoint is switched off.' : 'The path does not exist there. Check the Base URL and the path.',
            $l->status === 409 => 'Every new document needs its own Idempotency-Key.',
            in_array($l->status, [400, 422], true) => 'The content was refused; the response says why.',
            $l->status === 429 => $in ? 'Raise the limit, or let the system call less often.' : 'The other system limits the number of requests. Run less often or in bigger pages.',
            $l->status >= 500 => $in ? 'A fault in STOCKWISE: look at this time in the server log.' : 'A fault in the other system. Try again later.',
            default => null,
        };
    }

    // --- published API ---

    public function published(): JsonResponse
    {
        $set = DB::table('api_endpoint_settings')->get()->keyBy('endpoint');
        $use = DB::table('api_usage_daily')->where('direction', 'IN')->where('date', '>=', now(self::ZONE)->subDays(29)->toDateString())->groupBy('endpoint')->selectRaw('endpoint, SUM(requests) as n, SUM(failed) as bad')->get()->keyBy('endpoint');
        $rows = [];
        foreach (ApiCatalog::endpoints() as $id => $e) {
            $rows[] = ['endpoint' => $id, 'method' => $e['method'], 'path' => '/api/v1'.$e['path'], 'scope' => $e['scope'], 'group' => $e['group'], 'summary' => $e['summary'],
                'is_enabled' => (bool) ($set->get($id)->is_enabled ?? true), 'rate_limit' => $set->get($id)?->rate_limit, 'requests' => (int) ($use->get($id)->n ?? 0), 'failed' => (int) ($use->get($id)->bad ?? 0)];
        }

        return response()->json(['data' => $rows, 'meta' => ['default_rate_limit' => (int) config('integration.default_rate_limit')]]);
    }

    public function savePublished(Request $request, string $endpoint): JsonResponse
    {
        abort_unless(isset(ApiCatalog::endpoints()[$endpoint]), 404);
        $data = $request->validate(['is_enabled' => ['required', 'boolean'], 'rate_limit' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        DB::table('api_endpoint_settings')->upsert([['endpoint' => $endpoint, 'is_enabled' => $data['is_enabled'], 'rate_limit' => $data['rate_limit'] ?? null, 'updated_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]], ['endpoint'], ['is_enabled', 'rate_limit', 'updated_by', 'updated_at']);

        return $this->published();
    }

    // --- documentation ---

    public function openapi(): JsonResponse
    {
        return response()->json(OpenApi::document());
    }

    /** A link for a developer outside: only what this integration may use, for a limited time. */
    public function shareDocs(Request $request, Integration $integration): JsonResponse
    {
        $days = (int) $request->validate(['days' => ['required', 'integer', 'min:1', 'max:90']])['days'];
        $signed = URL::temporarySignedRoute('api.public.api-docs', $until = now()->addDays($days), ['uuid' => $integration->uuid], absolute: false);

        $host = rtrim((string) (config('stockwise.share_url') ?: config('app.url')), '/');
        $query = parse_url($signed, PHP_URL_QUERY);

        // the page for a person, the OpenAPI file for a program
        return response()->json(['data' => ['url' => "{$host}/api-docs/{$integration->uuid}?{$query}", 'openapi_url' => "{$host}/api/public/api-docs/{$integration->uuid}?{$query}", 'expires_at' => $until->toIso8601String()]]);
    }

    public function sharedDocs(string $uuid): JsonResponse
    {
        abort_unless(Integrations::ready(), 404);
        $i = Integration::where('uuid', $uuid)->where('status', '!=', 'INACTIVE')->firstOrFail();

        return response()->json(OpenApi::document($i->scopes->pluck('scope')->all()));
    }
}
