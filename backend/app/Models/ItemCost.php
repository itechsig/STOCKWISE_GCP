<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The moving average of an item over every warehouse (App\Services\Accounting\InventoryValuation). */
class ItemCost extends Model
{
    protected $table = 'item_costs';

    protected $primaryKey = 'item_id';

    public $incrementing = false;

    public const CREATED_AT = null;

    protected $fillable = ['item_id', 'qty', 'value', 'avg_cost', 'opening_source'];

    protected function casts(): array
    {
        return ['qty' => 'float', 'value' => 'float', 'avg_cost' => 'float'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
