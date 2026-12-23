<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An account of the chart of accounts (Accounting step 1). A header groups accounts and takes no journal line. */
class AccAccount extends Model
{
    protected $table = 'acc_accounts';

    public const TYPES = ['ASSET', 'LIABILITY', 'EQUITY', 'INCOME', 'COGS', 'EXPENSE'];

    /** the types whose balance grows on the debit side */
    public const DEBIT_TYPES = ['ASSET', 'COGS', 'EXPENSE'];

    protected $fillable = ['code', 'name', 'type', 'parent_id', 'is_header', 'is_active', 'description'];

    protected function casts(): array
    {
        return ['is_header' => 'boolean', 'is_active' => 'boolean'];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AccJournalLine::class, 'account_id');
    }

    public function debitNormal(): bool
    {
        return in_array($this->type, self::DEBIT_TYPES, true);
    }
}
