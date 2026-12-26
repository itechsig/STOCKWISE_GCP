<?php

namespace App\Http\Middleware;

use App\Models\Integration\ApiKey;
use App\Models\Integration\Integration;
use App\Services\Integration\ApiCatalog;
use App\Services\Integration\ApiKeys;
use App\Services\Integration\ApiLogger;
use App\Services\Integration\Integrations;
use App\Services\Integration\Redactor;
use App\Services\Integration\UrlGuard;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The one door of /api/v1 (docs/api-integration-plan.md §6): HTTPS → key → IP → endpoint on → right → rate limit
 * → idempotency, and every request ends in the API log. `integration.api:<endpoint of ApiCatalog>`; a user's own
 * login token opens nothing here, and a key opens nothing outside /api/v1.
 */
class IntegrationGateway
{
    public function __construct(private ApiKeys $keys) {}

    public function handle(Request $request, Closure $next, string $endpoint = ''): Response
    {
        if (! Integrations::ready()) {
            return $this->error(503, 'not_ready', 'The API is not available on this server yet.', (string) Str::uuid());
        }
        $started = microtime(true);
        $id = (string) Str::uuid();
        $request->attributes->set('integration_request_id', $id);
        $error = null;
        try {
            $response = $this->pass($request, $next, $endpoint, $id);
            // Laravel answers an exception of the controller itself; the outside world gets our own safe error
            if (($e = $response->exception ?? null) instanceof \Throwable) {
                [$response, $error] = $this->failure($e, $id);
            }
        } catch (\Throwable $e) {
            [$response, $error] = $this->failure($e, $id);
        }
        $response->headers->set('X-Request-Id', $id);
        // header values are plain text on one line
        $response->headers->set('X-Stockwise-Instance', preg_replace('/[^\x20-\x7e]/', '', (string) config('integration.instance')) ?: 'STOCKWISE');
        $response->headers->set('Cache-Control', 'no-store');
        $this->log($request, $response, $endpoint, $id, $started, $error);

        return $response;
    }

