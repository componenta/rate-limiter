<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use Componenta\RateLimiter\Internal\Limits;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};

final readonly class RateLimiter implements RateLimiterInterface, InspectableRateLimiterInterface, ResettableRateLimiterInterface
{
    public function __construct(
        private string $namespace,
        private FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy,
        private RateLimitBackendInterface $backend,
    ) {
        Limits::identifier($namespace, 'Namespace');
    }

    public function consume(string $key, int $cost = 1): RateLimitResult
    {
        Limits::cost($cost, $this->policy->capacity);
        return $this->backend->consume(BucketKey::from($this->namespace, $key), $this->policy, $cost);
    }

    public function inspect(string $key): RateLimitSnapshot
    {
        return $this->backend->inspect(BucketKey::from($this->namespace, $key), $this->policy);
    }

    public function reset(string $key): void
    {
        $this->backend->reset(BucketKey::from($this->namespace, $key), $this->policy);
    }
}
