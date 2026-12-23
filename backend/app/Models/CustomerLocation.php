<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A location of a customer (one PT, several places). Documents copy its address as text, so it may be removed. */
class CustomerLocation extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];
}
