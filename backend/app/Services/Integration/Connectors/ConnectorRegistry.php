<?php

namespace App\Services\Integration\Connectors;

use App\Models\Integration\Integration;
use RuntimeException;

final class ConnectorRegistry
{
    /** @var array<string, class-string<Connector>> */
    public const CONNECTORS = [
        'rest' => RestConnector::class,
    ];

    public static function for(Integration $integration): Connector
    {
        $class = self::CONNECTORS[$integration->connector] ?? throw new RuntimeException("Unknown connector {$integration->connector}.");

        return app($class);
    }
}
