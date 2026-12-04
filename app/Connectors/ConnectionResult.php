<?php

namespace App\Connectors;

/** Outcome of a live connection test, safe to show to the visitor. */
final class ConnectionResult
{
    /** @param array<string,mixed> $details */
    private function __construct(
        public readonly bool $ok,
        public readonly string $message,
        public readonly array $details = [],
    ) {}

    public static function success(string $message, array $details = []): self
    {
        return new self(true, $message, $details);
    }

    public static function failure(string $message, array $details = []): self
    {
        return new self(false, $message, $details);
    }
}
