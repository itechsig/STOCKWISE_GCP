<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One run of a synchronization. */
class IntegrationSyncRun extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function sync(): BelongsTo
    {
        return $this->belongsTo(IntegrationSync::class, 'sync_id');
    }

    public function errors(): HasMany
    {
        return $this->hasMany(IntegrationSyncError::class, 'run_id');
    }
}
