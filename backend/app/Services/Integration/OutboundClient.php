<?php

namespace App\Services\Integration;

use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationCredential;
use App\Services\Integration\Connectors\OutboundResult;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Every request STOCKWISE sends to another system: address checked and pinned (UrlGuard), credentials added here and
 * nowhere else, no redirects, a time and size limit, retries for what is safe to repeat, one line in the API log.
 */
class OutboundClient
{
    /**
     * @param  array{headers?:array, query?:array, body?:array|string|null, timeout?:int, retries?:int, kind?:string, endpoint?:string,
     *               endpoint_id?:int, delivery_id?:int, auth?:bool, repeatable?:bool}  $o
     */
    public function request(Integration $integration, string $method, string $url, array $o = []): OutboundResult
    {
        $method = strtoupper($method);
        $settings = $integration->settings ?? [];
        $id = (string) Str::uuid();
        $started = microtime(true);
        $credential = ($o['auth'] ?? true) ? $integration->credential : null;
        $secrets = self::secretValues($credential);
        $tries = 0;
        // a POST is repeated only when the receiver can tell the repeat (webhook event id, idempotency key)
        $max = in_array($method, ['GET', 'PUT', 'DELETE', 'HEAD'], true) || ! empty($o['repeatable']) ? min(5, max(0, (int) ($o['retries'] ?? 0))) : 0;
        $refreshed = false;
        while (true) {
            [$response, $error, $temporary] = $this->once($integration, $credential, $method, $url, $o, $settings, $id);
            // an OAuth token the other side withdrew early: ask for a new one, once
            if ($response?->status() === 401 && $credential?->auth_type === 'OAUTH2' && ! $refreshed) {
                Cache::forget(self::tokenKey($credential));
                $refreshed = true;

                continue;
            }
            if ($error === null || ! $temporary || $tries >= $max) {
                break;
            }
            $tries++;
            $wait = $response ? (int) $response->header('Retry-After') : 0;
            Sleep::for(min(10, max($wait, 2 ** ($tries - 1))))->seconds();
        }
        $body = $response?->body();
        $mask = fn (?string $s) => $s === null ? null : ($secrets ? str_replace($secrets, Redactor::MASK, $s) : $s);
        $ms = (int) round((microtime(true) - $started) * 1000);
        $sent = $o['body'] ?? null;
        $sent = is_array($sent) ? (string) json_encode($sent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $sent;
        ApiLogger::write([
            'request_id' => $id, 'integration_id' => $integration->id, 'direction' => 'OUT', 'kind' => $o['kind'] ?? 'API', 'method' => $method,
            'endpoint' => mb_substr($o['endpoint'] ?? 'request', 0, 60), 'endpoint_id' => $o['endpoint_id'] ?? null, 'delivery_id' => $o['delivery_id'] ?? null,
            'path' => $mask($url.(! empty($o['query']) ? (str_contains($url, '?') ? '&' : '?').http_build_query($o['query']) : '')),
            'status' => $response?->status(), 'ok' => $error === null, 'duration_ms' => $ms, 'request_size' => strlen($sent), 'response_size' => strlen((string) $body),
            'retry_count' => $tries, 'error' => $mask($error), 'request_body' => $mask($sent), 'response_body' => $mask($body),
        ]);

        return new OutboundResult($error === null, $response?->status(), $mask($body), $mask($error), $ms, $tries, $id, $temporary);
    }

    /** @return array{0:?Response, 1:?string, 2:bool} answer, error, worth another try */
    private function once(Integration $integration, ?IntegrationCredential $credential, string $method, string $url, array $o, array $settings, string $id): array
    {
        try {
            $to = UrlGuard::check($url);
            [$headers, $query] = $this->authentication($integration, $credential);
            $headers = $headers + ($o['headers'] ?? []) + ['Accept' => 'application/json', 'X-Request-Id' => $id];
            $response = $this->send($to, $method, $headers, ($o['query'] ?? []) + $query, $o['body'] ?? null, (int) ($o['timeout'] ?? $settings['timeout'] ?? 15), (bool) ($settings['verify_ssl'] ?? true));
        } catch (ValidationException $e) {
            return [null, implode(' ', array_merge(...array_values($e->errors()))), false];
        } catch (ConnectionException|ConnectException|\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'progress callback')) {
                return [null, 'The answer is larger than '.round(config('integration.max_response_bytes') / 1048576).' MB.', false];
            }

            // cURL's text names the full URL, which may carry a key
            return [null, trim(preg_replace(['/ for https?:\/\/\S+/', '/ \(see https?:\S+\)/'], '', $e->getMessage()) ?? 'No connection.'), true];
        }
        $s = $response->status();
        if ($s >= 200 && $s < 300) {
            return [$response, null, false];
        }

