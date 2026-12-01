<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

interface InspectableRateLimiterInterface
{
    /**
     * Observe immediately available quota at one authoritative instant.
     * Does not debit, reserve, create a bucket, or extend logical expiry.
     * Reports logical policy quota, not backend resource admission capacity.
     * The snapshot is advisory, not a guarantee of later acceptance.
     *
     * @throws \InvalidArgumentException for an invalid key.
     * @throws Exception\RateLimiterExceptionInterface for runtime/backend failures.
     */
    public function inspect(string $key): RateLimitSnapshot;
}
