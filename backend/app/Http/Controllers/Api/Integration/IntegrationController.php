<?php

namespace App\Http\Controllers\Api\Integration;

use App\Http\Controllers\Controller;
use App\Models\Integration\ApiKey;
use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationCredential;
use App\Models\Integration\IntegrationEndpoint;
use App\Models\Integration\IntegrationMapping;
use App\Models\User;
use App\Services\Integration\Access;
use App\Services\Integration\ApiCatalog;
use App\Services\Integration\ApiKeys;
use App\Services\Integration\Connectors\ConnectorRegistry;
use App\Services\Integration\DataReader;
use App\Services\Integration\EntityWriter;
use App\Services\Integration\IntegrationEvents;
use App\Services\Integration\JsonPath;
use App\Services\Integration\MappingEngine;
use App\Services\Integration\Redactor;
use App\Services\Integration\UrlGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The integrations themselves: who they are, their keys and rights, how they are reached, their mappings. */
class IntegrationController extends Controller
{
    /** what the screens choose from */
    public function catalog(): JsonResponse
    {
        $flat = function (array $fields, string $prefix = '') use (&$flat) {
            $out = [];
            foreach ($fields as $name => $type) {
                is_array($type) ? $out = [...$out, ['path' => $prefix.$name, 'type' => 'json'], ...$flat($type, "{$prefix}{$name}[*].")] : $out[] = ['path' => $prefix.$name, 'type' => $type];
            }

            return $out;
        };

        return response()->json(['data' => [
            'access' => Access::choices(),
            'events' => collect(ApiCatalog::EVENTS)->map(fn ($e, $k) => ['type' => $k, 'label' => $e[0], 'scope' => $e[1]])->values(),
            'connectors' => collect(ConnectorRegistry::CONNECTORS)->map(fn ($c) => $c::label()),
            'in_entities' => collect(EntityWriter::ENTITIES)->map(fn ($e, $k) => ['key' => $k, 'label' => $e[0], 'fields' => collect($e[1])->map(fn ($f, $n) => ['path' => $n, 'type' => $f[0], 'required' => $f[1], 'label' => $f[2]])->values()])->values(),
            'out_entities' => collect(DataReader::ENTITIES)->map(fn ($e, $k) => ['key' => $k, 'label' => $e[0], 'scope' => DataReader::scope($k), 'fields' => $flat($e[2])])->values(),
            'types' => MappingEngine::TYPES,
            'functions' => collect(MappingEngine::FUNCTIONS)->map(fn ($f, $k) => ['fn' => $k, 'label' => $f[0], 'args' => $f[1]])->values(),
            'operators' => MappingEngine::OPERATORS,
        ]]);
    }

    public function index(): JsonResponse
    {
        $rows = Integration::withCount(['keys as active_keys' => fn ($q) => $q->whereNull('revoked_at')->where(fn ($x) => $x->whereNull('expires_at')->orWhere('expires_at', '>', now())), 'scopes', 'endpoints', 'webhooks', 'syncs'])->orderBy('name')->get();
        $last = DB::table('api_logs')->whereIn('integration_id', $rows->pluck('id'))->groupBy('integration_id')->selectRaw('integration_id, MAX(created_at) as at')->pluck('at', 'integration_id');

        return response()->json(['data' => $rows->map(fn (Integration $i) => $this->head($i) + [
            'active_keys' => $i->active_keys, 'scopes_count' => $i->scopes_count, 'endpoints_count' => $i->endpoints_count, 'webhooks_count' => $i->webhooks_count, 'syncs_count' => $i->syncs_count,
            'last_activity_at' => isset($last[$i->id]) ? Carbon::parse($last[$i->id])->toIso8601String() : null,
        ])]);
    }

