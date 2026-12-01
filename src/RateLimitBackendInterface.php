<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};

/**
 * Owns atomic per-bucket decisions, authoritative time and logical expiry.
 * Implementations must not return an uncommitted acceptance or debit a denial.
 * Use the policy's canonical fingerprint to detect incompatible active state.
 */
interface RateLimitBackendInterface
{
    public function consume(BucketKey $key, FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy, int $cost): RateLimitResult;

    public function inspect(BucketKey $key, FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy): RateLimitSnapshot;

    public function reset(BucketKey $key, FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy): void;
}
