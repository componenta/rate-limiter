<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use InvalidArgumentException;

final readonly class RateLimitResult
{
    public function __construct(
        public bool $accepted,
        public RateLimitSnapshot $snapshot,
        public int $retryAfterMilliseconds,
    ) {
        if ($accepted ? ($retryAfterMilliseconds !== 0 || $snapshot->remaining === $snapshot->limit) : ($retryAfterMilliseconds < 1 || $retryAfterMilliseconds > $snapshot->resetAfterMilliseconds)) {
            throw new InvalidArgumentException('Invalid retry delay for the decision.');
        }
    }
}
