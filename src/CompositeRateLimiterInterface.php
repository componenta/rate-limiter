<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

interface CompositeRateLimiterInterface
{
    /** Atomically apply all charges or none, in one backend consistency domain. */
    public function consume(RateLimitCharge $first, RateLimitCharge ...$rest): CompositeRateLimitResult;
}
