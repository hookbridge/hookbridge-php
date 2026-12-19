<?php

declare(strict_types=1);

namespace HookBridge\Response;

use DateTimeImmutable;

/**
 * Response from the public health check.
 */
readonly class HealthResponse
{
    public function __construct(
        public string $status,
        public string $service,
        public string $version,
        public DateTimeImmutable $timestamp,
    ) {}
}
