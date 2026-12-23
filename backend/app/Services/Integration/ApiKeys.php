<?php

namespace App\Services\Integration;

use App\Models\Integration\ApiKey;
use App\Models\Integration\Integration;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The keys external systems call /api/v1 with: swk_<prefix>_<secret>, 256 random bits, shown once, kept as a hash. */
class ApiKeys
{
    /** @return array{0: ApiKey, 1: string} the key and its only full showing */
    public function issue(Integration $integration, string $name, ?Carbon $expiresAt, ?User $by): array
    {
        do {
            $prefix = 'swk_'.Str::lower(Str::random(10));
        } while (ApiKey::where('prefix', $prefix)->exists());
        $plain = $prefix.'_'.bin2hex(random_bytes(32));
        $key = ApiKey::create([
            'integration_id' => $integration->id, 'name' => $name, 'prefix' => $prefix, 'key_hash' => self::hash($plain),
            'expires_at' => $expiresAt, 'created_by' => $by?->id,
        ]);

        return [$key, $plain];
    }

    /**
     * A new key; the old one goes on for $graceHours so the other side can change over.
     *
     * @return array{0: ApiKey, 1: string}
     */
    public function rotate(ApiKey $old, int $graceHours, ?User $by): array
    {
        return DB::transaction(function () use ($old, $graceHours, $by) {
            // the new key lives as long as the old one was meant to
            $life = $old->expires_at ? max(1, (int) $old->created_at->diffInDays($old->expires_at)) : null;
            [$new, $plain] = $this->issue($old->integration, $old->name, $life ? now()->addDays($life) : null, $by);
            $end = now()->addHours($graceHours);
            $old->update([
                'replaced_by_id' => $new->id,
                'revoked_at' => $graceHours === 0 ? now() : $old->revoked_at,
                'expires_at' => $old->expires_at && $old->expires_at->lt($end) ? $old->expires_at : $end,
            ]);

            return [$new, $plain];
        });
    }

    public function find(string $plain): ?ApiKey
    {
        if (! preg_match('/^(swk_[a-z0-9]{10})_[a-f0-9]{64}$/', $plain, $m)) {
            return null;
        }
        $key = ApiKey::with('integration.scopes', 'integration.ipRules')->where('prefix', $m[1])->first();

        return $key && hash_equals($key->key_hash, self::hash($plain)) ? $key : null;
    }

    private static function hash(string $plain): string
    {
        return hash('sha256', $plain); // 256 random bits: nothing to guess, so no slow hash is needed
    }
}
