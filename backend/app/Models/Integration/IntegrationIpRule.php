<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;

/** An address an integration may (ALLOW) or may not (DENY) call from. */
class IntegrationIpRule extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;
}
