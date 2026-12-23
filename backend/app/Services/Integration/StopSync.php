<?php

namespace App\Services\Integration;

/** The run cannot go on: the other system is away, or refuses us. */
class StopSync extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $temporary = false)
    {
        parent::__construct($message);
    }
}
