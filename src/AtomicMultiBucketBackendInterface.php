<?php

declare(strict_types=1);

namespace Componenta\RateLimiter;

/** Optional capability; the single-bucket backend contract is not extended. */
interface AtomicMultiBucketBackendInterface
{
    /**
     * Sample one authoritative instant and evaluate all distinct charges in a
     * single linearizable operation. Debit all exactly once or debit none.
     * Return snapshots in batch order; a normal denial preserves all quota.
     * Retry delay is the maximum of individual denial delays, not a reservation.
     * Apply the same policy identity, expiry and failure semantics as the
     * single-bucket contract. Physical pruning of expired state is permitted.
     * Unsupported atomic domains/configurations must be rejected before debit.
     *
     * @throws Exception\RateLimiterExceptionInterface for runtime/backend failures.
     * @throws Exception\IndeterminateOperationException when the whole batch may have committed.
     */
    public function consumeMany(RateLimitBatch $batch): CompositeRateLimitResult;
}
