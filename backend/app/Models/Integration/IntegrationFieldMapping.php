<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;

/** One field of a mapping (App\Services\Integration\MappingEngine). */
class IntegrationFieldMapping extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['transforms' => 'array', 'condition' => 'array', 'is_required' => 'boolean'];
    }
}
