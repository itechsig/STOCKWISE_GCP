<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A synchronization: which request, which mapping, when. */
class IntegrationSync extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['events' => 'array', 'is_active' => 'boolean', 'cursor_at' => 'datetime', 'last_run_at' => 'datetime', 'next_run_at' => 'datetime'];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(IntegrationEndpoint::class, 'endpoint_id');
    }

    public function mapping(): BelongsTo
    {
        return $this->belongsTo(IntegrationMapping::class, 'mapping_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(IntegrationSyncRun::class, 'sync_id')->orderByDesc('id');
    }
}
