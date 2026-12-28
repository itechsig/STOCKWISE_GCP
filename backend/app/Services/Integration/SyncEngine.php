<?php

namespace App\Services\Integration;

use App\Models\Integration\IntegrationMapping;
use App\Models\Integration\IntegrationRecordLink;
use App\Models\Integration\IntegrationSync;
use App\Models\Integration\IntegrationSyncError;
use App\Models\Integration\IntegrationSyncRun;
use App\Models\User;
use App\Services\Integration\Connectors\ConnectorRegistry;
use App\Services\Integration\Connectors\OutboundResult;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Runs a synchronization page by page. A run works for a limited time and remembers its page; whoever comes next
 * (the worker) goes on from there. Repeating a run is safe: a record already taken with the same content is
 * skipped by its link, one already sent carries the same Idempotency-Key.
 */
class SyncEngine
{
    private const MAX_PAGES = 10000;

    /** an incremental run looks this far back, for clocks that differ and saves that were still open */
    private const OVERLAP_MINUTES = 5;

    public function __construct(private MappingEngine $mapper, private EntityWriter $writer, private DataReader $reader) {}

    public function start(IntegrationSync $sync, string $trigger, ?User $by = null, ?string $mode = null): IntegrationSyncRun
    {
        $this->assertRunnable($sync);

        return DB::transaction(function () use ($sync, $trigger, $by, $mode) {
            IntegrationSync::whereKey($sync->id)->lockForUpdate()->first();
            if ($open = $sync->runs()->where('status', 'RUNNING')->first()) {
                return $open;
            }
            $sync->update(['last_run_at' => now(), 'next_run_at' => $sync->every_minutes ? now()->addMinutes($sync->every_minutes) : null]);

            return IntegrationSyncRun::create(['sync_id' => $sync->id, 'trigger' => $trigger, 'mode' => $mode ?? $sync->mode, 'status' => 'RUNNING', 'started_by' => $by?->id, 'started_at' => now()]);
        });
    }

    public function assertRunnable(IntegrationSync $sync): void
    {
        $i = $sync->integration;
        $why = match (true) {
            ! $i || ! $i->active() => 'Integrasi ini belum aktif.',
            ! $sync->mapping?->is_active => 'Mapping sinkronisasi ini tidak aktif.',
            $sync->mapping->direction === 'OUT' && ! $i->hasScope(DataReader::scope($sync->mapping->entity)) => 'Integrasi ini tidak punya izin '.DataReader::scope($sync->mapping->entity).'.',
            default => null,
        };
        if ($why) {
            throw ValidationException::withMessages(['sync' => $why]);
        }
    }

    /** Works on a run for up to $seconds; it stays RUNNING when there is more. */
    public function work(IntegrationSyncRun $run, ?int $seconds = null): IntegrationSyncRun
    {
        $lock = Cache::lock("integration:sync:{$run->sync_id}", 600);
        if (! $lock->get()) {
            return $run; // somebody else is on it
        }
        try {
            $run->refresh();
            if ($run->status !== 'RUNNING') {
                return $run;
            }
            $sync = $run->sync()->with('integration.scopes', 'integration.credential', 'integration.serviceUser', 'endpoint', 'mapping.fields')->first();
            $this->assertRunnable($sync);
            if ($sync->integration->serviceUser && ! Auth::hasUser()) {
                Auth::guard('web')->setUser($sync->integration->serviceUser); // the audit trail names the integration
            }
            $until = microtime(true) + ($seconds ?? (int) config('integration.sync_seconds'));
            do {
                $more = $sync->mapping->direction === 'IN' ? $this->pullPage($sync, $run) : $this->pushPage($sync, $run);
                if (IntegrationSyncRun::whereKey($run->id)->value('status') !== 'RUNNING') {
                    return $run->refresh(); // stopped by somebody meanwhile
                }
            } while ($more && $run->page <= self::MAX_PAGES && microtime(true) < $until);
            if (! $more) {
                $this->finish($sync, $run);
            } elseif ($run->page > self::MAX_PAGES) {
                $this->fail($sync, $run, 'Stopped after '.self::MAX_PAGES.' pages.');
            }
        } catch (StopSync $e) {
            $this->fail($sync, $run, $e->getMessage(), $e->temporary);
        } catch (ValidationException $e) {
            $this->fail($run->sync, $run, implode(' ', array_merge(...array_values($e->errors()))));
        } catch (\Throwable $e) {
            report($e);
            $this->fail($run->sync, $run, 'Internal error: '.class_basename($e), true);
        } finally {
            $lock->release();
        }

        return $run->refresh();
    }

