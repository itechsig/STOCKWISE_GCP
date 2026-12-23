<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A key an external system calls /api/v1 with; only its hash is kept. */
class ApiKey extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['key_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null && $this->revoked_at->lte(now()) => 'REVOKED',
            $this->expires_at !== null && $this->expires_at->lte(now()) => 'EXPIRED',
            default => 'ACTIVE',
        };
    }
}
