<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;

/** How STOCKWISE signs in to the external system. The secret is encrypted and never leaves the server. */
class IntegrationCredential extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted:array', 'hint' => 'array', 'revoked_at' => 'datetime'];
    }
}
