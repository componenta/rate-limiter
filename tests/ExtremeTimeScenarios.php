<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\BackendFailureException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class ExtremeTimeScenarios
{
    private static int $checks = 0;

    private static function same(mixed $actual, mixed $expected): void
    {
        ++self::$checks;
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
        } elseif ($actual !== $expected) {
            throw new RuntimeException(sprintf('Expected %s, got %s', var_export($expected, true), var_export($actual, true)));
        }
    }

    public static function run(): int
    {
        self::$checks = 0;
        self::tokenVectors();
        self::timeBounds();
        return self::$checks;
    }

    private static function tokenVectors(): void
    {
        $m = 4503599627370495;
        // Expected vectors computed with independent exact rational token balances
        // (Python Fraction), not by calling the PHP implementation.
        // Each row is [absolute ms, cost (0 = inspect), [accepted, remaining, reset, retry]].
        $cases = [
            // Scaled capacity is exactly 2^52-1; the rate is just below one token/ms.
            [67108863, 67108864, 67108865, [
                [0, 67108863, [true, 0, 67108864, 0]],
                [1, 1, [false, 0, 67108863, 1]],
                [2, 1, [true, 0, 67108863, 0]],
                [2, 0, [null, 0, 67108863, 0]],
                [67108863, 67108863, [false, 67108861, 2, 2]],
                [67108864, 67108863, [false, 67108862, 1, 1]],
                [67108865, 67108863, [true, 0, 67108864, 0]],
                [$m - 67108864, 0, [null, 67108863, 0, 0]],
                [$m - 67108864, 67108863, [true, 0, 67108864, 0]],
            ]],
            // A very slow fractional refill, including the last usable instant.
            [1, 3, $m, [
                [0, 1, [true, 0, 1501199875790165, 0]],
                [0, 1, [false, 0, 1501199875790165, 1501199875790165]],
                [1501199875790164, 1, [false, 0, 1, 1]],
                [1501199875790165, 1, [true, 0, 1501199875790165, 0]],
                [1501199875790165, 0, [null, 0, 1501199875790165, 0]],
                [3002399751580329, 1, [false, 0, 1, 1]],
                [3002399751580330, 1, [true, 0, 1501199875790165, 0]],
            ]],
            // A nearly maximal rate and capacity at extreme Unix timestamps.
            [$m, $m - 1, 1, [
                [$m - 10, $m, [true, 0, 2, 0]],
                [$m - 10, 1, [false, 0, 2, 1]],
                [$m - 9, $m, [false, $m - 1, 1, 1]],
                [$m - 9, $m - 1, [true, 0, 2, 0]],
                [$m - 8, $m, [false, $m - 1, 1, 1]],
                [$m - 7, $m, [true, 0, 2, 0]],
                [$m - 6, $m, [false, $m - 1, 1, 1]],
                [$m - 2, 0, [null, $m, 0, 0]],
                [$m - 2, $m, [true, 0, 2, 0]],
            ]],
            [3, 1501199875790164, 1501199875790165, [
                [$m - 20, 3, [true, 0, 4, 0]],
                [$m - 19, 1, [false, 0, 3, 1]],
                [$m - 18, 1, [true, 0, 3, 0]],
                [$m - 17, 1, [true, 0, 3, 0]],
                [$m - 16, 3, [false, 1, 2, 2]],
                [$m - 15, 0, [null, 2, 1, 0]],
                [$m - 4, 3, [true, 0, 4, 0]],
            ]],
            // A naive elapsed*rate product overflows PHP int; expired quota is full.
            [$m, $m, 1, [
                [0, $m, [true, 0, 1, 0]],
                [$m - 1, 0, [null, $m, 0, 0]],
                [$m - 1, $m, [true, 0, 1, 0]],
                [$m - 1, 1, [false, 0, 1, 1]],
            ]],
        ];
        foreach ($cases as [$capacity, $rate, $period, $trace]) {
            $clock = new TestClock();
            $limiter = new RateLimiter('extreme', new TokenBucketPolicy($capacity, $rate, $period), new InMemoryBackend($clock, 1, 1));
            foreach ($trace as [$time, $cost, $expected]) {
                $clock->ms = $time;
                if ($cost === 0) {
                    $snapshot = $limiter->inspect('x');
                    $actual = [null, $snapshot->remaining, $snapshot->resetAfterMilliseconds, 0];
                } else {
                    $result = $limiter->consume('x', $cost);
                    $actual = [$result->accepted, $result->snapshot->remaining, $result->snapshot->resetAfterMilliseconds, $result->retryAfterMilliseconds];
                    $snapshot = $result->snapshot;
                }
                self::same($actual, $expected);
                self::same($snapshot->limit, $capacity);
            }
        }
    }

    private static function timeBounds(): void
    {
        $m = 4503599627370495;
        // All five policies have a recovery horizon of 2 ms.
        foreach ([new FixedWindowPolicy(1, 2), new SlidingWindowLogPolicy(1, 2), new TokenBucketPolicy(1, 1, 2),
            new SlidingWindowCounterPolicy(1, 1), new GcraPolicy(1, 1, 2)] as $policy) {
            $clock = new TestClock();
            $limiter = new RateLimiter('bound', $policy, new InMemoryBackend($clock, 1, 1));
            $clock->ms = $m - 4;
            self::same($limiter->consume('x')->accepted, true);
            $clock->ms = $m - 3;
            $result = $limiter->consume('x');
            self::same([$result->accepted, $result->retryAfterMilliseconds], [false, 1]);
            $clock->ms = $m - 2;
            self::same($limiter->consume('x')->accepted, true);
            foreach ([$m - 1, $m, $m + 1, PHP_INT_MAX] as $invalidTime) {
                $clock->ms = $invalidTime;
                foreach ([fn () => $limiter->consume('x'), fn () => $limiter->inspect('x'), fn () => $limiter->reset('x')] as $operation) {
                    $failure = null;
                    try {
                        $operation();
                    } catch (BackendFailureException $e) {
                        $failure = $e::class;
                    }
                    self::same($failure, BackendFailureException::class);
                }
            }
            // Invalid clock observations do not spend, clear or poison active state.
            $clock->ms = $m - 2;
            $snapshot = $limiter->inspect('x');
            self::same([$snapshot->remaining, $snapshot->resetAfterMilliseconds], [0, 2]);
            self::same($limiter->consume('x')->accepted, false);
        }
    }
}
