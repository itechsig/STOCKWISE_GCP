<?php

namespace App\Services\Integration\Connectors;

/** What an external system answered, or why it could not be reached. */
final class OutboundResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?int $status,
        public readonly ?string $body,
        public readonly ?string $error,
        public readonly int $durationMs,
        public readonly int $retries = 0,
        public readonly ?string $requestId = null,
        /** worth another try later: no answer, 408, 429 or 5xx */
        public readonly bool $temporary = false,
    ) {}

    public function json(): mixed
    {
        return $this->body === null ? null : json_decode($this->body, true);
    }
}