    private function pass(Request $request, Closure $next, string $endpoint, string $id): Response
    {
        if (config('integration.require_https') && ! $request->isSecure() && ! UrlGuard::isInternal($request->ip())) {
            return $this->error(403, 'https_required', 'Use HTTPS.', $id);
        }
        // guessing keys: few wrong ones per address
        $guess = 'integration:badkey:'.$request->ip();
        if (RateLimiter::tooManyAttempts($guess, 20)) {
            return $this->tooMany(RateLimiter::availableIn($guess), $id);
        }
        $key = $this->keys->find((string) ($request->bearerToken() ?: $request->header('X-Api-Key', '')));
        $integration = $key?->integration;
        if (! $key || ! $integration) {
            RateLimiter::hit($guess, 60);

            return $this->error(401, 'invalid_key', 'The API key is missing or not valid.', $id);
        }
        $request->attributes->set('integration', $integration);
        if ($key->state() !== 'ACTIVE') {
            return $this->error(401, $key->state() === 'EXPIRED' ? 'key_expired' : 'key_revoked', 'This API key is no longer valid.', $id);
        }
        if (! $integration->active()) {
            return $this->error(403, 'integration_inactive', 'This integration is not active.', $id);
        }
        if (! self::ipAllowed($integration, (string) $request->ip())) {
            return $this->error(403, 'ip_not_allowed', 'Calls from this address are not allowed.', $id);
        }
        $this->touch($key, $request);

        $spec = ApiCatalog::endpoints()[$endpoint] ?? null;
        $setting = $endpoint !== '' ? DB::table('api_endpoint_settings')->where('endpoint', $endpoint)->first() : null;
        if ($setting && ! $setting->is_enabled) {
            return $this->error(404, 'endpoint_disabled', 'This endpoint is switched off.', $id);
        }
        if ($spec && ! $integration->hasScope($spec['scope'])) {
            return $this->error(403, 'missing_scope', "This integration does not have the right {$spec['scope']}.", $id);
        }
        if (! mb_check_encoding(rawurldecode($request->getRequestUri()), 'UTF-8')) {
            return $this->error(400, 'invalid_encoding', 'The address must be UTF-8.', $id);
        }
        // the smallest of the endpoint's own limit and the integration's
        $limits = array_filter([(int) ($setting->rate_limit ?? 0), (int) ($integration->settings['rate_limit'] ?? 0)]);
        $limit = $limits ? min($limits) : max(1, (int) config('integration.default_rate_limit'));
        $bucket = "integration:{$integration->id}:{$endpoint}";
        if (RateLimiter::tooManyAttempts($bucket, $limit)) {
            return $this->tooMany(RateLimiter::availableIn($bucket), $id, $limit);
        }
        RateLimiter::hit($bucket, 60);

        // documents made through the API belong to the integration's own (never signing in) user
        if ($user = $integration->serviceUser) {
            Auth::guard('web')->setUser($user);
            $request->setUserResolver(fn () => $user);
        }
        $response = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            ? $this->once($request, $next, $integration, $id)
            : $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) RateLimiter::remaining($bucket, $limit));

        return $response;
    }

    /** A write runs once per Idempotency-Key: the same request again gets the first answer. */
    private function once(Request $request, Closure $next, Integration $integration, string $id): Response
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key === '' || strlen($key) > 120) {
            return $this->error(400, 'idempotency_key_required', 'Send an Idempotency-Key header (1 to 120 characters, one per new document).', $id);
        }
        $row = ['integration_id' => $integration->id, 'idempotency_key' => $key];
        $hash = hash('sha256', $request->method().' '.$request->path()."\n".$request->getContent());
        $table = fn () => DB::table('api_idempotency_keys')->where($row);
        // expired, or left behind by a request that died on the way
        $table()->where(fn ($q) => $q->where('expires_at', '<', now())->orWhere(fn ($x) => $x->whereNull('response_status')->where('created_at', '<', now()->subMinutes(5))))->delete();
        $mine = DB::table('api_idempotency_keys')->insertOrIgnore($row + ['request_hash' => $hash, 'created_at' => now(), 'expires_at' => now()->addHours((int) config('integration.idempotency_hours'))]);
        if (! $mine) {
            $old = $table()->first();
            if ($old && $old->request_hash !== $hash) {
                return $this->error(409, 'idempotency_key_reused', 'This Idempotency-Key was used for another request.', $id);
            }
            if (! $old || $old->response_status === null) {
                return $this->error(409, 'request_in_progress', 'The same request is still being processed.', $id);
            }

            return new JsonResponse($old->response_body, (int) $old->response_status, ['Idempotent-Replayed' => 'true'], 0, true);
        }
        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $table()->delete();
            throw $e;
        }
        // only a made document is final; after a refusal the caller may correct the request and send it again
        $response->isSuccessful()
            ? $table()->update(['response_status' => $response->getStatusCode(), 'response_body' => $response->getContent()])
            : $table()->delete();

        return $response;
    }

    public static function ipAllowed(Integration $integration, string $ip): bool
    {
        $allow = [];
        foreach ($integration->ipRules as $rule) {
            if ($rule->action === 'DENY' && IpUtils::checkIp($ip, $rule->cidr)) {
                return false;
            }
            if ($rule->action === 'ALLOW') {
                $allow[] = $rule->cidr;
            }
        }

        return $allow === [] || IpUtils::checkIp($ip, $allow);
    }

    private function touch(ApiKey $key, Request $request): void
    {
        // once a minute is enough to see whether a key is used
        if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute())) {
            ApiKey::whereKey($key->id)->toBase()->update(['last_used_at' => now(), 'last_used_ip' => $request->ip()]);
        }
    }

    /** @return array{0: Response, 1: string} the answer and what the log keeps */
    private function failure(\Throwable $e, string $id): array
    {
        if ($e instanceof ValidationException) {
            return [$this->error(422, 'validation_failed', 'The data is not valid.', $id, ['errors' => $e->errors()]), implode(' ', array_merge(...array_values($e->errors())))];
        }
        if ($e instanceof ModelNotFoundException) {
            return [$this->error(404, 'not_found', 'Not found.', $id), 'Not found.'];
        }
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
            return [$this->error($e->getStatusCode(), $e->getStatusCode() === 404 ? 'not_found' : 'refused', $e->getMessage() ?: 'Refused.', $id), $e->getMessage()];
        }
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 503) {
            return [$this->error(503, 'not_ready', $e->getMessage() ?: 'Not available on this server yet.', $id), $e->getMessage()];
        }
        report($e);

        // the details stay in the server's log, found by the request id
        return [$this->error(500, 'server_error', 'Something went wrong on our side. Mention the request id when you contact us.', $id), class_basename($e)];
    }

    private function error(int $status, string $code, string $message, string $id, array $more = []): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => $code, 'message' => $message, 'request_id' => $id] + $more], $status);
    }

    private function tooMany(int $seconds, string $id, ?int $limit = null): JsonResponse
    {
        $r = $this->error(429, 'too_many_requests', "Too many requests. Try again in {$seconds} seconds.", $id);
        $r->headers->set('Retry-After', (string) $seconds);
        if ($limit) {
            $r->headers->set('X-RateLimit-Limit', (string) $limit);
            $r->headers->set('X-RateLimit-Remaining', '0');
        }

        return $r;
    }

    private function log(Request $request, Response $response, string $endpoint, string $id, float $started, ?string $error): void
    {
        $status = $response->getStatusCode();
        $body = (string) $response->getContent();
        $failed = $status >= 400;
        ApiLogger::write([
            'request_id' => $id, 'integration_id' => $request->attributes->get('integration')?->id, 'direction' => 'IN',
            'kind' => $endpoint === 'webhook' ? 'WEBHOOK' : 'API', 'method' => $request->method(), 'endpoint' => $endpoint ?: null,
            'path' => $request->getRequestUri(), 'status' => $status, 'ok' => ! $failed, 'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'ip' => $request->ip(), 'request_size' => strlen($request->getContent()), 'response_size' => strlen($body),
            'error' => $failed ? ($error ?: Redactor::text((string) (json_decode($body, true)['error']['message'] ?? "HTTP {$status}"))) : null,
            'request_body' => $request->getContent(),
            // what was read is not copied into the log, only refusals and made documents
            'response_body' => $failed || $request->method() !== 'GET' ? $body : null,
        ]);
    }
}
