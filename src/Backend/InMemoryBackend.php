<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Backend;

use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, ClockRegressionException, PolicyMismatchException, UnsupportedPolicyException};
use Componenta\RateLimiter\Internal\{ExpiryIndex, Limits, Record, Transitions};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimitBackendInterface;
use Componenta\RateLimiter\RateLimitResult;
use Componenta\RateLimiter\RateLimitSnapshot;
use DateTimeImmutable;
use LogicException;
use Psr\Clock\ClockInterface;
use Throwable;

/** Bounded, process-local backend. Does not share quota across workers. */
final class InMemoryBackend implements RateLimitBackendInterface
{
    /** @var array<string, Record> */
    private array $records = [];
    private readonly ExpiryIndex $expiry;
    private int $highWater = 0;
    private bool $busy = false;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly int $maxKeys,
        private readonly int $maxLogEntries,
    ) {
        Limits::positive($maxKeys, 'maxKeys');
        Limits::positive($maxLogEntries, 'maxLogEntries');
        $this->expiry = new ExpiryIndex();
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

    public function consume(BucketKey $key, FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy, int $cost): RateLimitResult
    {
        Limits::cost($cost, $policy->capacity);
        [$snapshot, $retry] = $this->evaluate($key, $policy, $cost);
        return new RateLimitResult($retry === 0, $snapshot, $retry);
    }

    public function inspect(BucketKey $key, FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy): RateLimitSnapshot
    {
        return $this->evaluate($key, $policy, 0)[0];
    }

    public function reset(BucketKey $key, FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy): void
    {
        $this->enter();
        try {
            $this->prepare($key, $policy);
            $this->forget($key->digest);
        } finally {
            $this->busy = false;
        }
    }

    private function enter(): void
    {
        if ($this->busy) {
            throw new BackendFailureException('Reentrant or overlapping memory backend operation.');
        }
        $this->busy = true;
    }

    /** @return array{int, string, ?Record} */
    private function prepare(BucketKey $key, FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy): array
    {
        if ($policy instanceof SlidingWindowLogPolicy && min($policy->capacity, $policy->windowMilliseconds) > $this->maxLogEntries) {
            throw new UnsupportedPolicyException('Sliding-window log exceeds the configured entry bound.');
        }
        $horizon = $policy instanceof TokenBucketPolicy
            ? Limits::ceilDiv($policy->capacity * $policy->refillPeriodMilliseconds, $policy->refillTokens)
            : $policy->windowMilliseconds;
        $now = $this->time($horizon);
        $fingerprint = $policy->fingerprint;
        $record = $this->records[$key->digest] ?? null;
        if ($record !== null && $record->expiresAt <= $now) {
            $this->forget($key->digest);
            $record = null;
        }
        if ($record !== null && $record->fingerprint !== $fingerprint) {
            throw new PolicyMismatchException('Active bucket uses another policy.');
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
        unset($this->records[$digest]);
        $this->expiry->remove($digest);
    }

    private function ensureSpace(int $now): void
    {
        if (count($this->records) < $this->maxKeys) {
            return;
        }
        $expired = $this->expiry->expiredKey($now);
        if ($expired === null) {
            throw new BackendCapacityException('No space for another active bucket.');
        }
        // One expired bucket is enough for the new insertion. Reclaim others
        // lazily so even simultaneous expiry cannot require a bulk sweep.
        $this->forget($expired);
    }

    /**
     * Cost zero is the internal, non-debit inspection path only.
     * @return array{RateLimitSnapshot, int}
     */
    private function evaluate(BucketKey $key, FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy, int $cost): array
    {
        $this->enter();
        try {
            [$now, $fingerprint, $record] = $this->prepare($key, $policy);
            if ($record === null && $cost > 0) {
                $this->ensureSpace($now);
            }
            [$snapshot, $retry, $next] = Transitions::evaluate($policy, $record, $fingerprint, $now, $cost);
            if ($next !== null) {
                $this->records[$key->digest] = $next;
                $this->expiry->set($key->digest, $next->expiresAt);
            }
            return [$snapshot, $retry];
        } finally {
            $this->busy = false;
        }
    }
}
