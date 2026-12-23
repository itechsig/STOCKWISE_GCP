<?php

namespace App\Models;

use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = ['address_active' => 'boolean'];

    /** Until migration 2026_12_16_100000 has run a customer has its one address only. */
    public static function locationsReady(): bool
    {
        return SchemaCache::hasTable('customer_locations');
    }

    /** its other locations, beside the main address */
    public function locations(): HasMany
    {
        return $this->hasMany(CustomerLocation::class)->orderBy('name')->orderBy('id');
    }
}