    public function show(Integration $integration): JsonResponse
    {
        return response()->json(['data' => $this->full($integration)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $i = DB::transaction(function () use ($data, $request) {
            $i = Integration::create($data + ['uuid' => (string) Str::uuid(), 'status' => 'DRAFT', 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
            $i->update(['service_user_id' => $this->serviceUser($i)->id]);

            return $i;
        });

        return response()->json(['data' => $this->full($i)], 201);
    }

    /** In one step: an active integration with its rights and its first key, for a system that only calls STOCKWISE. */
    public function quick(Request $request, ApiKeys $keys): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', $this->freeName()], 'scopes' => ['required', 'array', 'min:1', $this->knownRights()],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        [$i, $plain] = DB::transaction(function () use ($data, $request, $keys) {
            $by = $request->user();
            $i = Integration::create(['name' => $data['name'], 'connector' => 'rest', 'uuid' => (string) Str::uuid(), 'status' => 'ACTIVE', 'created_by' => $by->id, 'updated_by' => $by->id]);
            $i->update(['service_user_id' => $this->serviceUser($i)->id]);
            $this->saveRights($i, $data['scopes']);

            return [$i, $keys->issue($i, mb_substr($data['name'], 0, 80), isset($data['expires_in_days']) ? now()->addDays((int) $data['expires_in_days']) : null, $by)[1]];
        });
        IntegrationEvents::forget();
        $example = collect(ApiCatalog::endpoints())->first(fn ($e) => $e['method'] === 'GET' && ! isset($e['one']) && $i->access()->can($e['scope']));

        return response()->json(['data' => $this->full($i->refresh()), 'plain_key' => $plain, 'example' => $example['path'] ?? '/ping'], 201)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, Integration $integration): JsonResponse
    {
        $data = $this->validated($request, $integration);
        DB::transaction(function () use ($request, $integration, $data) {
            $host = fn (?string $u) => strtolower(parse_url((string) $u, PHP_URL_SCHEME).'://'.parse_url((string) $u, PHP_URL_HOST).':'.parse_url((string) $u, PHP_URL_PORT));
            if (array_key_exists('base_url', $data) && $integration->credential && $host($data['base_url']) !== $host($integration->base_url) && ! $request->user()->hasPermission('integration.credentials')) {
                // stored credentials must not be sent to a new host by somebody who may not handle them
                throw ValidationException::withMessages(['base_url' => 'Mengganti alamat sistem butuh izin mengelola kredensial.']);
            }
            $integration->update($data + ['updated_by' => $request->user()->id]);
            if (isset($data['name'])) {
                $integration->serviceUser?->update(['name' => mb_substr("API: {$data['name']}", 0, 150)]);
            }
        });

        return $this->show($integration->refresh());
    }

    public function status(Request $request, Integration $integration): JsonResponse
    {
        $status = $request->validate(['status' => ['required', Rule::in(Integration::STATUSES)]])['status'];
        if ($status === 'ACTIVE' && ! $integration->keys()->exists() && blank($integration->base_url) && ! $integration->webhooks()->exists()) {
            throw ValidationException::withMessages(['status' => 'Belum ada yang bisa dijalankan. Buat API key, isi alamat sistem, atau tambahkan webhook dulu.']);
        }
        $integration->update(['status' => $status, 'updated_by' => $request->user()->id]);
        IntegrationEvents::forget();

        return $this->show($integration);
    }

    /** Leaves the lists; its keys stop at once, its log stays. */
    public function destroy(Integration $integration): JsonResponse
    {
        DB::transaction(function () use ($integration) {
            $integration->keys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            IntegrationCredential::where('integration_id', $integration->id)->update(['secret' => null, 'revoked_at' => now()]);
            $integration->syncs()->update(['is_active' => false]);
            $integration->webhooks()->update(['is_active' => false]);
            $integration->update(['status' => 'INACTIVE']);
            $integration->delete();
        });

        return response()->json(null, 204);
    }

    // --- rights ---

    public function access(Request $request, Integration $integration): JsonResponse
    {
        $data = $request->validate([
            'scopes' => ['present', 'array', $this->knownRights()],
            'ip_rules' => ['present', 'array', 'max:50'], 'ip_rules.*.cidr' => ['required', 'string', 'distinct', 'max:60', function ($a, $v, $fail) {
                [$ip, $bits] = array_pad(explode('/', (string) $v, 2), 2, null);
                $v6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
                if (filter_var($ip, FILTER_VALIDATE_IP) === false || ($bits !== null && (! ctype_digit($bits) || (int) $bits > ($v6 ? 128 : 32)))) {
                    $fail("{$v} bukan alamat IP atau rentang (contoh: 10.10.20.5 atau 10.10.20.0/24).");
                }
            }],
            'ip_rules.*.action' => ['required', Rule::in(['ALLOW', 'DENY'])], 'ip_rules.*.note' => ['nullable', 'string', 'max:120'],
        ]);
        DB::transaction(function () use ($integration, $data, $request) {
            $this->saveRights($integration, $data['scopes']);
            $integration->ipRules()->delete();
            $integration->ipRules()->createMany(array_map(fn ($r) => ['cidr' => $r['cidr'], 'action' => $r['action'], 'note' => $r['note'] ?? null], $data['ip_rules']));
            $integration->update(['updated_by' => $request->user()->id]);
        });

        return $this->show($integration->refresh());
    }

    // --- keys and credentials: permission integration.credentials ---

    public function issueKey(Request $request, Integration $integration, ApiKeys $keys): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:3650']]);
        [$key, $plain] = $keys->issue($integration, $data['name'], isset($data['expires_in_days']) ? now()->addDays((int) $data['expires_in_days']) : null, $request->user());

        return response()->json(['data' => $this->key($key), 'plain_key' => $plain], 201)->header('Cache-Control', 'no-store');
    }

