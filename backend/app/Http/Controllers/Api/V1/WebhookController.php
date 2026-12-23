<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\IntegrationGateway;
use App\Models\Integration\WebhookSubscription;
use App\Services\Integration\ApiLogger;
use App\Services\Integration\Integrations;
use App\Services\Integration\JsonPath;
use App\Services\Integration\UrlGuard;
use App\Services\Integration\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** POST /api/v1/webhooks/{uuid}: events of other systems. The signature is the key; each event id is taken once. */
class WebhookController extends Controller
{
    private const MAX_BYTES = 1048576;

    public function __invoke(Request $request, string $uuid, Webhooks $webhooks): JsonResponse
    {
        $id = (string) Str::uuid();
        if (! Integrations::ready()) {
            return $this->answer(503, 'not_ready', 'The API is not available on this server yet.', $id);
        }
        $started = microtime(true);
        $s = Str::isUuid($uuid) ? WebhookSubscription::with('integration.ipRules', 'integration.serviceUser', 'mapping.fields')->where(['uuid' => $uuid, 'direction' => 'IN'])->first() : null;
        $body = $request->getContent();
        [$status, $code, $message] = $this->take($request, $s, $body, $webhooks);
        ApiLogger::write([
            'request_id' => $id, 'integration_id' => $s?->integration_id, 'direction' => 'IN', 'kind' => 'WEBHOOK', 'method' => 'POST', 'endpoint' => 'webhook',
            'path' => $request->getRequestUri(), 'status' => $status, 'ok' => $status < 400, 'duration_ms' => (int) round((microtime(true) - $started) * 1000), 'ip' => $request->ip(),
            'request_size' => strlen($body), 'response_size' => 0, 'error' => $status >= 400 ? $message : null, 'request_body' => $s && strlen($body) <= self::MAX_BYTES ? $body : null,
        ]);

        return $this->answer($status, $code, $message, $id);
    }

    /** @return array{0:int, 1:string, 2:string} */
    private function take(Request $request, ?WebhookSubscription $s, string $body, Webhooks $webhooks): array
    {
        if (config('integration.require_https') && ! $request->isSecure() && ! UrlGuard::isInternal($request->ip())) {
            return [403, 'https_required', 'Use HTTPS.'];
        }
        if (! $s || ! $s->is_active || ! $s->integration?->active()) {
            return [404, 'not_found', 'Not found.'];
        }
        if (! IntegrationGateway::ipAllowed($s->integration, (string) $request->ip())) {
            return [403, 'ip_not_allowed', 'Calls from this address are not allowed.'];
        }
        if (strlen($body) > self::MAX_BYTES) {
            return [413, 'too_large', 'The event is larger than 1 MB.'];
        }
        if ($why = $webhooks->refusal($s, $body, fn (string $h) => $request->headers->get($h))) {
            return [401, 'invalid_signature', $why];
        }
        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return [422, 'invalid_json', 'The body is not valid JSON.'];
        }
        $eventId = ($p = $s->options['event_id_path'] ?? '') ? JsonPath::get($payload, $p) : ($request->headers->get('X-Stockwise-Event-Id') ?? $payload['id'] ?? null);
        // no id of its own: the same content counts as the same event
        $eventId = is_scalar($eventId) && (string) $eventId !== '' ? (string) $eventId : hash('sha256', $body);
        $eventId = mb_strlen($eventId) > 190 ? hash('sha256', $eventId) : $eventId;
        if ($user = $s->integration->serviceUser) {
            Auth::guard('web')->setUser($user);
        }
        [$receipt, $before] = $webhooks->receive($s, $payload, $eventId);
        if ($before) {
            return [200, 'duplicate', 'This event was already taken.'];
        }

        return $receipt->status === 'FAILED' ? [422, 'not_processed', (string) $receipt->error] : [200, 'ok', 'Taken.'];
    }

    private function answer(int $status, string $code, string $message, string $id): JsonResponse
    {
        $body = $status >= 400 ? ['error' => ['code' => $code, 'message' => $message, 'request_id' => $id]] : ['data' => ['status' => $code, 'message' => $message, 'request_id' => $id]];

        return new JsonResponse($body, $status, ['X-Request-Id' => $id, 'Cache-Control' => 'no-store']);
    }
}
