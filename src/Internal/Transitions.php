<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

use Componenta\RateLimiter\Exception\InvalidStoredStateException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimitSnapshot;

/** @internal Transitions over exclusively owned state; no clock or I/O. */
final class Transitions
{
    /** @return array{RateLimitSnapshot, int, ?Record} */
    public static function evaluate(FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost): array
    {
        return match (true) {
            $policy instanceof FixedWindowPolicy => self::fixed($policy, $record, $fingerprint, $now, $cost),
            $policy instanceof SlidingWindowLogPolicy => self::sliding($policy, $record, $fingerprint, $now, $cost),
            default => self::token($policy, $record, $fingerprint, $now, $cost),
        };
    }

    /** @return array{RateLimitSnapshot, int, ?Record} */
    private static function fixed(FixedWindowPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost): array
    {
        $used = self::integerValue($record, 0);
        $remaining = $policy->capacity - $used;
        $accepted = $cost <= $remaining;
        $expiry = $record->expiresAt ?? $now + $policy->windowMilliseconds;
        if ($accepted) {
            $used += $cost;
        }
        $reset = $used === 0 ? 0 : $expiry - $now;
        $snapshot = new RateLimitSnapshot($policy->capacity, $policy->capacity - $used, $reset);
        return [$snapshot, $accepted ? 0 : $reset, $accepted && $cost > 0 ? new Record($fingerprint, $now, $expiry, $used) : null];
    }

    /** @return array{RateLimitSnapshot, int, ?Record} */
    private static function sliding(SlidingWindowLogPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost): array
    {
        $log = $record->value ?? new WindowLog();
        if (!$log instanceof WindowLog) {
            throw new InvalidStoredStateException('Invalid sliding-window payload.');
        }
        // The owning backend prunes the log and accounts for its entries before evaluation.
        $remaining = $policy->capacity - $log->used();
        $accepted = $cost <= $remaining;
        $expiry = $record->expiresAt ?? $now;
        $next = null;
        if ($accepted && $cost > 0) {
            $log->append($now, $cost);
            $expiry = $now + $policy->windowMilliseconds;
            $next = new Record($fingerprint, $now, $expiry, $log);
        }
        $reset = $expiry - $now;
        $retry = $accepted ? 0 : $log->retryAfter($cost - $remaining, $now, $policy->windowMilliseconds);
        return [new RateLimitSnapshot($policy->capacity, $policy->capacity - $log->used(), $reset), $retry, $next];
    }

    /** @return array{RateLimitSnapshot, int, ?Record} */
    private static function token(TokenBucketPolicy $policy, ?Record $record, string $fingerprint, int $now, int $cost): array
    {
        $period = $policy->refillPeriodMilliseconds;
        $rate = $policy->refillTokens;
        $maximum = $policy->capacity * $period;
        $credit = self::integerValue($record, $maximum);
        $elapsed = $now - ($record->observedAt ?? $now);
        $credit = $elapsed >= Limits::ceilDiv($maximum - $credit, $rate) ? $maximum : $credit + $elapsed * $rate;
        $charge = $cost * $period;
        $accepted = $charge <= $credit;
        if ($accepted) {
            $credit -= $charge;
        }
        $reset = Limits::ceilDiv($maximum - $credit, $rate);
        $retry = $accepted ? 0 : Limits::ceilDiv($charge - $credit, $rate);
        $snapshot = new RateLimitSnapshot($policy->capacity, intdiv($credit, $period), $reset);
        return [$snapshot, $retry, $accepted && $cost > 0 ? new Record($fingerprint, $now, $now + $reset, $credit) : null];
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
