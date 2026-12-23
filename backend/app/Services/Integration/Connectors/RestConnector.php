<?php

namespace App\Services\Integration\Connectors;

use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationEndpoint;
use App\Services\Integration\JsonPath;
use App\Services\Integration\OutboundClient;

/** REST with JSON: the generic connector. */
class RestConnector implements Connector
{
    public function __construct(private OutboundClient $client) {}

    public static function label(): string
    {
        return 'REST / JSON';
    }

    public function send(Integration $integration, IntegrationEndpoint $endpoint, array $vars = [], ?array $body = null, string $kind = 'API', ?string $idempotencyKey = null): OutboundResult
    {
        $o = $endpoint->options ?? [];
        $path = preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', fn ($m) => rawurlencode((string) (JsonPath::get($vars, $m[1]) ?? '')), $endpoint->path);

        return $this->client->request($integration, $endpoint->method, self::url($integration, $path), [
            'headers' => ($idempotencyKey ? ['Idempotency-Key' => $idempotencyKey] : []) + self::fill($endpoint->headers ?? [], $vars),
            'query' => array_filter(self::fill($endpoint->query ?? [], $vars), fn ($v) => $v !== null && $v !== ''),
            'body' => $body ?? (($endpoint->body ?? []) === [] ? null : self::fill($endpoint->body, $vars)),
            'timeout' => $o['timeout'] ?? null, 'retries' => $o['retries'] ?? 0, 'repeatable' => $idempotencyKey !== null,
            'kind' => $kind, 'endpoint' => $endpoint->name, 'endpoint_id' => $endpoint->id,
        ]);
    }

    public function fetchPage(Integration $integration, IntegrationEndpoint $endpoint, int $page, ?string $cursor, int $size, ?string $since): array
    {
        $o = $endpoint->options ?? [];
        $pg = $o['pagination'] ?? ['type' => 'NONE'];
        $type = $pg['type'] ?? 'NONE';
        $e = $endpoint->replicate();
        $e->id = $endpoint->id;
        $query = $e->query ?? [];
        if ($type === 'PAGE') {
            $query[$pg['param'] ?? 'page'] = $page;
        } elseif ($type === 'OFFSET') {
            $query[$pg['param'] ?? 'offset'] = ($page - 1) * $size;
        } elseif ($type === 'CURSOR' && $cursor !== null) {
            $query[$pg['param'] ?? 'cursor'] = $cursor;
        }
        if ($type !== 'NONE' && filled($pg['size_param'] ?? null)) {
            $query[$pg['size_param']] = $size;
        }
        if ($since !== null && filled($o['since_param'] ?? null)) {
            $query[$o['since_param']] = $since;
        }
        $e->query = $query;
        $result = $this->send($integration, $e, ['page' => $page, 'since' => $since, 'size' => $size], null, 'SYNC');
        if (! $result->ok) {
            return ['records' => [], 'next' => null, 'result' => $result];
        }
        $json = $result->json();
        $records = filled($o['records_path'] ?? null) ? JsonPath::get($json, $o['records_path']) : $json;
        if (! is_array($records)) {
            return ['records' => [], 'next' => null, 'result' => new OutboundResult(false, $result->status, $result->body, 'No list of records'.(filled($o['records_path'] ?? null) ? " at \"{$o['records_path']}\"" : '').' in the answer.', $result->durationMs, 0, $result->requestId)];
        }
        if ($records !== [] && ! array_is_list($records)) {
            $records = [$records]; // a single record
        }
        $next = match (true) {
            $records === [] => null,
            $type === 'CURSOR' => ($c = JsonPath::get($json, $pg['next_path'] ?? '')) !== null && $c !== '' && (string) $c !== $cursor ? (string) $c : null,
            in_array($type, ['PAGE', 'OFFSET'], true) => filled($pg['size_param'] ?? null) && count($records) < $size ? null : (string) ($page + 1),
            default => null,
        };

        return ['records' => array_values(array_filter($records, 'is_array')), 'next' => $next, 'result' => $result];
    }

    public function testConnection(Integration $integration): OutboundResult
    {
        // a read endpoint proves the credentials too; without one the base address has to answer
        $endpoint = $integration->endpoints->first(fn ($e) => $e->method === 'GET' && ! str_contains($e->path, '{{'));

        return $endpoint ? $this->send($integration, $endpoint, ['page' => 1, 'size' => 1], null, 'TEST')
            : $this->client->request($integration, 'GET', (string) $integration->base_url, ['kind' => 'TEST', 'endpoint' => 'base url']);
    }

    /** Always below the integration's base URL: a path cannot send the credentials to another host. */
    public static function url(Integration $integration, string $path): string
    {
        return rtrim((string) $integration->base_url, '/').'/'.ltrim($path, '/');
    }

    private static function fill(array $template, array $vars): array
    {
        array_walk_recursive($template, function (&$v) use ($vars) {
            if (! is_string($v)) {
                return;
            }
            if (preg_match('/^\{\{\s*([\w.]+)\s*\}\}$/', $v, $m)) {
                $v = JsonPath::get($vars, $m[1]);

                return;
            }
            $v = preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', fn ($m) => (string) (JsonPath::get($vars, $m[1]) ?? ''), $v);
        });

        return $template;
    }
}