    private function since(IntegrationSync $sync, IntegrationSyncRun $run): ?string
    {
        return $run->mode === 'INCREMENTAL' && $sync->cursor_at ? $sync->cursor_at->copy()->subMinutes(self::OVERLAP_MINUTES)->toIso8601String() : null;
    }

    private function pullPage(IntegrationSync $sync, IntegrationSyncRun $run): bool
    {
        $page = ConnectorRegistry::for($sync->integration)->fetchPage($sync->integration, $sync->endpoint, $run->page, $run->cursor, $sync->batch_size, $this->since($sync, $run));
        $this->expect($page['result']);
        $count = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'conflicts' => 0, 'failed' => 0];
        foreach ($page['records'] as $source) {
            ['record' => $record, 'errors' => $errors] = $this->mapper->map($sync->mapping->fields, $source);
            $id = (string) ($record['external_id'] ?? $record['code'] ?? $record['name'] ?? $record['delivery_number'] ?? $record['order_number'] ?? '');
            if ($sync->mapping->entity === 'deliveries' && blank($record['order_number'] ?? null)) {
                $count['skipped']++; // the DMS also delivers for others: no order of ours in it

                continue;
            }
            if ($errors) {
                $count['failed']++;
                $this->note($run, 'ERROR', $id, self::text($errors), $source);

                continue;
            }
            try {
                $done = $this->writer->write($sync->integration, $sync->mapping->entity, $record, $sync->conflict_rule);
                $count[$done]++;
                if ($done === EntityWriter::CONFLICT) {
                    $this->note($run, 'CONFLICT', $id, 'Changed in STOCKWISE since the last synchronization.', $record);
                }
            } catch (ValidationException $e) {
                $count['failed']++;
                $this->note($run, 'ERROR', $id, implode(' ', array_merge(...array_values($e->errors()))), $source);
            }
        }
        $this->turn($run, $count, $page['next']);

