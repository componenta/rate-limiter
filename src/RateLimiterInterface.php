<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

interface RateLimiterInterface
{
    /**
     * Atomically check and debit the requested cost. An acceptance is already
     * committed; a normal denial never debits quota. Retry delays are advisory.
     *
     * @throws \InvalidArgumentException for an invalid key or cost.
     * @throws Exception\RateLimiterExceptionInterface for runtime/backend failures.
     * @throws Exception\IndeterminateOperationException if the outcome may have committed; do not retry blindly.
     */
    public function consume(string $key, int $cost = 1): RateLimitResult;
}