        return [$response, $s >= 300 && $s < 400 ? "HTTP {$s}: a redirect is not followed. Enter the final address." : "HTTP {$s}", in_array($s, [408, 425, 429], true) || $s >= 500];
    }

    /** @param  array{url:string, host:string, port:int, ip:string, internal:bool}  $to */
    private function send(array $to, string $method, array $headers, array $query, array|string|null $body, int $timeout, bool $verify): Response
    {
        $max = (int) config('integration.max_response_bytes');
        $options = [
            'allow_redirects' => false, 'http_errors' => false, 'proxy' => '',
            // switching the certificate check off is only for a system inside the listed internal networks
            'verify' => $verify || ! $to['internal'] ? (config('stockwise.ca_bundle') ?: true) : false,
            'progress' => fn ($total, $done) => $total > $max || $done > $max ? 1 : 0,
        ];
        if (! filter_var($to['host'], FILTER_VALIDATE_IP)) {
            $ip = str_contains($to['ip'], ':') ? "[{$to['ip']}]" : $to['ip'];
            $options['curl'] = [CURLOPT_RESOLVE => ["{$to['host']}:{$to['port']}:{$ip}"]];
        }
        if ($query) {
            // the address may already have its own query
            parse_str((string) parse_url($to['url'], PHP_URL_QUERY), $own);
            $options['query'] = $query + $own;
        }
        if ($body !== null && $method !== 'GET') {
            $options['body'] = is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) : $body;
            $headers += ['Content-Type' => 'application/json'];
        }
        $timeout = min(60, max(1, $timeout));

        return Http::withHeaders($headers)->withUserAgent('integration-client/1.0')->connectTimeout(min(5, $timeout))->timeout($timeout)->send($method, $to['url'], $options);
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} headers, query */
    private function authentication(Integration $integration, ?IntegrationCredential $c): array
    {
        $s = $c?->secret ?? [];

        return match ($c?->auth_type) {
            'API_KEY' => ($s['in'] ?? 'header') === 'query' ? [[], [$s['name'] => $s['value']]] : [[$s['name'] => $s['value']], []],
            'BEARER' => [['Authorization' => 'Bearer '.$s['token']], []],
            'BASIC' => [['Authorization' => 'Basic '.base64_encode($s['username'].':'.$s['password'])], []],
            'CUSTOM' => [(array) ($s['headers'] ?? []), []],
            'OAUTH2' => [['Authorization' => 'Bearer '.$this->token($integration, $c)], []],
            default => [[], []],
        };
    }

    /** OAuth 2.0 client credentials; the token is kept (encrypted) until shortly before it ends. */
    private function token(Integration $integration, IntegrationCredential $c): string
    {
        if ($kept = Cache::get(self::tokenKey($c))) {
            return Crypt::decryptString($kept);
        }
        $s = $c->secret;
        $started = microtime(true);
        $form = ['grant_type' => 'client_credentials'] + (filled($s['scope'] ?? null) ? ['scope' => $s['scope']] : []);
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'];
        if (($s['client_auth'] ?? 'body') === 'basic') {
            $headers['Authorization'] = 'Basic '.base64_encode(rawurlencode($s['client_id']).':'.rawurlencode($s['client_secret']));
        } else {
            $form += ['client_id' => $s['client_id'], 'client_secret' => $s['client_secret']];
        }
        $response = $this->send(UrlGuard::check($s['token_url'], 'token_url'), 'POST', $headers, [], http_build_query($form), 15, (bool) ($integration->settings['verify_ssl'] ?? true));
        $token = $response->json('access_token');
        $ok = $response->successful() && is_string($token) && $token !== '';
        ApiLogger::write(['integration_id' => $integration->id, 'direction' => 'OUT', 'kind' => 'TOKEN', 'method' => 'POST', 'endpoint' => 'oauth token', 'path' => $s['token_url'],
            'status' => $response->status(), 'ok' => $ok, 'duration_ms' => (int) round((microtime(true) - $started) * 1000), 'error' => $ok ? null : "No access token (HTTP {$response->status()})"]);
        if (! $ok) {
            throw ValidationException::withMessages(['credentials' => "OAuth 2.0: no access token (HTTP {$response->status()}). Check the token URL, client id and secret."]);
        }
        $seconds = max(30, (int) ($response->json('expires_in') ?: 300) - 60);
        Cache::put(self::tokenKey($c), Crypt::encryptString($token), $seconds);

        return $token;
    }

    private static function tokenKey(IntegrationCredential $c): string
    {
        return "integration:oauth:{$c->id}";
    }

    /** @return list<string> what must never show up in a log or a preview, should the other side echo it */
    private static function secretValues(?IntegrationCredential $c): array
    {
        $out = $c?->auth_type === 'BASIC' ? [base64_encode($c->secret['username'].':'.$c->secret['password'])] : [];
        foreach ($c?->secret ?? [] as $k => $v) {
            if (in_array($k, ['in', 'name', 'username', 'token_url', 'scope', 'client_auth', 'client_id'], true)) {
                continue;
            }
            foreach ((array) $v as $x) {
                if (is_string($x) && strlen($x) >= 6) {
                    $out[] = $x;
                }
            }
        }

        return $out;
    }
}
