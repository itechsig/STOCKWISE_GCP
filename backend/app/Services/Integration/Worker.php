<?php

namespace App\Services\Integration;

use App\Models\Integration\IntegrationSync;
use App\Models\Integration\IntegrationSyncRun;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The background work of the integrations: webhooks, due and unfinished synchronizations, cleaning up. The tables
 * are its queue, so it needs nothing but being started every minute (`php artisan stockwise:integrations`), by
 * whatever starts things on that server.
 */
class Worker
{
    private const HEARTBEAT = 'integration:worker:seen';

    public function __construct(private Webhooks $webhooks, private SyncEngine $engine) {}

    /** @return array<string, int>|null what was done, null when another worker is at it */
    public function run(int $seconds = 50): ?array
    {
        if (! Integrations::ready()) {
            return null;
        }
        $lock = Cache::lock('integration:worker', $seconds + 120);
        if (! $lock->get()) {
            return null;
        }
        $until = microtime(true) + $seconds;
        $done = ['events' => 0, 'deliveries' => 0, 'syncs' => 0];
        try {
            Cache::forever(self::HEARTBEAT, now()->timestamp);
            $done['events'] = $this->webhooks->fanOut();
            // half of the time at most for webhooks, so a slow receiver does not hold up the synchronizations
            $done['deliveries'] = $this->webhooks->deliverDue(200, microtime(true) + $seconds / 2);
            $done['syncs'] = $this->syncs($until);
            $this->clean();
        } finally {
            $lock->release();
        }

        return $done;
    }

    private function syncs(float $until): int
    {
        $due = IntegrationSync::with('integration', 'mapping')->where('is_active', true)->whereNotNull('next_run_at')->where('next_run_at', '<=', now())
            ->whereHas('integration', fn ($q) => $q->where('status', 'ACTIVE'))->orderBy('next_run_at')->get();
        foreach ($due as $sync) {
            try {
                $this->engine->start($sync, $sync->events && ! $sync->every_minutes ? 'EVENT' : 'SCHEDULE');
            } catch (ValidationException) {
                $sync->update(['next_run_at' => $sync->every_minutes ? now()->addMinutes($sync->every_minutes) : null]);
            }
        }
        $n = 0;
        foreach (IntegrationSyncRun::with('sync')->where('status', 'RUNNING')->orderBy('updated_at')->get() as $run) {
            $left = (int) ($until - microtime(true));
            if ($left < 1) {
                break;
            }
            $this->engine->work($run, min($left, (int) config('integration.sync_seconds')));
            $n++;
        }

        return $n;
    }

    /** Old logs, answered idempotency keys and delivered events; the daily usage stays. */
    private function clean(): void
    {
        if (! Cache::add('integration:cleaned', 1, now()->addHours(6))) {
            return;
        }
        $old = now()->subDays(max(1, (int) config('integration.log_retention_days')));
        DB::table('api_logs')->where('created_at', '<', $old)->delete();
        DB::table('integration_sync_runs')->where('status', '!=', 'RUNNING')->where('started_at', '<', $old)->delete();
        DB::table('api_idempotency_keys')->where('expires_at', '<', now())->delete();
        // an event still on its way stays
        DB::table('integration_events')->where('occurred_at', '<', $old)->whereNotNull('dispatched_at')
            ->whereNotExists(fn ($q) => $q->from('webhook_deliveries')->whereColumn('event_id', 'integration_events.id')->whereIn('status', ['PENDING', 'SENDING']))->delete();
        // receipts stay longer: they are what recognizes an event sent again
        DB::table('webhook_receipts')->where('created_at', '<', now()->subDays(max(90, (int) config('integration.log_retention_days'))))->delete();
    }

    public static function lastSeen(): ?int
    {
        return Cache::get(self::HEARTBEAT);
    }
}
