<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};

/**
 * Owns linearizable per-bucket decisions, authoritative time and logical expiry
 * within the documented backend consistency domain. Sample time within the same
 * atomic boundary as state observation and any mutation. Expired state is absent;
 * an active record with a different canonical policy fingerprint must be rejected.
 * Never silently restore corrupt quota, evict active quota or fail open.
 */
interface RateLimitBackendInterface
{
    /**
     * Cost must be in 1..capacity, even for direct calls to the backend.
     * Acceptance means the debit is committed exactly once. Denial does not debit.
     *
     * @throws \InvalidArgumentException for an invalid cost.
     * @throws Exception\RateLimiterExceptionInterface for runtime/backend failures.
     * @throws Exception\IndeterminateOperationException when the debit may have committed.
     */
    public function consume(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy, int $cost): RateLimitResult;

    /**
     * Observe effective quota without reserving or debiting it, creating a record,
     * or extending logical expiry. Physical pruning of expired state is permitted.
     *
     * @throws Exception\RateLimiterExceptionInterface for runtime/backend failures.
     */
    public function inspect(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): RateLimitSnapshot;

    /**
     * Atomically remove compatible quota state. An absent/expired bucket is a no-op;
     * an incompatible active fingerprint must not be reset.
     *
     * @throws Exception\RateLimiterExceptionInterface for runtime/backend failures.
     * @throws Exception\IndeterminateOperationException when the reset may have committed.
     */
    public function reset(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): void;
}
