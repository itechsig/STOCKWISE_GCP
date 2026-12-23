<?php

namespace App\Http\Controllers\Api\Integration;

use App\Http\Controllers\Controller;
use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationEvent;
use App\Models\Integration\WebhookDelivery;
use App\Models\Integration\WebhookSubscription;
use App\Services\Integration\ApiCatalog;
use App\Services\Integration\IntegrationEvents;
use App\Services\Integration\JsonPath;
use App\Services\Integration\UrlGuard;
use App\Services\Integration\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Webhooks as the administrator sees them: subscriptions, deliveries and what came in. */
class WebhookController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = WebhookSubscription::with('integration')->whereHas('integration')->when($request->integer('integration_id'), fn ($q, $id) => $q->where('integration_id', $id))
            ->withCount(['deliveries as delivered' => fn ($q) => $q->where('status', 'DELIVERED'), 'deliveries as waiting' => fn ($q) => $q->whereIn('status', ['PENDING', 'SENDING']), 'deliveries as undelivered' => fn ($q) => $q->where('status', 'FAILED'),
                'receipts as processed' => fn ($q) => $q->where('status', 'PROCESSED'), 'receipts as refused' => fn ($q) => $q->where('status', 'FAILED')])
            ->orderBy('integration_id')->orderBy('id')->get();

        return response()->json(['data' => $rows->map(fn ($w) => $this->present($w))]);
    }

    public function store(Request $request): JsonResponse
    {
        $integration = Integration::findOrFail($request->validate(['integration_id' => ['required', 'integer'], 'direction' => ['required', Rule::in(['IN', 'OUT'])]])['integration_id']);
        $data = $this->validated($request, $integration, $request->input('direction'));
        $given = $request->validate(['secret' => ['nullable', 'string', 'min:16', 'max:500']])['secret'] ?? null;
        $secret = $given ?: self::newSecret();
        $w = WebhookSubscription::create($data + ['uuid' => (string) Str::uuid(), 'integration_id' => $integration->id, 'direction' => $request->input('direction'), 'secret' => $secret, 'is_active' => true]);
        IntegrationEvents::forget();

        return response()->json(['data' => $this->present($w->refresh()), 'plain_secret' => $given ? null : $secret], 201)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, WebhookSubscription $webhook): JsonResponse
    {
        $webhook->update($this->validated($request, $webhook->integration, $webhook->direction));
        IntegrationEvents::forget();

        return response()->json(['data' => $this->present($webhook->refresh())]);
    }

    public function secret(Request $request, WebhookSubscription $webhook): JsonResponse
    {
        $given = $request->validate(['secret' => ['nullable', 'string', 'min:16', 'max:500']])['secret'] ?? null;
        $webhook->update(['secret' => $secret = $given ?: self::newSecret()]);

        return response()->json(['data' => $this->present($webhook), 'plain_secret' => $given ? null : $secret])->header('Cache-Control', 'no-store');
    }

    public function toggle(Request $request, WebhookSubscription $webhook): JsonResponse
    {
        $webhook->update(['is_active' => $request->validate(['is_active' => ['required', 'boolean']])['is_active']]);
        IntegrationEvents::forget();

        return response()->json(['data' => $this->present($webhook)]);
    }

    public function destroy(WebhookSubscription $webhook): JsonResponse
    {
        $webhook->delete();
        IntegrationEvents::forget();

        return response()->json(null, 204);
    }

    /** A real, signed event of type webhook.test. */
    public function test(WebhookSubscription $webhook, Webhooks $webhooks): JsonResponse
    {
        if ($webhook->direction !== 'OUT' || ! $webhook->is_active || ! $webhook->integration->active()) {
            throw ValidationException::withMessages(['webhook' => 'Aktifkan webhook dan integrasinya dulu.']);
        }
        $event = IntegrationEvent::create(['uuid' => (string) Str::uuid(), 'type' => 'webhook.test', 'payload' => ['message' => 'Test from '.config('integration.instance')], 'occurred_at' => now(), 'dispatched_at' => now()]);
        $d = WebhookDelivery::create(['subscription_id' => $webhook->id, 'event_id' => $event->id, 'status' => 'PENDING', 'next_attempt_at' => now()]);
        $d = $webhooks->deliver($d->id);
        if ($d->status === 'PENDING') { // a test is not tried again later
            $d->update(['status' => 'FAILED', 'next_attempt_at' => null]);
        }

        return response()->json(['data' => $this->delivery($d->load('event'))]);
    }

    public function deliveries(Request $request, WebhookSubscription $webhook): JsonResponse
    {
        $q = $webhook->direction === 'OUT' ? $webhook->deliveries()->with('event') : $webhook->receipts();
        $page = $q->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))->orderByDesc('id')->paginate(20);

        return response()->json(['data' => collect($page->items())->map(fn ($d) => $webhook->direction === 'OUT' ? $this->delivery($d) : [
            'id' => $d->id, 'event_id' => $d->external_event_id, 'status' => $d->status, 'error' => $d->error, 'payload' => $d->payload, 'created_at' => $d->created_at?->toIso8601String(),
        ]), 'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function retry(WebhookDelivery $delivery, Webhooks $webhooks): JsonResponse
    {
        return response()->json(['data' => $this->delivery(self::again($delivery, $webhooks)->load('event'))]);
    }

    public static function again(WebhookDelivery $d, Webhooks $webhooks): WebhookDelivery
    {
        if (! WebhookDelivery::whereKey($d->id)->whereIn('status', ['FAILED', 'PENDING'])->update(['status' => 'PENDING', 'next_attempt_at' => now()])) {
            throw ValidationException::withMessages(['delivery' => 'Event ini sudah terkirim atau sedang dikirim.']);
        }

        return $webhooks->deliver($d->id);
    }

    private static function newSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(24));
    }

    private function validated(Request $request, Integration $i, string $direction): array
    {
        $path = fn ($a, $v, $fail) => JsonPath::valid((string) $v) ? null : $fail("\"{$v}\" bukan JSON path.");
        if ($direction === 'OUT') {
            $data = $request->validate([
                'name' => ['required', 'string', 'max:120'], 'events' => ['required', 'array', 'min:1'], 'events.*' => ['string', 'distinct', Rule::in(array_keys(ApiCatalog::EVENTS))],
                'url' => ['required', 'string', 'max:500', fn ($a, $v, $fail) => UrlGuard::check((string) $v, 'url')],
            ]);
            $missing = array_filter($data['events'], fn ($e) => ! $i->hasScope(ApiCatalog::EVENTS[$e][1]));
            if ($missing) {
                throw ValidationException::withMessages(['events' => 'Integrasi ini belum punya izin untuk: '.implode(', ', array_map(fn ($e) => "{$e} (".ApiCatalog::EVENTS[$e][1].')', $missing)).'.']);
            }

            return $data;
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'mapping_id' => ['nullable', 'integer', Rule::exists('integration_mappings', 'id')->where('integration_id', $i->id)->where('direction', 'IN')],
            'options' => ['nullable', 'array:scheme,signature_header,event_id_path,required_fields,records_path,conflict_rule,sync_id'],
            'options.scheme' => ['nullable', Rule::in(array_keys(Webhooks::SCHEMES))], 'options.signature_header' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,80}$/'],
            'options.event_id_path' => ['nullable', 'string', 'max:200', $path], 'options.records_path' => ['nullable', 'string', 'max:200', $path],
            'options.required_fields' => ['nullable', 'array', 'max:30'], 'options.required_fields.*' => ['string', 'max:200', $path],
            'options.conflict_rule' => ['nullable', Rule::in(['EXTERNAL_WINS', 'STOCKWISE_WINS'])],
            'options.sync_id' => ['nullable', 'integer', Rule::exists('integration_syncs', 'id')->where('integration_id', $i->id)],
        ]);

        return ['name' => $data['name'], 'mapping_id' => $data['mapping_id'] ?? null, 'options' => array_filter($data['options'] ?? [], fn ($v) => $v !== null && $v !== '' && $v !== [])];
    }

    private function present(WebhookSubscription $w): array
    {
        return $w->only('id', 'integration_id', 'direction', 'name', 'events', 'mapping_id', 'is_active') + [
            'integration' => $w->integration->name, 'integration_status' => $w->integration->status, 'options' => (object) ($w->options ?? []),
            'url' => $w->direction === 'OUT' ? $w->url : rtrim((string) (config('stockwise.share_url') ?: config('app.url')), '/')."/api/v1/webhooks/{$w->uuid}",
            'done' => (int) ($w->direction === 'OUT' ? $w->delivered : $w->processed), 'waiting' => (int) $w->waiting, 'failed' => (int) ($w->direction === 'OUT' ? $w->undelivered : $w->refused),
        ];
    }

    private function delivery(WebhookDelivery $d): array
    {
        return $d->only('id', 'status', 'attempts', 'response_status', 'error') + ['event_id' => $d->event->uuid, 'type' => $d->event->type, 'subject' => $d->event->subject, 'payload' => $d->event->payload,
            'next_attempt_at' => $d->next_attempt_at?->toIso8601String(), 'delivered_at' => $d->delivered_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String()];
    }
}
