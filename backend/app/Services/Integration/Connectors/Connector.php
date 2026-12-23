<?php

namespace App\Services\Integration\Connectors;

use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationEndpoint;

/**
 * The contract of a kind of system. The generic one is RestConnector (REST / JSON). A new kind (SOAP, SAP, Odoo …)
 * is one class with this interface, added to ConnectorRegistry::CONNECTORS; mapping, synchronization, webhooks,
 * logs and screens need no change. A connector sends through OutboundClient, which guards every address and logs.
 */
interface Connector
{
    /** the name administrators pick it by */
    public static function label(): string;

    /** Sends one request; `$vars` fills the {{placeholders}} of the endpoint, `$body` replaces its body. */
    public function send(Integration $integration, IntegrationEndpoint $endpoint, array $vars = [], ?array $body = null, string $kind = 'API', ?string $idempotencyKey = null): OutboundResult;

    /**
     * One page of records.
     *
     * @return array{records: list<array>, next: ?string, result: OutboundResult} next = the cursor of the next page, null at the end
     */
    public function fetchPage(Integration $integration, IntegrationEndpoint $endpoint, int $page, ?string $cursor, int $size, ?string $since): array;

    /** Is the system reachable and are the credentials good? */
    public function testConnection(Integration $integration): OutboundResult;
}
