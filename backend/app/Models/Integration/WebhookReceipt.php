<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;

/** An event an external system sent; its id is taken once. */
class WebhookReceipt extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
