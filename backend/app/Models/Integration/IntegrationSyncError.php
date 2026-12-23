<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;

/** A record a run could not take, or a conflict it left alone. */
class IntegrationSyncError extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }
}
