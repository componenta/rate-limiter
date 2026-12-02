<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

use Componenta\RateLimiter\Exception\InvalidStoredStateException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimitSnapshot;

/** @internal Plan transitions over exclusively owned state; no debit, clock or I/O. */
final class Transitions
{
    /**
     * When a batch already denies, compute the unchanged snapshot and the
     * requested cost's retry without constructing a speculative debit.
     * @return array{RateLimitSnapshot, int, ?Record}
     */
    public static function evaluate(FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost, bool $prepareDebit = true): array
    {
        return match (true) {
            $policy instanceof FixedWindowPolicy => self::fixed($policy, $record, $fingerprint, $now, $cost, $prepareDebit),
            $policy instanceof SlidingWindowLogPolicy => self::sliding($policy, $record, $fingerprint, $now, $cost, $prepareDebit),
            $policy instanceof SlidingWindowCounterPolicy => self::counter($policy, $record, $fingerprint, $now, $cost, $prepareDebit),
            $policy instanceof GcraPolicy => self::gcra($policy, $record, $fingerprint, $now, $cost, $prepareDebit),
            default => self::token($policy, $record, $fingerprint, $now, $cost, $prepareDebit),
        };
    }

    /** @return array{RateLimitSnapshot, int, ?Record} */
    private static function fixed(FixedWindowPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost, bool $prepareDebit): array
    {
        $used = self::integerValue($record, 0);
        $expiry = $record->expiresAt ?? $now + $policy->windowMilliseconds;
        if ($record !== null) {
            $start = $expiry - $policy->windowMilliseconds;
            if ($used < 1 || $used > $policy->capacity || $start < 0 || $start > $record->observedAt
                || ($used === 1 && $start < $record->observedAt)) {
                throw new InvalidStoredStateException('Invalid fixed-window quota or deadline.');
            }
        }
        $remaining = $policy->capacity - $used;
        $accepted = $cost <= $remaining;
        $debit = $accepted && $prepareDebit && $cost > 0;
        if ($debit) {
            $used += $cost;
        }
        $reset = $used === 0 ? 0 : $expiry - $now;
        $snapshot = new RateLimitSnapshot($policy->capacity, $policy->capacity - $used, $reset);
        return [$snapshot, $accepted ? 0 : $reset, $debit ? new Record($fingerprint, $now, $expiry, $used) : null];
    }

    /** @return array{RateLimitSnapshot, int, ?Record} */
    private static function sliding(SlidingWindowLogPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost, bool $prepareDebit): array
    {
        if ($record === null) {
            // An absent bucket is full. Inspection and a denied batch do
            // not need an empty journal merely to describe that quota.
            $debit = $prepareDebit ? $cost : 0;
            $reset = $debit > 0 ? $policy->windowMilliseconds : 0;
            return [new RateLimitSnapshot($policy->capacity, $policy->capacity - $debit, $reset), 0,
                $debit > 0 ? new Record($fingerprint, $now, $now + $reset, new WindowLog()) : null];
        }
        $log = $record->value;
        if (!$log instanceof WindowLog) {
            throw new InvalidStoredStateException('Invalid sliding-window payload.');
        }
        // The owning backend prunes the log and accounts for its entries before evaluation.
        $remaining = $policy->capacity - $log->used();
        $accepted = $cost <= $remaining;
        $expiry = $record->expiresAt;
        $next = null;
        if ($accepted && $prepareDebit && $cost > 0) {
            // The backend appends only after all quota and resource checks.
            $remaining -= $cost;
            $expiry = $now + $policy->windowMilliseconds;
            $next = new Record($fingerprint, $now, $expiry, $log);
        }
        $reset = $expiry - $now;
        $retry = $accepted ? 0 : $log->retryAfter($cost - $remaining, $now, $policy->windowMilliseconds);
        return [new RateLimitSnapshot($policy->capacity, $remaining, $reset), $retry, $next];
    }

    /** @return array{RateLimitSnapshot, int, ?Record} */
    private static function token(TokenBucketPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost, bool $prepareDebit): array
    {
        $period = $policy->refillPeriodMilliseconds;
        $rate = $policy->refillTokens;
        $maximum = $policy->capacity * $period;
        $credit = self::integerValue($record, $maximum);
        $reset = 0;
        if ($record !== null) {
            if ($credit < 0 || $credit > $maximum - $period
                || $record->expiresAt - $record->observedAt !== Limits::ceilDiv($maximum - $credit, $rate)) {
                throw new InvalidStoredStateException('Invalid token-bucket credit or deadline.');
            }
            // The owning backend admits only active, temporally valid records.
            // Elapsed * rate is strictly below the stored debt, hence exact.
            $credit += ($now - $record->observedAt) * $rate;
            $reset = $record->expiresAt - $now;
        }
        $charge = $cost * $period;
        $accepted = $charge <= $credit;
        $debit = $accepted && $prepareDebit && $cost > 0;
        if ($debit) {
            $credit -= $charge;
            $reset = Limits::ceilDiv($maximum - $credit, $rate);
        }
        $retry = $accepted ? 0 : Limits::ceilDiv($charge - $credit, $rate);
        $snapshot = new RateLimitSnapshot($policy->capacity, intdiv($credit, $period), $reset);
        return [$snapshot, $retry, $debit ? new Record($fingerprint, $now, $now + $reset, $credit) : null];
    }

