<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;

/** The same record in both systems, so a repeated synchronization never makes it twice. */
class IntegrationRecordLink extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['synced_at' => 'datetime'];
    }
}
