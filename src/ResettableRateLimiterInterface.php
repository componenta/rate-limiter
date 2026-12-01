<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

interface ResettableRateLimiterInterface
{
    /**
     * Deliberately restore quota for this key. Idempotent on an absent bucket;
     * callers must authorize this privileged operation separately.
     *
     * @throws \InvalidArgumentException for an invalid key.
     * @throws Exception\RateLimiterExceptionInterface for runtime/backend failures.
     * @throws Exception\IndeterminateOperationException if the reset may have committed.
     */
    public function reset(string $key): void;
}
