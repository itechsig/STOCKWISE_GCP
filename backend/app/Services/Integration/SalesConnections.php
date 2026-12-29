<?php

namespace App\Services\Integration;

use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationSyncRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The systems the Sales Orders are shared with (the DMS and others), for who works on them: is there contact? It is read
 * from what really happened: an accepted call with their API key, or our last read of their deliveries.
 */
final class SalesConnections
{
    /** contact in the last hours counts as connected */
    private const HOURS = 24;

    /** @return list<array{name:string, state:string, last_at:?string, reads:bool, tells:bool}> state: CONNECTED / DOWN (our last read of it failed) / QUIET (no contact lately) / NEW (never yet) */
    public static function all(): array
    {
        if (! Integrations::ready()) {
            return [];
        }

        return Integration::with('scopes', 'keys', 'syncs.mapping')->where('status', 'ACTIVE')->orderBy('name')->get()->map(function (Integration $i) {
            $pulls = $i->syncs->filter(fn ($s) => $s->is_active && $s->mapping?->entity === 'deliveries' && $s->mapping->direction === 'IN')->pluck('id');
            $keyed = $i->keys->contains(fn ($k) => $k->state() === 'ACTIVE');
            $reads = $keyed && $i->hasScope('sales_orders.read');
            $tells = $pulls->isNotEmpty() || ($keyed && $i->hasScope('deliveries.update'));
            if (! $reads && ! $tells) {
                return null;
            }
            $runs = fn () => IntegrationSyncRun::whereIn('sync_id', $pulls)->where('status', '!=', 'RUNNING')->orderByDesc('id');
            $down = $pulls->isNotEmpty() && $runs()->value('status') === 'FAILED';
            $last = collect([
                DB::table('api_logs')->where(['integration_id' => $i->id, 'direction' => 'IN', 'ok' => true])->max('created_at'),
                $pulls->isNotEmpty() ? $runs()->where('status', '!=', 'FAILED')->first()?->finished_at?->toDateTimeString() : null,
            ])->filter()->map(fn ($t) => Carbon::parse($t))->max();

            return ['name' => $i->system_name ?: $i->name, 'state' => $down ? 'DOWN' : ($last === null ? 'NEW' : ($last->gte(now()->subHours(self::HOURS)) ? 'CONNECTED' : 'QUIET')),
                'last_at' => $last?->toIso8601String(), 'reads' => $reads, 'tells' => $tells];
        })->filter()
            // one system may have a key and a connection of its own: one line for it, with its latest contact
            ->groupBy(fn ($c) => mb_strtolower($c['name']))->map(function ($g) {
                $best = $g->sortBy(fn ($c) => array_search($c['state'], ['DOWN', 'CONNECTED', 'QUIET', 'NEW'], true))->first();

                return ['last_at' => $g->max('last_at'), 'reads' => $g->contains('reads', true), 'tells' => $g->contains('tells', true)] + $best;
            })->values()->all();
    }
}
