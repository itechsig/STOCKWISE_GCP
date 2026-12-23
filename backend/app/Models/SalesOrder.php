<?php

namespace App\Models;

use App\Support\SalesRows;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Sales Order: DRAFT → WAITING (approval) → CONFIRMED → DONE, or CANCELLED. */
class SalesOrder extends Model
{
    public const STATUSES = ['DRAFT', 'WAITING', 'CONFIRMED', 'DONE', 'CANCELLED'];

    /** how the total is taxed: no PPN, or PPN on top */
    public const PPN_RATES = [0, 11, 12];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        $casts = ['order_date' => 'date', 'delivery_date' => 'date'];
        foreach (['submitted', 'approved_manager', 'approved_director', 'confirmed', 'done', 'cancelled'] as $step) {
            $casts["{$step}_at"] = 'datetime';
        }

        return $casts;
    }

    /** Until the migration has run there is no Sales Order module. */
    public static function ready(): bool
    {
        return SchemaCache::hasColumn('sales_orders', 'number');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** the items that count (SalesRows) */
    public function lines(): HasMany
    {
        return SalesRows::counted($this->hasMany(SalesOrderLine::class))->orderBy('sort')->orderBy('id');
    }

    /** everything on it in its order: also subsections, notes and optional items not selected */
    public function rows(): HasMany
    {
        return $this->hasMany(SalesOrderLine::class)->orderBy('sort')->orderBy('id');
    }
}