    public function rotateKey(Request $request, Integration $integration, ApiKey $key, ApiKeys $keys): JsonResponse
    {
        abort_unless($key->integration_id === $integration->id, 404);
        $hours = (int) $request->validate(['grace_hours' => ['required', 'integer', 'min:0', 'max:720']])['grace_hours'];
        if ($key->state() !== 'ACTIVE' || $key->replaced_by_id) {
            throw ValidationException::withMessages(['key' => 'Key ini sudah tidak aktif atau sudah dirotasi. Buat key baru.']);
        }
        [$new, $plain] = $keys->rotate($key, $hours, $request->user());

        return response()->json(['data' => $this->key($new), 'plain_key' => $plain], 201)->header('Cache-Control', 'no-store');
    }

    public function revokeKey(Integration $integration, ApiKey $key): JsonResponse
    {
        abort_unless($key->integration_id === $integration->id, 404);
        $key->revoked_at ?? $key->update(['revoked_at' => now()]);

        return $this->show($integration);
    }

    public function credentials(Request $request, Integration $integration): JsonResponse
    {
        $type = $request->validate(['auth_type' => ['required', Rule::in(['NONE', 'API_KEY', 'BEARER', 'BASIC', 'OAUTH2', 'CUSTOM'])]])['auth_type'];
        $header = ['string', 'max:80', 'regex:/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', Rule::notIn(['Host', 'host', 'Content-Length', 'content-length', 'Transfer-Encoding', 'transfer-encoding'])];
        $value = ['string', 'max:4000', 'regex:/^[^\r\n\0]+$/'];
        $rules = match ($type) {
            'NONE' => [],
            'API_KEY' => ['secret.in' => ['required', Rule::in(['header', 'query'])], 'secret.name' => ['required', ...$header], 'secret.value' => ['required', ...$value]],
            'BEARER' => ['secret.token' => ['required', ...$value]],
            'BASIC' => ['secret.username' => ['required', ...$value], 'secret.password' => ['required', ...$value]],
            'OAUTH2' => ['secret.token_url' => ['required', 'string', 'max:500', fn ($a, $v, $fail) => UrlGuard::check((string) $v, 'secret.token_url')], 'secret.client_id' => ['required', ...$value], 'secret.client_secret' => ['required', ...$value],
                'secret.scope' => ['nullable', 'string', 'max:500'], 'secret.client_auth' => ['nullable', Rule::in(['body', 'basic'])]],
            'CUSTOM' => ['secret.headers' => ['required', 'array', 'min:1', 'max:10', function ($a, $v, $fail) use ($header) {
                foreach (array_keys((array) $v) as $name) {
                    if (validator(['n' => (string) $name], ['n' => $header])->fails()) {
                        $fail("Nama header \"{$name}\" tidak boleh dipakai.");
                    }
                }
            }], 'secret.headers.*' => ['required', ...$value]],
        };
        $secret = $rules ? $request->validate($rules)['secret'] : [];
        DB::transaction(function () use ($integration, $type, $secret, $request) {
            // the replaced secret is not kept, only that it was there
            IntegrationCredential::where('integration_id', $integration->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'secret' => null]);
            if ($type !== 'NONE') {
                IntegrationCredential::create(['integration_id' => $integration->id, 'auth_type' => $type, 'secret' => $secret, 'hint' => self::hint($secret), 'created_by' => $request->user()->id]);
            }
        });

