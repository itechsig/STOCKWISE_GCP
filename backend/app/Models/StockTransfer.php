<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

/** Transfer Stok: goods moved from one warehouse to another (App\Services\StockTransferService). */
class StockTransfer extends Model
{
    public const POSTED = 'POSTED';

    public const REVERSED = 'REVERSED';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['transfer_date' => 'date', 'reversed_at' => 'datetime'];
    }

    /** the tables are migrated (2026_12_18_100000) */
    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('stock_transfers');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockTransferLine::class)->orderBy('id');
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
