<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/** A print design (Desain Cetakan) of one document type; see App\Support\Printing. */
class PrintTemplate extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['layout' => 'array', 'roles' => 'array', 'is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    public static function ready(): bool
    {
        return once(fn () => Schema::hasTable('print_templates'));
    }

    /** may this user print with it: no roles set = everyone who sees the document */
    public function usableBy(User $user): bool
    {
        $roles = array_filter((array) $this->roles);

        return $roles === [] || $user->hasRole('super_admin') || $user->hasRole(...$roles);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