        return $this->show($integration->refresh());
    }

    /** What a screen may show of a secret: names as they are, values by their last characters. */
    private static function hint(array $secret): array
    {
        $out = [];
        foreach ($secret as $k => $v) {
            $out[$k] = match (true) {
                is_array($v) => self::hint(array_map(fn ($x) => ['v' => $x], $v)),
                in_array($k, ['in', 'name', 'username', 'client_id', 'token_url', 'scope', 'client_auth'], true) => $v,
                default => strlen((string) $v) >= 12 ? '••••'.substr((string) $v, -4) : '••••',
            };
        }

        return $out;
    }

    // --- requests ---

    public function saveEndpoint(Request $request, Integration $integration, ?IntegrationEndpoint $endpoint = null): JsonResponse
    {
        abort_if($endpoint && $endpoint->integration_id !== $integration->id, 404);
        $data = $this->endpointData($request, $integration, $endpoint);
        $endpoint ? $endpoint->update($data) : $endpoint = $integration->endpoints()->create($data);

        return response()->json(['data' => $endpoint->refresh()], $endpoint->wasRecentlyCreated ? 201 : 200);
    }

    public function deleteEndpoint(Integration $integration, IntegrationEndpoint $endpoint): JsonResponse
    {
        abort_unless($endpoint->integration_id === $integration->id, 404);
        if ($integration->syncs()->where('endpoint_id', $endpoint->id)->exists()) {
            throw ValidationException::withMessages(['endpoint' => 'Request ini dipakai sinkronisasi. Hapus sinkronisasinya dulu.']);
        }
        $endpoint->delete();

        return response()->json(null, 204);
    }

    public function test(Integration $integration): JsonResponse
    {
        if (blank($integration->base_url)) {
            throw ValidationException::withMessages(['base_url' => 'Isi alamat sistem (Base URL) dulu.']);
        }
        $r = ConnectorRegistry::for($integration)->testConnection($integration);
        $integration->update(['last_test_status' => $r->ok ? 'OK' : 'FAILED', 'last_test_message' => mb_substr($r->ok ? "HTTP {$r->status}" : (string) $r->error, 0, 500), 'last_test_at' => now()]);

        return response()->json(['data' => ['ok' => $r->ok, 'status' => $r->status, 'error' => $r->error, 'duration_ms' => $r->durationMs, 'request_id' => $r->requestId]]);
    }

    /** Sends a request as typed (saved or not) and shows the answer. */
    public function trySend(Request $request, Integration $integration): JsonResponse
    {
        if (blank($integration->base_url)) {
            throw ValidationException::withMessages(['base_url' => 'Isi alamat sistem (Base URL) dulu.']);
        }
        $e = new IntegrationEndpoint($this->endpointData($request, $integration, null, draft: true));
        if ($e->method !== 'GET' && ! $request->boolean('confirmed')) {
            throw ValidationException::withMessages(['confirmed' => "Request {$e->method} bisa mengubah data di sistem tujuan. Konfirmasi dulu."]);
        }
        $e->id = $request->integer('endpoint_id') && $integration->endpoints()->whereKey($request->integer('endpoint_id'))->exists() ? $request->integer('endpoint_id') : null;
        $r = ConnectorRegistry::for($integration)->send($integration, $e, ['page' => 1, 'size' => 10] + (array) $request->input('vars', []), null, 'TEST');
        $json = $r->json();
        $path = $e->options['records_path'] ?? null;
        $records = filled($path) ? JsonPath::get($json, $path) : $json;
        $sample = is_array($records) ? (array_is_list($records) ? ($records[0] ?? null) : $records) : null;
        $missing = $sample === null ? [] : array_values(array_filter((array) ($e->options['required_fields'] ?? []), fn ($p) => JsonPath::get($sample, $p) === null));

        return response()->json(['data' => [
            'ok' => $r->ok, 'status' => $r->status, 'error' => $r->error, 'duration_ms' => $r->durationMs, 'request_id' => $r->requestId,
            'body' => is_array($json) ? Redactor::data(self::cut($json)) : Redactor::text(mb_strcut((string) $r->body, 0, 20000)), 'is_json' => is_array($json),
            'records' => is_array($records) ? (array_is_list($records) ? count($records) : 1) : null,
            'records_path_found' => ! filled($path) || is_array($records), 'missing_fields' => $missing,
            'sample' => is_array($sample) ? Redactor::data($sample) : null, 'paths' => is_array($sample) ? JsonPath::paths($sample) : [],
        ]]);
    }

    /** the first rows are enough to look at */
    private static function cut(array $data, int $depth = 0): array
    {
        if (array_is_list($data)) {
            $data = array_slice($data, 0, 20);
        }

        return array_map(fn ($v) => is_array($v) && $depth < 8 ? self::cut($v, $depth + 1) : $v, $data);
    }

    private function endpointData(Request $request, Integration $integration, ?IntegrationEndpoint $endpoint, bool $draft = false): array
    {
        $noSecrets = function (string $attr, mixed $v, $fail) {
            foreach ((array) $v as $name => $x) {
                if (is_string($name) && Redactor::isSecret($name) && filled($x)) {
                    $fail("\"{$name}\" terlihat seperti kredensial. Isi di Authentication supaya tersimpan terenkripsi.");
                }
                if (! is_scalar($x) && $x !== null) {
                    $fail("Nilai \"{$name}\" harus berupa teks.");
                }
            }
        };
        $data = $request->validate([
            'name' => [$draft ? 'nullable' : 'required', 'string', 'max:120', ...($draft ? [] : [Rule::unique('integration_endpoints', 'name')->where('integration_id', $integration->id)->ignore($endpoint?->id)])],
            'method' => ['required', Rule::in(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])],
            'path' => ['present', 'nullable', 'string', 'max:500', function ($a, $v, $fail) {
                if (preg_match('#^\s*([a-z][a-z0-9+.-]*:|//)|\\\\|[\r\n\s]|(^|/)\.\.(/|$)#i', (string) preg_replace('/\{\{.*?\}\}/', 'x', (string) $v))) {
                    $fail('Path ditulis tanpa alamat server, misalnya /v1/products.');
                }
            }],
            'headers' => ['nullable', 'array', 'max:20', $noSecrets, function ($a, $v, $fail) {
                foreach ((array) $v as $n => $x) {
                    if (! preg_match('/^[A-Za-z0-9_-]{1,80}$/', (string) $n) || in_array(strtolower((string) $n), ['host', 'content-length', 'transfer-encoding', 'connection'], true) || preg_match('/[\r\n]/', (string) (is_scalar($x) ? $x : ''))) {
                        $fail("Header \"{$n}\" tidak boleh dipakai.");
                    }
                }
            }],
            'query' => ['nullable', 'array', 'max:40', $noSecrets], 'body' => ['nullable', 'array'],
            'options' => ['nullable', 'array'], 'options.timeout' => ['nullable', 'integer', 'min:1', 'max:60'], 'options.retries' => ['nullable', 'integer', 'min:0', 'max:5'],
            'options.records_path' => ['nullable', 'string', 'max:200', self::path()], 'options.id_path' => ['nullable', 'string', 'max:200', self::path()],
            'options.required_fields' => ['nullable', 'array', 'max:30'], 'options.required_fields.*' => ['string', 'max:200', self::path()],
            'options.pagination' => ['nullable', 'array'], 'options.pagination.type' => ['nullable', Rule::in(['NONE', 'PAGE', 'OFFSET', 'CURSOR'])],
            'options.pagination.param' => ['nullable', 'string', 'max:60'], 'options.pagination.size_param' => ['nullable', 'string', 'max:60'],
            'options.pagination.next_path' => ['nullable', 'required_if:options.pagination.type,CURSOR', 'string', 'max:200', self::path()],
            'options.since_param' => ['nullable', 'string', 'max:60'], 'options.send_as' => ['nullable', Rule::in(['RECORD', 'BATCH'])], 'options.batch_path' => ['nullable', 'string', 'max:120'],
        ]);

        return ['path' => trim((string) ($data['path'] ?? '')), 'options' => array_filter($data['options'] ?? [], fn ($v) => $v !== null && $v !== '' && $v !== [])] + $data;
    }

    private static function path(): \Closure
    {
        return fn ($a, $v, $fail) => JsonPath::valid((string) $v) ? null : $fail("\"{$v}\" bukan JSON path (contoh: data.items atau lines[0].code).");
    }

    // --- mappings ---

    public function saveMapping(Request $request, Integration $integration, ?IntegrationMapping $mapping = null): JsonResponse
    {
        abort_if($mapping && $mapping->integration_id !== $integration->id, 404);
        $data = $this->mappingData($request);
        $mapping = DB::transaction(function () use ($integration, $mapping, $data) {
            $head = array_intersect_key($data, array_flip(['name', 'direction', 'entity', 'is_active']));
            $mapping ? $mapping->update($head) : $mapping = $integration->mappings()->create($head);
            $mapping->fields()->delete();
            foreach (array_values($data['fields']) as $n => $f) {
                $mapping->fields()->create(['sort' => $n] + $f);
            }

            return $mapping;
        });

        return response()->json(['data' => $this->mapping($mapping->refresh()->load('fields'))]);
    }

    public function deleteMapping(Integration $integration, IntegrationMapping $mapping): JsonResponse
    {
        abort_unless($mapping->integration_id === $integration->id, 404);
        if ($integration->syncs()->where('mapping_id', $mapping->id)->exists() || $integration->webhooks()->where('mapping_id', $mapping->id)->exists()) {
            throw ValidationException::withMessages(['mapping' => 'Mapping ini dipakai sinkronisasi atau webhook.']);
        }
        $mapping->delete();

        return response()->json(null, 204);
    }

    /** What the mapping on the screen makes of a sample; nothing is saved. */
    public function previewMapping(Request $request, Integration $integration, MappingEngine $engine, DataReader $reader): JsonResponse
    {
        $data = $this->mappingData($request);
        $sample = $request->validate(['sample' => ['nullable', 'array']])['sample'] ?? null;
        if ($data['direction'] === 'OUT' && ! $sample) {
            // one of our own records, with the prices only if this integration may see them
            if (! $integration->hasScope(DataReader::scope($data['entity']))) {
                throw ValidationException::withMessages(['entity' => 'Integrasi ini belum punya izin '.DataReader::scope($data['entity']).'.']);
            }
            $sample = $reader->page($data['entity'], ['per_page' => 1], $integration->access())->first();
        }
        if (! $sample) {
            throw ValidationException::withMessages(['sample' => 'Belum ada contoh data.']);
        }
        $fields = array_map(fn ($f) => new \App\Models\Integration\IntegrationFieldMapping($f), $data['fields']);
        $out = $engine->map($fields, $sample);

        return response()->json(['data' => ['sample' => $sample, 'record' => (object) $out['record'], 'errors' => (object) $out['errors']]]);
    }

    private function mappingData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'direction' => ['required', Rule::in(['IN', 'OUT'])],
            'entity' => ['required', Rule::in(array_keys($request->input('direction') === 'IN' ? EntityWriter::ENTITIES : DataReader::ENTITIES))], 'is_active' => ['sometimes', 'boolean'],
            'fields' => ['required', 'array', 'min:1', 'max:100'],
            'fields.*.source_path' => ['nullable', 'string', 'max:200', self::path()], 'fields.*.target_field' => ['required', 'string', 'max:120', 'distinct', 'regex:/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/'],
            'fields.*.data_type' => ['required', Rule::in(MappingEngine::TYPES)], 'fields.*.static_value' => ['nullable', 'string', 'max:1000'], 'fields.*.default_value' => ['nullable', 'string', 'max:1000'],
            'fields.*.is_required' => ['sometimes', 'boolean'], 'fields.*.transforms' => ['nullable', 'array', 'max:10'], 'fields.*.transforms.*.fn' => ['required', Rule::in(array_keys(MappingEngine::FUNCTIONS))],
            'fields.*.transforms.*' => ['array'], 'fields.*.condition' => ['nullable', 'array'], 'fields.*.condition.path' => ['required_with:fields.*.condition', 'string', 'max:200', self::path()],
            'fields.*.condition.op' => ['required_with:fields.*.condition', Rule::in(MappingEngine::OPERATORS)], 'fields.*.condition.value' => ['nullable', 'string', 'max:500'],
        ], ['fields.*.target_field.distinct' => 'Satu field tujuan hanya boleh dipetakan sekali.']);
        if ($data['direction'] === 'IN') {
            $known = EntityWriter::ENTITIES[$data['entity']][1];
            $given = array_column($data['fields'], 'target_field');
            if ($bad = array_diff($given, array_keys($known))) {
                throw ValidationException::withMessages(['fields' => 'Field tidak dikenal: '.implode(', ', $bad).'.']);
            }
            if ($missing = array_diff(array_keys(array_filter($known, fn ($f) => $f[1])), $given)) {
                throw ValidationException::withMessages(['fields' => 'Field wajib belum dipetakan: '.implode(', ', $missing).'.']);
            }
        }
        foreach ($data['fields'] as $n => &$f) {
            $f += ['source_path' => null, 'static_value' => null, 'default_value' => null, 'is_required' => false, 'transforms' => null, 'condition' => null];
            if (blank($f['source_path']) && blank($f['static_value']) && blank($f['default_value']) && ! $f['transforms']) {
                throw ValidationException::withMessages(["fields.{$n}.source_path" => "{$f['target_field']}: pilih field sumber atau isi nilai tetap."]);
            }
            foreach ($f['transforms'] ?? [] as $k => $t) {
                // only the arguments the function knows
                $f['transforms'][$k] = array_intersect_key($request->input("fields.{$n}.transforms.{$k}"), array_flip(['fn', ...MappingEngine::FUNCTIONS[$t['fn']][1]]));
            }
        }

        return $data;
    }

    // --- to another installation, without credentials ---

    public function export(Integration $integration): JsonResponse
    {
        $i = $integration->load('scopes', 'endpoints', 'mappings.fields', 'webhooks', 'syncs');
        $endpoints = $i->endpoints->pluck('name', 'id');
        $mappings = $i->mappings->pluck('name', 'id');

        return response()->json(['stockwise_integration' => 1, 'exported_at' => now()->toIso8601String(),
            'integration' => $i->only('name', 'system_name', 'description', 'connector', 'base_url', 'settings'),
            'scopes' => $i->scopes->pluck('scope'),
            'endpoints' => $i->endpoints->map->only('name', 'method', 'path', 'headers', 'query', 'body', 'options'),
            'mappings' => $i->mappings->map(fn ($m) => $m->only('name', 'direction', 'entity', 'is_active') + ['fields' => $m->fields->map->only('source_path', 'target_field', 'data_type', 'transforms', 'static_value', 'default_value', 'is_required', 'condition')]),
            'syncs' => $i->syncs->map(fn ($s) => $s->only('name', 'mode', 'every_minutes', 'events', 'batch_size', 'retry_minutes', 'conflict_rule') + ['endpoint' => $endpoints[$s->endpoint_id] ?? null, 'mapping' => $mappings[$s->mapping_id] ?? null]),
        ]);
    }

    /** An exported file becomes a DRAFT; everything goes through the same checks as on the screens, and all is off. */
    public function import(Request $request): JsonResponse
    {
        $f = $request->validate(['file' => ['required', 'array'], 'file.stockwise_integration' => ['required', 'in:1'], 'file.integration' => ['required', 'array'], 'file.scopes' => ['array'], 'file.endpoints' => ['array', 'max:100'], 'file.mappings' => ['array', 'max:100'], 'file.syncs' => ['array', 'max:100']],
            ['file.stockwise_integration.required' => 'Ini bukan file ekspor integrasi STOCKWISE.'])['file'];
        $as = function (array $input) use ($request): Request {
            $r = Request::create('/', 'POST', $input);
            $r->setUserResolver($request->getUserResolver());

            return $r;
        };
        $i = DB::transaction(function () use ($f, $as) {
            $head = $f['integration'];
            for ($n = 2, $name = (string) ($head['name'] ?? ''); Integration::whereRaw('LOWER(name) = ?', [mb_strtolower($head['name'] ?? '')])->exists(); $n++) {
                $head['name'] = mb_substr($name, 0, 110)." ({$n})";
            }
            $i = Integration::findOrFail($this->store($as($head))->getData(true)['data']['id']);
            $this->access($as(['scopes' => $f['scopes'] ?? [], 'ip_rules' => []]), $i);
            foreach ($f['endpoints'] ?? [] as $e) {
                $this->saveEndpoint($as((array) $e), $i);
            }
            foreach ($f['mappings'] ?? [] as $m) {
                $this->saveMapping($as((array) $m), $i);
            }
            foreach ($f['syncs'] ?? [] as $s) {
                app(SyncController::class)->store($as(['integration_id' => $i->id, 'is_active' => false, 'endpoint_id' => $i->endpoints()->where('name', $s['endpoint'] ?? '')->value('id'),
                    'mapping_id' => $i->mappings()->where('name', $s['mapping'] ?? '')->value('id')] + (array) $s));
            }

            return $i;
        });

        return response()->json(['data' => $this->full($i->refresh())], 201);
    }

    // --- shapes ---

    private function validated(Request $request, ?Integration $i = null): array
    {
        $data = $request->validate([
            'name' => [$i ? 'sometimes' : 'required', 'required', 'string', 'max:120', $this->freeName($i)],
            'system_name' => ['nullable', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:500'], 'connector' => ['sometimes', Rule::in(array_keys(ConnectorRegistry::CONNECTORS))],
            'base_url' => ['nullable', 'string', 'max:500', function ($a, $v, $fail) {
                if (parse_url((string) $v, PHP_URL_QUERY) || parse_url((string) $v, PHP_URL_FRAGMENT)) {
                    $fail('Base URL ditulis tanpa ? atau #. Isi parameter di request.');
                }
                UrlGuard::check((string) $v, 'base_url');
            }],
            'settings' => ['nullable', 'array:timeout,verify_ssl,rate_limit'], 'settings.timeout' => ['nullable', 'integer', 'min:1', 'max:60'],
            'settings.verify_ssl' => ['nullable', 'boolean'], 'settings.rate_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        return $data;
    }

    /** Rights the catalogue knows; a list of hundreds is checked in one go. */
    private function knownRights(): \Closure
    {
        return function ($a, $v, $fail) {
            foreach ((array) $v as $r) {
                if (! is_string($r) || ! isset(Access::known()[$r])) {
                    $fail('Hak akses tidak dikenal: '.(is_string($r) ? mb_substr($r, 0, 80) : '?').'.');

                    return;
                }
            }
        };
    }

    private function saveRights(Integration $i, array $rights): void
    {
        $i->scopes()->delete();
        $i->scopes()->insert(array_map(fn ($r) => ['integration_id' => $i->id, 'scope' => $r], array_values(array_unique($rights))));
        $i->unsetRelation('scopes');
    }

    private function freeName(?Integration $i = null): \Closure
    {
        return function ($a, $v, $fail) use ($i) {
            if (Integration::whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $v))])->when($i, fn ($q) => $q->whereKeyNot($i->id))->exists()) {
                $fail('Nama integrasi ini sudah dipakai.');
            }
        };
    }

    /** The user its documents belong to: no role, switched off, a password nobody knows. */
    private function serviceUser(Integration $i): User
    {
        return User::create(['name' => mb_substr("API: {$i->name}", 0, 150), 'username' => 'api-'.substr($i->uuid, 0, 13), 'password' => Str::random(64), 'position' => 'API Integration', 'is_active' => false]);
    }

    private function head(Integration $i): array
    {
        return $i->only('id', 'uuid', 'name', 'system_name', 'description', 'connector', 'base_url', 'status', 'last_test_status', 'last_test_message') + [
            'settings' => (object) ($i->settings ?? []), 'last_test_at' => $i->last_test_at?->toIso8601String(), 'created_at' => $i->created_at?->toIso8601String()];
    }

    private function full(Integration $i): array
    {
        $i->load('keys', 'scopes', 'ipRules', 'endpoints', 'mappings.fields', 'credential');

        return $this->head($i) + [
            'scopes' => collect(Access::expand($i->scopes->pluck('scope')))->sort()->values(), 'ip_rules' => $i->ipRules->map->only('cidr', 'action', 'note'), 'keys' => $i->keys->map(fn ($k) => $this->key($k)),
            'credential' => $i->credential ? ['auth_type' => $i->credential->auth_type, 'hint' => (object) ($i->credential->hint ?? []), 'updated_at' => $i->credential->created_at?->toIso8601String()] : null,
            'endpoints' => $i->endpoints, 'mappings' => $i->mappings->map(fn ($m) => $this->mapping($m)),
        ];
    }

    private function mapping(IntegrationMapping $m): array
    {
        return $m->only('id', 'name', 'direction', 'entity', 'is_active') + ['fields' => $m->fields->map->only('source_path', 'target_field', 'data_type', 'transforms', 'static_value', 'default_value', 'is_required', 'condition')];
    }

    private function key(ApiKey $k): array
    {
        return $k->only('id', 'name', 'prefix', 'last_used_ip') + ['state' => $k->state(), 'rotated' => $k->replaced_by_id !== null, 'expires_at' => $k->expires_at?->toIso8601String(),
            'last_used_at' => $k->last_used_at?->toIso8601String(), 'revoked_at' => $k->revoked_at?->toIso8601String(), 'created_at' => $k->created_at?->toIso8601String()];
    }
}
