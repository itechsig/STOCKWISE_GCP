<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** OUT: events STOCKWISE sends to a URL. IN: an address of STOCKWISE an external system sends events to. */
class WebhookSubscription extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['events' => 'array', 'options' => 'array', 'secret' => 'encrypted', 'is_active' => 'boolean'];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function mapping(): BelongsTo
    {
        return $this->belongsTo(IntegrationMapping::class, 'mapping_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'subscription_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(WebhookReceipt::class, 'subscription_id');
    }
}
