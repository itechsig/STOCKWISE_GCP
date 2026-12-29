<?php

namespace App\Models\Integration;

use App\Models\User;
use App\Services\Integration\Access;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One external system: its identity, its rights (scopes, IP rules, keys) and how STOCKWISE reaches it. */
class Integration extends Model
{
    protected $guarded = ['id'];

    use SoftDeletes;

    public const STATUSES = ['DRAFT', 'ACTIVE', 'INACTIVE'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'last_test_at' => 'datetime'];
    }

    public function keys(): HasMany
    {
        return $this->hasMany(ApiKey::class)->orderByDesc('id');
    }

    public function scopes(): HasMany
    {
        return $this->hasMany(IntegrationScope::class);
    }

    public function ipRules(): HasMany
    {
        return $this->hasMany(IntegrationIpRule::class);
    }

    public function endpoints(): HasMany
    {
        return $this->hasMany(IntegrationEndpoint::class)->orderBy('id');
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(IntegrationMapping::class)->orderBy('id');
    }

    public function webhooks(): HasMany
    {
        return $this->hasMany(WebhookSubscription::class)->orderBy('id');
    }

    public function syncs(): HasMany
    {
        return $this->hasMany(IntegrationSync::class)->orderBy('id');
    }

    /** The credential in use, or null (no authentication). */
    public function credential(): HasOne
    {
        return $this->hasOne(IntegrationCredential::class)->whereNull('revoked_at')->latestOfMany();
    }

    public function serviceUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'service_user_id');
    }

    public function hasScope(string $scope): bool
    {
        return $this->access()->can($scope);
    }

    public function access(): Access
    {
        return new Access($this->scopes->pluck('scope'));
    }

    public function active(): bool
    {
        return $this->status === 'ACTIVE';
    }
}