        return $page['next'] !== null;
    }

    private function pushPage(IntegrationSync $sync, IntegrationSyncRun $run): bool
    {
        $entity = $sync->mapping->entity;
        $key = DataReader::ENTITIES[$entity][1];
        $filter = ['page' => $run->page, 'per_page' => min(100, $sync->batch_size)] + (($s = $this->since($sync, $run)) ? ['updated_since' => $s] : []);
        $page = $this->reader->page($entity, $filter, $sync->integration->hasScope('prices.read'), steady: true);
        $count = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'conflicts' => 0, 'failed' => 0];
        $links = IntegrationRecordLink::where(['integration_id' => $sync->integration_id, 'direction' => 'OUT', 'entity' => $this->linkName($sync)])
            ->whereIn('external_id', array_map(fn ($r) => (string) $r[$key], $page->items()))->get()->keyBy('external_id');
        $send = [];
        foreach ($page->items() as $source) {
            $id = (string) $source[$key];
            ['record' => $record, 'errors' => $errors] = $this->mapper->map($sync->mapping->fields, $source);
            if ($errors) {
                $count['failed']++;
                $this->note($run, 'ERROR', $id, self::text($errors), $source);

                continue;
            }
            $hash = hash('sha256', (string) json_encode($record));
            if ($links->get($id)?->content_hash === $hash) {
                $count['skipped']++;

                continue;
            }
            $send[$id] = [$record, $hash];
        }
        $connector = ConnectorRegistry::for($sync->integration);
        $o = $sync->endpoint->options ?? [];
        if (($o['send_as'] ?? 'RECORD') === 'BATCH') {
            if ($send) {
                $list = array_values(array_map(fn ($x) => $x[0], $send));
                $body = [];
                filled($o['batch_path'] ?? null) ? JsonPath::set($body, $o['batch_path'], $list) : $body = $list;
                $r = $connector->send($sync->integration, $sync->endpoint, [], $body, 'SYNC', hash('sha256', $sync->id.json_encode($body)));
                $this->sent($sync, $run, $r, $send, $links, $count);
            }
        } else {
            foreach ($send as $id => [$record, $hash]) {
                $id = (string) $id;
                $r = $connector->send($sync->integration, $sync->endpoint, $record + ['remote_id' => $links->get($id)?->local_id], $record, 'SYNC', hash('sha256', "{$sync->id}|{$id}|{$hash}"));
                $this->sent($sync, $run, $r, [$id => [$record, $hash]], $links, $count);
            }
        }
        $next = $page->currentPage() < $page->lastPage() ? (string) ($run->page + 1) : null;
        $this->turn($run, $count, $next);

        return $next !== null;
    }

    private function sent(IntegrationSync $sync, IntegrationSyncRun $run, OutboundResult $r, array $records, $links, array &$count): void
    {
        if (! $r->ok) {
            if ($r->temporary || $r->status === null || in_array($r->status, [401, 403], true)) {
                // the other side is away or lets us in no more: no use in trying every record
                $this->turn($run, $count, (string) $run->page, false);
                throw new StopSync((string) $r->error, $r->temporary);
            }
            foreach ($records as $id => [$record]) {
                $count['failed']++;
                $this->note($run, 'ERROR', (string) $id, trim($r->error.' '.mb_strimwidth((string) $r->body, 0, 300, '…')), $record);
            }

            return;
        }
        $remote = filled($sync->endpoint->options['id_path'] ?? null) ? JsonPath::get($r->json(), $sync->endpoint->options['id_path']) : null;
        foreach ($records as $id => [, $hash]) {
            $link = $links->get($id);
            $count[$link ? 'updated' : 'created']++;
            IntegrationRecordLink::updateOrCreate(
                ['integration_id' => $sync->integration_id, 'direction' => 'OUT', 'entity' => $this->linkName($sync), 'external_id' => (string) $id],
                ['content_hash' => $hash, 'synced_at' => now()] + (is_scalar($remote) && count($records) === 1 ? ['local_id' => mb_substr((string) $remote, 0, 190)] : []),
            );
        }
    }

    /** two outbound synchronizations of one entity (to two addresses) each keep their own links */
    private function linkName(IntegrationSync $sync): string
    {
        return "{$sync->mapping->entity}:{$sync->id}";
    }

    private function expect(OutboundResult $r): void
    {
        if (! $r->ok) {
            throw new StopSync((string) $r->error, $r->temporary);
        }
    }

    private function turn(IntegrationSyncRun $run, array &$count, ?string $next, bool $page = true): void
    {
        foreach ($count as $k => $n) {
            $run->{$k} += $n;
            $count[$k] = 0;
        }
        if ($next !== null && $page) {
            $run->page++;
            $run->cursor = $next;
        }
        $run->save();
    }

    private function finish(IntegrationSync $sync, IntegrationSyncRun $run): void
    {
        $run->update(['status' => $run->failed > 0 || $run->conflicts > 0 ? 'PARTIAL' : 'SUCCESS', 'finished_at' => now()]);
        // what failed is read again next time; what went well is then skipped by its content
        if ($run->failed === 0) {
            $sync->update(['cursor_at' => $run->started_at]);
        }
    }

    private function fail(IntegrationSync $sync, IntegrationSyncRun $run, string $message, bool $again = false): void
    {
        $run->update(['status' => 'FAILED', 'message' => mb_substr($message, 0, 500), 'finished_at' => now()]);
        if ($again && $sync->is_active && ($sync->every_minutes || $run->trigger === 'EVENT')) {
            $soon = now()->addMinutes($sync->retry_minutes);
            if (! $sync->next_run_at || $sync->next_run_at->gt($soon)) {
                $sync->update(['next_run_at' => $soon]);
            }
        }
    }

    private function note(IntegrationSyncRun $run, string $kind, string $id, string $message, array $payload): void
    {
        // a thousand times the same fault tells no more than the first hundreds
        if ($run->errors()->count() < 500) {
            IntegrationSyncError::create(['run_id' => $run->id, 'kind' => $kind, 'external_id' => mb_substr($id, 0, 190) ?: null, 'message' => mb_substr($message, 0, 500), 
                // a conflict is written from here once decided, so it stays as it came (only fields of a master)
                'payload' => $kind === 'CONFLICT' ? $payload : Redactor::data($payload), 'created_at' => now()]);
        }
    }

    /** What a mapping makes of a sample, without saving anything. */
    public function preview(IntegrationMapping $mapping, array $sample): array
    {
        return $this->mapper->map($mapping->fields, $sample);
    }

    private static function text(array $errors): string
    {
        return implode(' ', array_map(fn ($f, $m) => "{$f}: {$m}", array_keys($errors), $errors));
    }
}
