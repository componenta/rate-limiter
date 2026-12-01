<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use Componenta\RateLimiter\RateLimitSnapshot;
use PHPUnit\Framework\Assert;
use RuntimeException;

/** Exhaustive short traces: test the promised delays through actual public operations. */
final class RetryBoundaryScenarios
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

    /** @return array{int, int, int} */
    private static function snapshot(RateLimitSnapshot $snapshot): array
    {
        return [$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds];
    }

    public static function run(): int
    {
        return self::runPolicies(false) + self::runPolicies(true);
    }

    public static function runPolicies(bool $extended): int
    {
        self::$checks = 0;
        $policies = [];
        for ($capacity = 1; $capacity <= 3; ++$capacity) {
            for ($period = 1; $period <= 4; ++$period) {
                if ($extended) {
                    $policies[] = new SlidingWindowCounterPolicy($capacity, $period);
                } else {
                    $policies[] = new FixedWindowPolicy($capacity, $period);
                    $policies[] = new SlidingWindowLogPolicy($capacity, $period);
                }
                for ($rate = 1; $rate <= 3; ++$rate) {
                    $policies[] = $extended ? new GcraPolicy($capacity, $rate, $period) : new TokenBucketPolicy($capacity, $rate, $period);
                }
            }
        }
        foreach ($policies as $policy) {
            $capacity = $policy->capacity;
            $pairs = [];
            for ($elapsed = 0; $elapsed <= 2; ++$elapsed) {
                for ($cost = 1; $cost <= $capacity; ++$cost) {
                    $pairs[] = [$elapsed, $cost];
                }
            }
            foreach ($pairs as $a) {
                foreach ($pairs as $b) {
                    foreach ($pairs as $c) {
                        $clock = new TestClock();
                        $limiter = new RateLimiter('retry-boundary', $policy, new InMemoryBackend($clock, 1, 4));
                        foreach ([$a, $b] as [$elapsed, $cost]) {
                            $clock->ms += $elapsed;
                            $limiter->consume('x', $cost);
                        }
                        [$elapsed, $cost] = $c;
                        $clock->ms += $elapsed;
                        $before = $limiter->inspect('x');
                        $result = $limiter->consume('x', $cost);
                        self::same($result->accepted, $before->remaining >= $cost);
                        if (!$result->accepted) {
                            self::same(self::snapshot($result->snapshot), self::snapshot($before));
                            $clock->ms += $result->retryAfterMilliseconds - 1;
                            $early = $limiter->consume('x', $cost);
                            self::same([$early->accepted, $early->retryAfterMilliseconds], [false, 1]);
                            ++$clock->ms;
                            $result = $limiter->consume('x', $cost);
                            self::same($result->accepted, true);
                        }
                        $clock->ms += $result->snapshot->resetAfterMilliseconds - 1;
                        self::same($limiter->inspect('x')->remaining < $capacity, true);
                        ++$clock->ms;
                        self::same(self::snapshot($limiter->inspect('x')), [$capacity, $capacity, 0]);
                    }
                }
            }
        }
        return self::$checks;
    }
}
