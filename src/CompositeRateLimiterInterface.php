<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

interface CompositeRateLimiterInterface
{
    /**
     * Atomically apply all charges or none, in one backend consistency domain.
     * Duplicate bucket identities are invalid; snapshots follow input order.
     *
     * @throws \InvalidArgumentException for an invalid batch.
     * @throws Exception\RateLimiterExceptionInterface for runtime/backend failures.
     * @throws Exception\IndeterminateOperationException when the whole batch may have committed; do not retry blindly.
     */
    public function consume(RateLimitCharge $first, RateLimitCharge ...$rest): CompositeRateLimitResult;
}
