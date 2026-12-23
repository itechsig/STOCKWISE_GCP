<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** How the fields of one kind of record translate between the two systems. */
class IntegrationMapping extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function fields(): HasMany
    {
        return $this->hasMany(IntegrationFieldMapping::class, 'mapping_id')->orderBy('sort')->orderBy('id');
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }
}
