<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/** A request to correct or cancel a receipt line (App\Services\RiCorrectionService). */
class RiCorrection extends Model
{
    public const PENDING = 'PENDING';

    public const APPROVED = 'APPROVED';

    public const REJECTED = 'REJECTED';

    public const CANCELLED = 'CANCELLED';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['old_qty' => 'float', 'new_qty' => 'float', 'old_stock_qty' => 'float', 'new_stock_qty' => 'float', 'decided_at' => 'datetime'];
    }

    /** the table is migrated (2026_12_18_110000) */
    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('ri_corrections');
    }

    public function ri(): BelongsTo
    {
        return $this->belongsTo(Ri::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
