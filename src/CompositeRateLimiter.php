<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

final readonly class CompositeRateLimiter implements CompositeRateLimiterInterface
{
    public function __construct(private AtomicMultiBucketBackendInterface $backend)
    {
    }

    public function consume(RateLimitCharge $first, RateLimitCharge ...$rest): CompositeRateLimitResult
    {
        return $this->backend->consumeMany(new RateLimitBatch($first, ...array_values($rest)));
    }
}
