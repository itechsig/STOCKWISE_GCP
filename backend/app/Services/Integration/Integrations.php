<?php

namespace App\Services\Integration;

use App\Support\SchemaCache;

/** Whether the module's tables exist here yet: its code is live as soon as it is saved, its migration only when approved. */
final class Integrations
{
    public static function ready(): bool
    {
        return SchemaCache::hasTable('api_usage_daily');
    }
}
