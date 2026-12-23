<?php

namespace App\Models\Integration;

use Illuminate\Database\Eloquent\Model;

/** A right of an integration (App\Services\Integration\ApiCatalog::SCOPES). */
class IntegrationScope extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;
}
