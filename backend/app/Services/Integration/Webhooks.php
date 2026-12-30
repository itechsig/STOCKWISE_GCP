<?php

namespace App\Services\Integration;

use App\Models\Integration\IntegrationEvent;
use App\Models\Integration\IntegrationSync;
use App\Models\Integration\WebhookDelivery;
use App\Models\Integration\WebhookReceipt;
use App\Models\Integration\WebhookSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sends STOCKWISE's events to the systems that subscribed, and takes theirs.
 * Signature: X-Stockwise-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<body>">.
 */
class Webhooks
{
    public const SCHEMES = ['STOCKWISE' => 'Time and body (HMAC-SHA256), as STOCKWISE signs', 'HMAC' => 'Body only (HMAC-SHA256)', 'TOKEN' => 'A fixed secret in a header'];

    public function __construct(private OutboundClient $client, private MappingEngine $mapper, private EntityWriter $writer) {}

    // --- out ---

    /** New events → one delivery per subscription; synchronizations that follow an event become due. */
    public function fanOut(int $limit = 500): int
    {
        $events = IntegrationEvent::whereNull('dispatched_at')->orderBy('id')->limit($limit)->get();
        if ($events->isEmpty()) {
            return 0;
        }
        $active = fn ($q) => $q->where('status', 'ACTIVE');
        $subs = WebhookSubscription::with('integration.scopes')->where(['direction' => 'OUT', 'is_active' => true])->whereHas('integration', $active)->get();
        $syncs = IntegrationSync::where('is_active', true)->whereNotNull('events')->whereHas('integration', $active)->get();
        $made = 0;
        foreach ($events as $e) {
            DB::transaction(function () use ($e, $subs, $syncs, &$made) {
                foreach ($subs as $s) {
                    if (in_array($e->type, $s->events ?? [], true) && $s->created_at->lte($e->occurred_at->copy()->addSecond()) && $s->integration->hasScope(ApiCatalog::EVENTS[$e->type][1] ?? '')
                        && ! ($e->type === ApiCatalog::LIMITS['sales_orders'][2] && $s->integration->access()->limited('sales_orders'))) { // it hears of the order when the goods are prepared
                        $made += DB::table('webhook_deliveries')->insertOrIgnore(['subscription_id' => $s->id, 'event_id' => $e->id, 'status' => 'PENDING', 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
                foreach ($syncs as $s) {
                    if (in_array($e->type, $s->events, true) && (! $s->next_run_at || $s->next_run_at->isFuture())) {
                        $s->update(['next_run_at' => now()]);
                    }
                }
                $e->update(['dispatched_at' => now()]);
            });
        }

        return $made;
    }

    /** @return int how many were tried */
    public function deliverDue(int $limit = 100, ?float $until = null): int
    {
        // a worker that died while sending: its delivery is taken up again
        WebhookDelivery::where('status', 'SENDING')->where('updated_at', '<', now()->subMinutes(5))->update(['status' => 'PENDING', 'next_attempt_at' => now()]);
        $n = 0;
        foreach (WebhookDelivery::where('status', 'PENDING')->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->orderBy('id')->limit($limit)->pluck('id') as $id) {
            if ($until !== null && microtime(true) > $until) {
                break;
            }
            $this->deliver($id);
            $n++;
        }

        return $n;
    }

    public function deliver(int $id): ?WebhookDelivery
    {
        // claimed by exactly one worker
        if (! WebhookDelivery::whereKey($id)->where('status', 'PENDING')->update(['status' => 'SENDING', 'updated_at' => now()])) {
            return WebhookDelivery::find($id);
        }
        $d = WebhookDelivery::with('subscription.integration.credential', 'event')->findOrFail($id);
        $s = $d->subscription;
        if (! $s->is_active || ! $s->integration?->active()) {
            $d->update(['status' => 'FAILED', 'error' => 'The webhook or its integration is switched off.', 'next_attempt_at' => null]);

            return $d;
        }
        $e = $d->event;
        $body = (string) json_encode(['id' => $e->uuid, 'type' => $e->type, 'occurred_at' => $e->occurred_at->toIso8601String(), 'instance' => config('integration.instance'), 'data' => $s->integration->access()->trim(ApiCatalog::eventEntity($e->type), (array) $e->payload)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $r = $this->client->request($s->integration, 'POST', (string) $s->url, [
            'headers' => ['Content-Type' => 'application/json', 'X-Stockwise-Event' => $e->type, 'X-Stockwise-Event-Id' => $e->uuid, 'X-Stockwise-Signature' => self::sign($body, $s->secret)],
            // the receiver checks our signature; the integration's own credentials go only to its own base URL
            'body' => $body, 'auth' => false, 'timeout' => 10, 'kind' => 'WEBHOOK', 'endpoint' => $e->type, 'delivery_id' => $d->id,
        ]);
        $tries = $d->attempts + 1;
        $wait = config('integration.webhook_backoff')[$tries - 1] ?? null;
        $d->update(['attempts' => $tries, 'response_status' => $r->status, 'error' => $r->ok ? null : mb_substr((string) $r->error, 0, 500)] + match (true) {
            $r->ok => ['status' => 'DELIVERED', 'delivered_at' => now(), 'next_attempt_at' => null],
            $wait === null => ['status' => 'FAILED', 'next_attempt_at' => null],
            default => ['status' => 'PENDING', 'next_attempt_at' => now()->addMinutes($wait)],
        });

        return $d;
    }

    public static function sign(string $body, string $secret, ?int $time = null): string
    {
        $time ??= time();

        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
    }

    // --- in ---

    /** Why the signature is refused, or null when it is good. @param  callable(string): ?string  $header */
    public function refusal(WebhookSubscription $s, string $body, callable $header): ?string
    {
        $o = $s->options ?? [];
        $given = trim((string) $header(($o['signature_header'] ?? '') ?: 'X-Stockwise-Signature'));
        if ($given === '') {
            return 'The signature is missing.';
        }
        switch ($o['scheme'] ?? 'STOCKWISE') {
            case 'TOKEN':
                return hash_equals($s->secret, preg_replace('/^Bearer\s+/i', '', $given)) ? null : 'The signature is not valid.';
            case 'HMAC':
                $given = preg_replace('/^sha256=/i', '', $given);
                $raw = hash_hmac('sha256', $body, $s->secret, true);

                return hash_equals(bin2hex($raw), strtolower($given)) || hash_equals(base64_encode($raw), $given) ? null : 'The signature is not valid.';
            default:
                if (! preg_match('/^t=(\d{1,12}),v1=([a-f0-9]{64})$/', $given, $m) || ! hash_equals(hash_hmac('sha256', "{$m[1]}.{$body}", $s->secret), $m[2])) {
                    return 'The signature is not valid.';
                }

                return abs(time() - (int) $m[1]) > (int) config('integration.webhook_tolerance_seconds') ? 'The signature is too old.' : null;
        }
    }

    /**
     * Takes an event once per id. One that failed before may come again.
     *
     * @return array{0: WebhookReceipt, 1: bool} the receipt, and whether it had been taken before
     */
    public function receive(WebhookSubscription $s, array $payload, string $eventId): array
    {
        $new = DB::table('webhook_receipts')->insertOrIgnore(['subscription_id' => $s->id, 'external_event_id' => $eventId, 'payload' => json_encode(Redactor::data($payload)), 'status' => 'RECEIVED', 'created_at' => now(), 'updated_at' => now()]);
        $r = WebhookReceipt::where(['subscription_id' => $s->id, 'external_event_id' => $eventId])->firstOrFail();
        if (! $new && ($r->status !== 'FAILED' || ! WebhookReceipt::whereKey($r->id)->where('status', 'FAILED')->update(['status' => 'RECEIVED']))) {
            return [$r, true];
        }
        try {
            $this->process($s, $payload);
            $r->update(['status' => 'PROCESSED', 'error' => null]);
        } catch (ValidationException $e) {
            $r->update(['status' => 'FAILED', 'error' => mb_substr(implode(' ', array_merge(...array_values($e->errors()))), 0, 500)]);
        } catch (\Throwable $e) {
            report($e);
            $r->update(['status' => 'FAILED', 'error' => 'Internal error: '.class_basename($e)]);
        }

        return [$r, false];
    }

    private function process(WebhookSubscription $s, array $payload): void
    {
        $o = $s->options ?? [];
        foreach ((array) ($o['required_fields'] ?? []) as $path) {
            $v = JsonPath::get($payload, $path);
            if ($v === null || $v === '') {
                throw ValidationException::withMessages([$path => "{$path} is missing."]);
            }
        }
        if ($s->mapping && $s->mapping->is_active) {
            $records = filled($o['records_path'] ?? null) ? JsonPath::get($payload, $o['records_path']) : $payload;
            if (! is_array($records)) {
                throw ValidationException::withMessages(['records' => "There is no record at {$o['records_path']}."]);
            }
            // all records of an event or none
            DB::transaction(function () use ($s, $records) {
                foreach (array_is_list($records) ? $records : [$records] as $source) {
                    ['record' => $record, 'errors' => $errors] = $this->mapper->map($s->mapping->fields, (array) $source);
                    if ($errors) {
                        throw ValidationException::withMessages($errors);
                    }
                    if ($this->writer->write($s->integration, $s->mapping->entity, $record, $o['conflict_rule'] ?? 'EXTERNAL_WINS') === EntityWriter::CONFLICT) {
                        throw ValidationException::withMessages(['conflict' => 'The record was changed in STOCKWISE.']);
                    }
                }
            });
        }
        // "something changed" events: fetch it with a synchronization
        if (! empty($o['sync_id'])) {
            IntegrationSync::where(['id' => $o['sync_id'], 'integration_id' => $s->integration_id, 'is_active' => true])->update(['next_run_at' => now()]);
        }
    }
}
