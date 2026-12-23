<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;

/** Something that happened in STOCKWISE, written in the same transaction as the document. */
class IntegrationEvent extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['payload' => 'array', 'occurred_at' => 'datetime', 'dispatched_at' => 'datetime'];
    }
}
