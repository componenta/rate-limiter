<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Backend;

use Componenta\RateLimiter\{AtomicMultiBucketBackendInterface, BucketKey, CompositeRateLimitResult, RateLimitBatch};
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, ClockRegressionException, InvalidStoredStateException, PolicyMismatchException, UnsupportedPolicyException};
use Componenta\RateLimiter\Internal\{ExpiryIndex, Limits, Record, Transitions, WindowLog};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimitBackendInterface;
use Componenta\RateLimiter\RateLimitResult;
use Componenta\RateLimiter\RateLimitSnapshot;
use DateTimeImmutable;
use LogicException;
use Psr\Clock\ClockInterface;
use Throwable;

/** Bounded, process-local backend. Does not share quota across workers. */
final class InMemoryBackend implements RateLimitBackendInterface, AtomicMultiBucketBackendInterface
{
    /** @var array<string, Record> */
    private array $records = [];
    private int $peakRecords = 0;
    private readonly ExpiryIndex $expiry;
    private readonly ExpiryIndex $logExpiry;
    private readonly ExpiryIndex $logEntryExpiry;
    private int $totalLogEntries = 0;
    private int $highWater = 0;
    private bool $busy = false;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly int $maxKeys,
        private readonly int $maxLogEntries,
        private readonly int $maxTotalLogEntries = 100_000,
        private readonly int $maxBatchSize = 128,
    ) {
        Limits::positive($maxKeys, 'maxKeys');
        Limits::positive($maxLogEntries, 'maxLogEntries');
        Limits::positive($maxTotalLogEntries, 'maxTotalLogEntries');
        Limits::positive($maxBatchSize, 'maxBatchSize');
        $this->expiry = new ExpiryIndex();
        $this->logExpiry = new ExpiryIndex();
        $this->logEntryExpiry = new ExpiryIndex();
    }

    private function __clone(): void
    {
    }

    /** @return array<array-key, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('Live in-memory rate limit state cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Live in-memory rate limit state cannot be restored from serialization.');
    }

    public function consume(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy, int $cost): RateLimitResult
    {
        Limits::cost($cost, $policy->capacity);
        [$snapshot, $retry] = $this->evaluate($key, $policy, $cost);
        return new RateLimitResult($retry === 0, $snapshot, $retry);
    }

    public function inspect(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): RateLimitSnapshot
    {
        return $this->evaluate($key, $policy, 0)[0];
    }

    public function reset(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): void
    {
        $this->enter();
        try {
            $this->prepare($key, $policy);
            $this->forget($key->digest);
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Reclaim at most $maxBuckets fully expired buckets in earliest-deadline order.
     * Returns the number removed; uses one clock sample and never changes active quota.
     * Also compacts sparse storage tables when their occupancy warrants it.
     * This is maintenance work, not a strict CPU-time budget.
     *
     * @throws \InvalidArgumentException for an invalid cleanup bound.
     * @throws BackendFailureException for a failed clock observation or overlapping operation.
     * @throws ClockRegressionException for a backward clock observation.
     * @throws InvalidStoredStateException for an inconsistent expiry index.
     */
    public function pruneExpired(int $maxBuckets): int
    {
        Limits::positive($maxBuckets, 'maxBuckets');
        $this->enter();
        try {
            $now = $this->time(0);
            $removed = 0;
            while ($removed < $maxBuckets && ($expired = $this->expiredKey($now)) !== null) {
                $this->forget($expired);
                ++$removed;
            }
            $this->compactSparseStorage();
            return $removed;
        } finally {
            $this->busy = false;
        }
    }

    private function compactSparseStorage(): void
    {
        $size = count($this->records);
        if ($this->peakRecords >= 1024 && $size <= intdiv($this->peakRecords, 4)) {
            $this->records = array_slice($this->records, 0, null, true);
            $this->peakRecords = $size;
        }
        $this->expiry->compactIfSparse();
        $this->logExpiry->compactIfSparse();
        $this->logEntryExpiry->compactIfSparse();
    }

    private function enter(): void
    {
        if ($this->busy) {
            throw new BackendFailureException('Reentrant or overlapping memory backend operation.');
        }
        $this->busy = true;
    }

    private function horizon(FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): int
    {
        if ($policy instanceof SlidingWindowLogPolicy && min($policy->capacity, $policy->windowMilliseconds) > $this->maxLogEntries) {
            throw new UnsupportedPolicyException('Sliding-window log exceeds the configured entry bound.');
        }
        return match (true) {
            $policy instanceof TokenBucketPolicy, $policy instanceof GcraPolicy
                => Limits::ceilDiv($policy->capacity * $policy->refillPeriodMilliseconds, $policy->refillTokens),
            $policy instanceof SlidingWindowCounterPolicy => 2 * $policy->windowMilliseconds,
            default => $policy->windowMilliseconds,
        };
    }

    /** @return array{int, string, ?Record} */
    private function prepare(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): array
    {
        return $this->prepareAt($key, $policy, $this->time($this->horizon($policy)));
    }

    /** @return array{int, string, ?Record} */
    private function prepareAt(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy, int $now): array
    {
        $fingerprint = $policy->fingerprint;
        $record = $this->records[$key->digest] ?? null;
        if ($record !== null) {
            $record->assertTemporalBounds($now);
            if ($record->expiresAt <= $now) {
                $this->forget($key->digest);
                $record = null;
            } elseif ($record->fingerprint !== $fingerprint) {
                throw new PolicyMismatchException('Active bucket uses another policy.');
            }
        }
        return [$now, $fingerprint, $record];
    }

    private function time(int $horizon): int
    {
        try {
            $date = $this->clock->now();
            // Read the native instant, not overridden formatting/accessor methods.
            if ($date::class !== DateTimeImmutable::class) {
                $date = DateTimeImmutable::createFromInterface($date);
            }
            $seconds = $date->getTimestamp();
            $milliseconds = (int) $date->format('v');
        } catch (Throwable $e) {
            throw new BackendFailureException('Clock observation failed.', 0, $e);
        }
        if ($seconds < 0 || $seconds > intdiv(Limits::MAX, 1000)) {
            throw new BackendFailureException('Clock is outside the supported time range.');
        }
        $now = $seconds * 1000 + $milliseconds;
        if ($now > Limits::MAX - $horizon) {
            throw new BackendFailureException('Clock plus recovery horizon exceeds the supported range.');
        }
        if ($now < $this->highWater) {
            throw new ClockRegressionException('Clock moved backwards.');
        }
        $this->highWater = $now;
        return $now;
    }

    private function forget(string $digest): void
    {
        $record = $this->records[$digest] ?? null;
        if ($record === null) {
            return;
        }
        if ($record->value instanceof WindowLog) {
            $this->totalLogEntries -= $record->value->entryCount();
            $this->logExpiry->remove($digest);
            $this->logEntryExpiry->remove($digest);
        } else {
            $this->expiry->remove($digest);
        }
        if (count($this->records) === 1) {
            // Release the backing table when the final bucket is removed.
            $this->records = [];
            $this->peakRecords = 0;
        } else {
            unset($this->records[$digest]);
        }
    }

    /** Expiry indexes are selection hints, not authority to delete quota. */
    private function indexedRecord(string $digest): Record
    {
        return $this->records[$digest] ?? throw new InvalidStoredStateException('Expiry index references a missing bucket.');
    }

    /** Validate index ownership and expiration before selecting a deletion. */
    private function expiredRecord(string $digest, int $now, bool $isLog): Record
    {
        $record = $this->indexedRecord($digest);
        $record->assertTemporalBounds($now);
        if (($record->value instanceof WindowLog) !== $isLog) {
            throw new InvalidStoredStateException('Expiry index references a bucket of the wrong kind.');
        }
        if ($record->expiresAt > $now) {
            throw new InvalidStoredStateException('Expiry index references an active bucket.');
        }
        return $record;
    }

    private function expiredKey(int $now): ?string
    {
        $ordinary = $this->expiry->expiredKey($now);
        $log = $this->logExpiry->expiredKey($now);
        // Validate both due heads, including the one that would not be
        // selected. Otherwise a wrong-kind record can leave its stale index
        // behind on removal, or a corrupt deadline can be masked by a peer.
        $ordinaryRecord = $ordinary === null ? null : $this->expiredRecord($ordinary, $now, false);
        $logRecord = $log === null ? null : $this->expiredRecord($log, $now, true);
        if ($ordinaryRecord === null || $logRecord === null) {
            return $ordinary ?? $log;
        }
        return $ordinaryRecord->expiresAt <= $logRecord->expiresAt ? $ordinary : $log;
    }

    private function ensureSpace(int $now, int $needed = 1): void
    {
        if ($needed > $this->maxKeys) {
            throw new BackendCapacityException('Requested buckets exceed the backend key bound.');
        }
        $available = $this->maxKeys - count($this->records);
        while ($needed > $available) {
            $expired = $this->expiredKey($now);
            if ($expired === null) {
                throw new BackendCapacityException('No space for another active bucket.');
            }
            // Reclaim only as many expired buckets as the admission needs.
            $this->forget($expired);
            $nextAvailable = $this->maxKeys - count($this->records);
            if ($nextAvailable <= $available) {
                throw new InvalidStoredStateException('Expired bucket reclamation made no progress.');
            }
            $available = $nextAvailable;
        }
    }

    private function ensureLogSpace(int $now, int $needed = 1): void
    {
        if ($needed > $this->maxTotalLogEntries) {
            throw new BackendCapacityException('Requested log entries exceed the global entry bound.');
        }
        while ($needed > $this->maxTotalLogEntries - $this->totalLogEntries) {
            $before = $this->totalLogEntries;
            $this->reclaimLogSpace($now);
            if ($this->totalLogEntries >= $before) {
                throw new InvalidStoredStateException('Expired log reclamation made no progress.');
            }
        }
    }

    private function reclaimLogSpace(int $now): void
    {
        // Every retained log contains at least one entry. One expired log is
        // sufficient; ordinary expired buckets cannot release this budget.
        $expired = $this->logExpiry->expiredKey($now);
        if ($expired !== null) {
            $this->expiredRecord($expired, $now, true);
            $this->forget($expired);
            return;
        }
        // A still-active log can contain expired entries. Find one without a
        // global scan; reclaiming even a single entry suffices for admission.
        $expired = $this->logEntryExpiry->expiredKey($now);
        if ($expired === null) {
            throw new BackendCapacityException('No space for another sliding-window log entry.');
        }
        $record = $this->indexedRecord($expired);
        $record->assertTemporalBounds($now);
        if ($record->expiresAt <= $now) {
            throw new InvalidStoredStateException('Oldest-entry index references an invalid live log.');
        }
        $this->pruneLog($expired, $record, $now, null);
    }

    /**
     * Prune a live log, retaining its original full-recovery deadline.
     * A null policy means foreign-log reclamation via the oldest-entry
     * index; that path must find at least one due entry.
     */
    private function pruneLog(string $digest, Record $record, int $now, ?SlidingWindowLogPolicy $policy): WindowLog
    {
        $log = $record->value;
        if (!$log instanceof WindowLog) {
            throw new InvalidStoredStateException('Invalid sliding-window payload.');
        }
        // Both direct preparation and foreign reclamation have already
        // validated the observation and expiry bounds. All checks below
        // are O(1), before any mutation of the journal or global budget.
        $window = $record->expiresAt - $record->observedAt;
        $before = $log->entryCount();
        $used = $log->used();
        if ($before < 1 || $before > $window || $used < $before || $used > Limits::MAX
            || $log->needsEntry($record->observedAt)
            || ($policy !== null && ($window !== $policy->windowMilliseconds || $used > $policy->capacity))) {
            throw new InvalidStoredStateException('Active sliding-window record has inconsistent quota or deadline.');
        }
        $first = $log->firstTimestamp();
        if ($first < 0 || $first > $record->observedAt || $first <= $record->observedAt - $window) {
            throw new InvalidStoredStateException('Invalid oldest sliding-window observation.');
        }
        $cutoff = $now - $window;
        if ($first > $cutoff) {
            if ($policy === null) {
                throw new InvalidStoredStateException('Oldest-entry index references an unexpired log entry.');
            }
            return $log;
        }

        $log->expire($cutoff);
        $removed = $before - $log->entryCount();
        if ($removed > 0) {
            $this->totalLogEntries -= $removed;
            $this->logEntryExpiry->set($digest, $log->firstTimestamp() + $window);
        }
        return $log;
    }

    /** Prune physically retained entries before reserving room for a new timestamp. */
    private function prepareLog(string $digest, SlidingWindowLogPolicy $policy, ?Record $record, int $now, int $cost): bool
    {
        if ($record === null) {
            return $cost > 0;
        }
        $log = $this->pruneLog($digest, $record, $now, $policy);
        // pruneLog() proves that the last timestamp is observedAt.
        return $cost > 0 && $cost <= $policy->capacity - $log->used() && $record->observedAt !== $now;
    }

    public function consumeMany(RateLimitBatch $batch): CompositeRateLimitResult
    {
        $this->enter();
        try {
            if (count($batch->charges) > $this->maxBatchSize) {
                throw new BackendCapacityException('Requested batch exceeds the backend batch bound.');
            }
            $horizon = 0;
            foreach ($batch->charges as $charge) {
                Limits::cost($charge->cost, $charge->policy->capacity);
                $horizon = max($horizon, $this->horizon($charge->policy));
            }

            // One clock sample for the entire transaction. Planning is read-only
            // with respect to live quota; only expired state may be reclaimed.
            $now = $this->time($horizon);
            $snapshots = $plans = [];
            $retry = $neededKeys = $neededEntries = 0;
            foreach ($batch->charges as $index => $charge) {
                $policy = $charge->policy;
                $cost = $charge->cost;
                $digest = $charge->key->digest;
                [, $fingerprint, $record] = $this->prepareAt($charge->key, $policy, $now);
                $prepareDebit = $retry === 0;
                $addsEntry = $policy instanceof SlidingWindowLogPolicy
                    && $this->prepareLog($digest, $policy, $record, $now, $prepareDebit ? $cost : 0);
                [$snapshot, $delay, $next] = Transitions::evaluate($policy, $record, $fingerprint, $now, $cost, $prepareDebit);
                $snapshots[] = $snapshot;
                $retry = max($retry, $delay);
                if ($next === null) {
                    continue;
                }
                $plans[$index] = [$charge, $record, $next, $addsEntry];
                if ($record === null) {
                    ++$neededKeys;
                }
                if ($addsEntry) {
                    ++$neededEntries;
                }
            }

            if ($retry > 0) {
                // Earlier eligible charges have post-debit snapshots. Every
                // supported policy decreases whole remaining quota by exactly
                // the integer cost, and its active record's deadline is the
                // full-recovery instant. Recover the pre-debit view without
                // reevaluating a transition or allocating a journal/record.
                foreach ($plans as $index => [$charge, $record, $next]) {
                    $snapshot = $snapshots[$index];
                    $snapshots[$index] = new RateLimitSnapshot(
                        $snapshot->limit,
                        $snapshot->remaining + $charge->cost,
                        $record === null ? 0 : $record->expiresAt - $now,
                    );
                }
                return new CompositeRateLimitResult(false, $snapshots, $retry);
            }

            // Construct/validate the result and reserve all capacity before
            // mutating any live quota. Cleanup can only remove expired state.
            $result = new CompositeRateLimitResult(true, $snapshots, 0);
            $this->ensureSpace($now, $neededKeys);
            $this->ensureLogSpace($now, $neededEntries);
            foreach ($plans as [$charge, $record, $next, $addsEntry]) {
                $this->commitCharge($charge->key->digest, $record, $next, $charge->cost, $addsEntry);
            }
            return $result;
        } finally {
            $this->busy = false;
        }
    }

    private function commitCharge(string $digest, ?Record $previous, Record $next, int $cost, bool $addsEntry): void
    {
        // Admission already counted new entries at the shared observation.
        // Subsequent capacity reclamation cannot change a planned live
        // journal's tail: its expired prefix was pruned during preparation.
        // The owned index also needs no update for an unchanged deadline.
        $deadlineChanged = $previous?->expiresAt !== $next->expiresAt;
        if ($next->value instanceof WindowLog) {
            $next->value->append($next->observedAt, $cost);
            if ($addsEntry) {
                ++$this->totalLogEntries;
            }
            if ($deadlineChanged) {
                $this->logExpiry->set($digest, $next->expiresAt);
            }
            if ($previous === null) {
                $this->logEntryExpiry->set($digest, $next->expiresAt);
            }
        } elseif ($deadlineChanged) {
            $this->expiry->set($digest, $next->expiresAt);
        }
        $this->records[$digest] = $next;
        if ($previous === null && count($this->records) > $this->peakRecords) {
            $this->peakRecords = count($this->records);
        }
    }

    /**
     * Cost zero is the internal, non-debit inspection path only.
     * @return array{RateLimitSnapshot, int}
     */
    private function evaluate(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy, int $cost): array
    {
        $this->enter();
        try {
            [$now, $fingerprint, $record] = $this->prepare($key, $policy);
            if ($record === null && $cost > 0) {
                $this->ensureSpace($now);
            }
            $addsEntry = $policy instanceof SlidingWindowLogPolicy && $this->prepareLog($key->digest, $policy, $record, $now, $cost);
            if ($addsEntry) {
                $this->ensureLogSpace($now);
            }
            [$snapshot, $retry, $next] = Transitions::evaluate($policy, $record, $fingerprint, $now, $cost);
            if ($next !== null) {
                $this->commitCharge($key->digest, $record, $next, $cost, $addsEntry);
            }
            return [$snapshot, $retry];
        } finally {
            $this->busy = false;
        }
    }
}
