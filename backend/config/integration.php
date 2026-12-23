<?php

/*
| API & Integration Management (docs/api-integration-plan.md). The code is the same wherever STOCKWISE runs
| (office network, Cloud Run, another server); only these values differ per server.
*/
$list = fn (string $key) => array_values(array_filter(array_map('trim', explode(',', (string) env($key, '')))));

return [
    // the name of this installation, in every API answer (header X-Stockwise-Instance), event and in the documentation
    'instance' => env('INTEGRATION_INSTANCE', env('APP_NAME', 'STOCKWISE')),

    // Internal networks this server may talk to (CIDR or IP, comma separated), e.g. 10.10.20.0/24 at the office.
    // Empty = internet only. Loopback and cloud metadata addresses stay refused whatever is written here.
    'internal_networks' => $list('INTEGRATION_INTERNAL_NETWORKS'),

    // HTTPS is required both ways; plain HTTP passes only from / to an address in internal_networks
    'require_https' => (bool) env('INTEGRATION_REQUIRE_HTTPS', true),

    'default_rate_limit' => (int) env('INTEGRATION_RATE_LIMIT', 120), // requests per minute per integration and endpoint
    'max_response_bytes' => 5 * 1024 * 1024,
    'log_body_bytes' => 8 * 1024,
    'log_retention_days' => (int) env('INTEGRATION_LOG_DAYS', 30),
    'idempotency_hours' => 48,
    'webhook_tolerance_seconds' => 300,
    // minutes between the attempts of one webhook delivery; after the last one it is FAILED (retried by hand)
    'webhook_backoff' => [1, 5, 30, 120, 720],
    'sync_seconds' => 25,   // one run works this long, the worker goes on with the rest
];
