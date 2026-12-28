<?php

namespace App\Services\Integration;

use App\Models\Integration\IntegrationSync;
use App\Models\Integration\IntegrationSyncRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Fetches the deliveries from the DMS: the synchronizations whose mapping brings in "deliveries". The worker runs them
 * by their schedule; somebody looking at a Sales Order runs them too, so it is up to date without a worker.
 */
class DeliveryPull
{
    /** however many people look, the DMS is asked once in this many seconds */
    private const PAUSE = 25;

    public function __construct(private SyncEngine $engine) {}

    public function refresh(): void
    {
        $syncs = self::syncs()?->with('integration', 'mapping')->get();
        if (! $syncs?->isNotEmpty() || ! Cache::add('integration:deliveries:pulled', 1, self::PAUSE)) {
            return;
        }
        foreach ($syncs as $sync) {
            try {
                $this->engine->work($this->engine->start($sync, 'SCHEDULE'), 10);
            } catch (ValidationException) {
                // it cannot run as it is set up: the page of synchronizations says why
            }
        }
    }

    /** @return array{ok:bool, checked_at:?string}|null null = no connection to a DMS is set up */
    public static function state(): ?array
    {
        $ids = self::syncs()?->pluck('id');
        if (! $ids?->isNotEmpty()) {
            return null;
        }
        $runs = fn () => IntegrationSyncRun::whereIn('sync_id', $ids)->where('status', '!=', 'RUNNING')->orderByDesc('id');
        $read = $runs()->where('status', '!=', 'FAILED')->first();

        return ['ok' => $runs()->value('status') !== 'FAILED', 'checked_at' => $read?->finished_at?->toIso8601String()];
    }

    private static function syncs(): ?Builder
    {
        return Integrations::ready() ? IntegrationSync::where('is_active', true)->whereHas('mapping', fn ($q) => $q->where(['entity' => 'deliveries', 'direction' => 'IN']))
            ->whereHas('integration', fn ($q) => $q->where('status', 'ACTIVE')) : null;
    }
}
