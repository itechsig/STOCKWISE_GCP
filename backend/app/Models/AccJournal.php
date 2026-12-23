<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A journal: written by a stock movement (STOCK), the start of valuation (OPENING), a change of an item's average
 * (REVALUE), by hand (MANUAL) or as the reversal of another (REVERSAL). Never edited: a mistake is reversed.
 */
class AccJournal extends Model
{
    protected $table = 'acc_journals';

    public const SOURCES = ['STOCK', 'OPENING', 'REVALUE', 'MANUAL', 'REVERSAL'];

    /** the first letters of its number by source */
    public const PREFIX = ['STOCK' => 'JS', 'OPENING' => 'JO', 'REVALUE' => 'JR', 'MANUAL' => 'JU', 'REVERSAL' => 'JB'];

    protected $fillable = ['number', 'date', 'source', 'description', 'reference_type', 'reference_id', 'stock_movement_id', 'total', 'reversal_of_id', 'reversed_by_id', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date', 'total' => 'float'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AccJournalLine::class, 'journal_id')->orderBy('id');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }
}
