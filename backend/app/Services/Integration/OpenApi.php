<?php

namespace App\Services\Integration;

/** The documentation of the published API (OpenAPI 3.1), made from ApiCatalog and DataReader: it cannot differ from the code. */
final class OpenApi
{
    private const EXAMPLES = [
        'string' => 'text', 'integer' => 1, 'decimal' => 12.5, 'boolean' => true, 'date' => '2026-12-23', 'datetime' => '2026-12-23T08:30:00+00:00',
        'code' => 'AUT.0001', 'item_code' => 'AUT.0001', 'number' => 'REQ/XII/26/001', 'name' => 'BOLT M10 X 50', 'item_name' => 'BOLT M10 X 50', 'description' => 'BOLT M10 X 50',
        'unit' => 'PCS', 'warehouse_code' => 'GUDANG 1', 'progress' => 'READY_FOR_PICKUP', 'photo' => '12-ready', 'kind' => 'BARANG', 'email' => 'info@example.com', 'line' => 1,
    ];

    /** @param  Access|null  $access  only what it opens; null = everything */
    public static function document(?Access $access = null): array
    {
        $access ??= new Access(null);
        $paths = $schemas = [];
        foreach (ApiCatalog::endpoints() as $id => $e) {
            if (! $access->can($e['scope'])) {
                continue;
            }
            $op = ['operationId' => str_replace('.', '_', $id), 'tags' => [$e['group']], 'summary' => $e['summary'], 'description' => "Needs the right `{$e['scope']}`.", 'parameters' => []];
            foreach ($e['params'] as $name => [$type, $what]) {
                $op['parameters'][] = ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $what, 'schema' => ['type' => $type]];
            }
            if (isset($e['one'])) {
                $op['parameters'][] = ['name' => $e['one'], 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'example' => self::EXAMPLES[$e['one']] ?? 'text'];
            }
            if ($e['entity']) {
                $schemas[$e['entity']] ??= self::entity($e['entity'], $access);
            }
            $ref = $e['entity'] ? ['$ref' => "#/components/schemas/{$e['entity']}"] : ['type' => 'object'];
            if (isset($e['body'])) {
                $op['parameters'][] = ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true, 'description' => 'A new value for each new document. The same value and body again gives the first answer, nothing is made twice.', 'schema' => ['type' => 'string', 'maxLength' => 120], 'example' => 'erp-order-4711'];
                $op['requestBody'] = ['required' => true, 'content' => ['application/json' => self::body($e['body'])]];
                $op['responses']['201'] = ['description' => 'Created', 'content' => ['application/json' => ['schema' => self::object(['data' => $ref])]]];
                $op['responses'] += self::errors(['400', '409', '422']);
            } elseif (isset($e['file'])) {
                $op['responses']['200'] = ['description' => 'The file', 'content' => [$e['file'] => ['schema' => ['type' => 'string', 'format' => 'binary']]]];
                $op['responses'] += self::errors(['404']);
            } elseif (isset($e['one'])) {
                $op['responses']['200'] = ['description' => 'The record', 'content' => ['application/json' => ['schema' => self::object(['data' => $ref])]]];
                $op['responses'] += self::errors(['404']);
            } else {
                $op['responses']['200'] = ['description' => 'A page of records', 'content' => ['application/json' => ['schema' => self::object(['data' => ['type' => 'array', 'items' => $ref], 'meta' => ['$ref' => '#/components/schemas/Meta']])]]];
                $op['responses'] += self::errors(['422']);
            }
            $op['responses'] += self::errors(['401', '403', '429', '500']);
            $paths[$e['path']][strtolower($e['method'])] = $op;
        }
        $paths['/ping']['get'] = ['operationId' => 'ping', 'tags' => ['General'], 'summary' => 'Is the key good, and what may it do', 'responses' => ['200' => ['description' => 'The key works']] + self::errors(['401', '403', '429'])];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => config('integration.instance').' API', 'version' => '1.0.0', 'description' => self::intro()],
            'servers' => [['url' => rtrim((string) (config('stockwise.share_url') ?: config('app.url')), '/').'/api/v1']],
            'security' => [['bearer' => []]],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'The API key (swk_…). The header X-Api-Key works as well.']],
                'schemas' => $schemas + [
                    'Meta' => self::object(['page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'], 'total' => ['type' => 'integer'], 'last_page' => ['type' => 'integer']]),
                    'Error' => self::object(['error' => self::object([
                        'code' => ['type' => 'string', 'examples' => ['missing_scope']], 'message' => ['type' => 'string'], 'request_id' => ['type' => 'string', 'format' => 'uuid'],
                        'errors' => ['type' => 'object', 'description' => 'Per field, with validation_failed'],
                    ])]),
                ],
            ],
            'webhooks' => self::webhooks($access),
        ];
    }

    private static function intro(): string
    {
        return <<<'MD'
Send the API key with every request: `Authorization: Bearer swk_…`. Requests need HTTPS.

**Pages.** Lists answer `data` and `meta`. Use `updated_since` to fetch only what changed.

**Creating.** POST needs an `Idempotency-Key`, so a repeated request never makes a second document. Documents follow the normal approval in STOCKWISE.

**Errors.** Every error has a `code`, a `message` and a `request_id`; mention the last one when you ask for help. 429 names the seconds to wait in `Retry-After`.

**Webhooks.** Events come as POST with `X-Stockwise-Signature: t=<unix time>,v1=<signature>`. The signature is the hex HMAC-SHA256 of `<t>.<raw body>` with the webhook's secret. Refuse an old `t`, answer with 2xx within 10 seconds, and use the event `id` to ignore a repeat.
MD;
    }

    private static function entity(string $entity, Access $access): array
    {
        $fields = DataReader::ENTITIES[$entity][2];
        foreach ($access->without($entity) as $path) {
            \Illuminate\Support\Arr::forget($fields, $path);
        }

        return self::fields($fields);
    }

    private static function fields(array $fields): array
    {
        $p = [];
        foreach ($fields as $name => $type) {
            $p[$name] = is_array($type) ? ['type' => 'array', 'items' => self::fields($type)] : self::type($type) + ['examples' => [self::EXAMPLES[$name] ?? self::EXAMPLES[$type]]];
        }

        return self::object($p);
    }

    private static function type(string $type): array
    {
        return match ($type) {
            'integer' => ['type' => 'integer'], 'decimal' => ['type' => ['number', 'null']], 'boolean' => ['type' => 'boolean'],
            'date' => ['type' => ['string', 'null'], 'format' => 'date'], 'datetime' => ['type' => ['string', 'null'], 'format' => 'date-time'],
            default => ['type' => ['string', 'null']],
        };
    }

    private static function body(array $spec): array
    {
        $p = $required = $example = [];
        foreach ($spec as $name => [$type, $must, $what, $sample]) {
            if ($type === 'items') {
                $p[$name] = ['type' => 'array', 'description' => $what, 'minItems' => 1, 'maxItems' => 50, 'items' => self::object([
                    'item_code' => ['type' => 'string', 'description' => 'Item code of STOCKWISE; without it give a description'], 'description' => ['type' => 'string'],
                    'qty' => ['type' => 'number', 'exclusiveMinimum' => 0], 'unit' => ['type' => 'string', 'description' => 'Default: the unit of the item'], 'note' => ['type' => 'string'],
                ], ['qty'])];
                $sample = [['item_code' => 'AUT.0001', 'qty' => 5]];
            } else {
                $p[$name] = ['type' => 'string', 'description' => $what] + ($type === 'date' ? ['format' => 'date'] : []);
            }
            $must && $required[] = $name;
            $example[$name] = $sample;
        }

        return ['schema' => self::object($p, $required), 'example' => $example];
    }

    private static function object(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties] + ($required ? ['required' => $required] : []);
    }

    private static function errors(array $codes): array
    {
        $what = ['400' => 'The Idempotency-Key is missing', '401' => 'The key is missing, wrong, expired or revoked', '403' => 'Right, address or integration not allowed', '404' => 'Not found',
            '409' => 'The Idempotency-Key was used for another request', '422' => 'The data is not valid', '429' => 'Too many requests', '500' => 'A fault on our side'];

        return array_combine($codes, array_map(fn ($c) => ['description' => $what[$c], 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]]], $codes));
    }

    private static function webhooks(Access $access): object
    {
        $out = [];
        foreach (ApiCatalog::EVENTS as $type => [$what, $scope]) {
            if ($access->can($scope)) {
                $out[$type]['post'] = ['tags' => ['Webhooks'], 'summary' => $what, 'requestBody' => ['content' => ['application/json' => ['schema' => self::object([
                    'id' => ['type' => 'string', 'format' => 'uuid'], 'type' => ['type' => 'string', 'const' => $type], 'occurred_at' => ['type' => 'string', 'format' => 'date-time'], 'instance' => ['type' => 'string'], 'data' => ['type' => 'object'],
                ])]]], 'responses' => ['200' => ['description' => 'Taken']]];
            }
        }

        return (object) $out;
    }
}