    /** @return array{RateLimitSnapshot, int, ?Record} */
    private static function counter(SlidingWindowCounterPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost, bool $prepareDebit): array
    {
        $window = $policy->windowMilliseconds;
        $maximum = $policy->capacity * $window;
        $previous = $current = 0;
        if ($record !== null) {
            $counters = $record->value;
            if (!$counters instanceof WindowCounters) {
                throw new InvalidStoredStateException('Invalid sliding-window counter payload.');
            }
            $boundaryAtObservation = $window - $record->observedAt % $window;
            if ($counters->previous < 0 || $counters->previous > $policy->capacity
                || $counters->current < 1 || $counters->current > $policy->capacity
                || ($counters->previous > 0 && $record->observedAt < $window)
                || $counters->previous * $boundaryAtObservation > ($policy->capacity - $counters->current) * $window
                || $record->expiresAt - $record->observedAt !== $boundaryAtObservation + $window) {
                throw new InvalidStoredStateException('Invalid sliding-window counter quota or deadline.');
            }
            // The validated deadline is the end of the following window.
            // Active records can only be in the original or next window.
            $reset = $record->expiresAt - $now;
            if ($reset > $window) {
                $previous = $counters->previous;
                $current = $counters->current;
                $untilBoundary = $reset - $window;
            } else {
                $previous = $counters->current;
                $untilBoundary = $reset;
            }
        } else {
            $untilBoundary = $window - $now % $window;
        }

        // Represent the estimate as an exact numerator in units of 1/window.
        // Each live count is bounded by capacity; admission bounds the sum.
        $used = $current * $window + $previous * $untilBoundary;
        $charge = $cost * $window;
        $deficit = $charge - ($maximum - $used);
        $accepted = $deficit <= 0;
        $retry = 0;
        $debit = $accepted && $prepareDebit && $cost > 0;
        if ($debit) {
            $current += $cost;
            $used += $charge;
        } elseif (!$accepted) {
            // Recover linearly until the next boundary, then the current
            // counter becomes the previous counter and decays to zero.
            $firstRecovery = $previous * $untilBoundary;
            $retry = $deficit <= $firstRecovery
                ? Limits::ceilDiv($deficit, $previous)
                : $untilBoundary + Limits::ceilDiv($deficit - $firstRecovery, $current);
        }

        $reset = $current > 0 ? $untilBoundary + $window : ($previous > 0 ? $untilBoundary : 0);
        $snapshot = new RateLimitSnapshot($policy->capacity, intdiv($maximum - $used, $window), $reset);
        return [$snapshot, $retry, $debit
            ? new Record($fingerprint, $now, $now + $reset, new WindowCounters($previous, $current))
            : null];
    }

    /** @return array{RateLimitSnapshot, int, ?Record} */
    private static function gcra(GcraPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost, bool $prepareDebit): array
    {
        $period = $policy->refillPeriodMilliseconds;
        $rate = $policy->refillTokens;
        $maximum = $policy->capacity * $period;
        // TAT is represented by its nonnegative scaled lead over observedAt.
        // Never multiply an absolute Unix timestamp by the rate.
        $lead = self::integerValue($record, 0);
        $reset = 0;
        if ($record !== null) {
            if ($lead < $period || $lead > $maximum
                || $record->expiresAt - $record->observedAt !== Limits::ceilDiv($lead, $rate)) {
                throw new InvalidStoredStateException('Invalid GCRA lead or deadline.');
            }
            $lead -= ($now - $record->observedAt) * $rate;
            $reset = $record->expiresAt - $now;
        }
        $charge = $cost * $period;
        $accepted = $charge <= $maximum - $lead;
        $retry = $accepted ? 0 : Limits::ceilDiv($charge - ($maximum - $lead), $rate);
        $debit = $accepted && $prepareDebit && $cost > 0;
        if ($debit) {
            $lead += $charge;
            $reset = Limits::ceilDiv($lead, $rate);
        }
        $snapshot = new RateLimitSnapshot($policy->capacity, intdiv($maximum - $lead, $period), $reset);
        return [$snapshot, $retry, $debit ? new Record($fingerprint, $now, $now + $reset, $lead) : null];
    }

    private static function integerValue(?Record $record, int $default): int
    {
        $value = $record->value ?? $default;
        if (!is_int($value)) {
            throw new InvalidStoredStateException('Invalid integer payload.');
        }
        return $value;
    }
}
