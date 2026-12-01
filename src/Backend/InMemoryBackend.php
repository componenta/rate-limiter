<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Backend;

use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, ClockRegressionException, PolicyMismatchException, UnsupportedPolicyException};
use Componenta\RateLimiter\Internal\{Limits, Record, Transitions};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimitBackendInterface;
use Componenta\RateLimiter\RateLimitResult;
use Componenta\RateLimiter\RateLimitSnapshot;
use Psr\Clock\ClockInterface;
use Throwable;

/** Bounded, process-local backend. Does not share quota across workers. */
final class InMemoryBackend implements RateLimitBackendInterface
{
    /** @var array<string, Record> */
    private array $records = [];
    // A conservative lower bound on the next expiry. Stale earlier bounds are safe.
    private int $nextSweepAt = 0;
    private int $highWater = 0;
    private bool $busy = false;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly int $maxKeys,
        private readonly int $maxLogEntries,
    ) {
        Limits::positive($maxKeys, 'maxKeys');
        Limits::positive($maxLogEntries, 'maxLogEntries');
    }

    private function __clone(): void
    {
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
            unset($this->records[$key->digest]);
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
        $fingerprint = hash('sha256', match (true) {
            $policy instanceof FixedWindowPolicy => "v1|fixed-window|{$policy->capacity}|{$policy->windowMilliseconds}",
            $policy instanceof SlidingWindowLogPolicy => "v1|sliding-window-log|{$policy->capacity}|{$policy->windowMilliseconds}",
            default => "v1|token-bucket|{$policy->capacity}|{$policy->refillTokens}|{$policy->refillPeriodMilliseconds}",
        });
        $record = $this->records[$key->digest] ?? null;
        if ($record !== null && $record->expiresAt <= $now) {
            unset($this->records[$key->digest]);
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

    private function ensureSpace(int $now): void
    {
        if (count($this->records) < $this->maxKeys) {
            return;
        }
        if ($now >= $this->nextSweepAt) {
            $this->nextSweepAt = Limits::MAX;
            foreach ($this->records as $digest => $record) {
                if ($record->expiresAt <= $now) {
                    unset($this->records[$digest]);
                } else {
                    $this->nextSweepAt = min($this->nextSweepAt, $record->expiresAt);
                }
            }
        }
        if (count($this->records) >= $this->maxKeys) {
            throw new BackendCapacityException('No space for another active bucket.');
        }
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
                $this->nextSweepAt = min($this->nextSweepAt, $next->expiresAt);
            }
            return [$snapshot, $retry];
        } finally {
            $this->busy = false;
        }
    }
}
