<?php

namespace App\Models;

use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A Stock Adjustment document (StockAdjustmentService): DRAFT → SUBMITTED → approved = POSTED; SUBMITTED may be
 * REJECTED, and anything not posted CANCELLED. It is never deleted, and once POSTED (or CANCELLED) never edited: a
 * posted one is corrected by a reversal or a new adjustment.
 */
class StockAdjustmentDoc extends Model
{
    public const DRAFT = 'DRAFT';

    public const SUBMITTED = 'SUBMITTED';

    public const APPROVED = 'APPROVED';

    public const POSTED = 'POSTED';

    public const REJECTED = 'REJECTED';

    public const CANCELLED = 'CANCELLED';

    public const STATUSES = [self::DRAFT, self::SUBMITTED, self::APPROVED, self::POSTED, self::REJECTED, self::CANCELLED];

    /** its creator may still change it */
    public const EDITABLE = [self::DRAFT, self::REJECTED];

    /** on its way to the stock: another adjustment of the same item waits for it */
    public const PENDING = [self::SUBMITTED, self::APPROVED];

    public const REASONS = [
        'OPNAME_CORRECTION' => 'Stock Opname Correction',
        'DAMAGED' => 'Damaged Goods',
        'LOST' => 'Lost Goods',
        'FOUND' => 'Found Goods',
        'DATA_ENTRY' => 'Data Entry Correction',
        'EXPIRED' => 'Expired Goods',
        'OTHER' => 'Other',
    ];

    /** what may still be written on a posted one: that it was entered in Accurate too */
    private const AFTER_POSTING = ['accurate_recorded_by', 'accurate_recorded_at', 'updated_at'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['adjustment_date' => 'date', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'rejected_at' => 'datetime',
            'posted_at' => 'datetime', 'cancelled_at' => 'datetime', 'accurate_recorded_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $doc) {
            if (in_array($doc->getOriginal('status'), [self::POSTED, self::CANCELLED], true) && array_diff(array_keys($doc->getDirty()), self::AFTER_POSTING) !== []) {
                throw new LogicException("Stock Adjustment {$doc->number} sudah final: tidak bisa diubah.");
            }
        });
        static::deleting(fn () => throw new LogicException('Stock Adjustment tidak boleh dihapus: batalkan, atau buat reversal.'));
    }

    /** whether its migration (2026_11_24_100000) ran on this database */
    public static function ready(): bool
    {
        return SchemaCache::hasColumn('stock_adjustments', 'stock_adjustment_line_id') && SchemaCache::hasColumn('stock_adjustment_events', 'event');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockAdjustmentLine::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(StockAdjustmentEvent::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reversal_of_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
