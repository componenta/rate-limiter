<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\PolicyMismatchException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class PolicyIdentityScenarios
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

    private static function mismatch(callable $operation): void
    {
        $caught = false;
        try {
            $operation();
        } catch (PolicyMismatchException) {
            $caught = true;
        }
        self::same($caught, true);
    }

    public static function run(): int
    {
        self::$checks = 0;
        // Each variant changes exactly one parameter, or only the algorithm.
        $cases = [
            [new FixedWindowPolicy(4, 20), new FixedWindowPolicy(4, 20), [
                new FixedWindowPolicy(5, 20), new FixedWindowPolicy(4, 21), new SlidingWindowLogPolicy(4, 20),
            ]],
            [new SlidingWindowLogPolicy(4, 20), new SlidingWindowLogPolicy(4, 20), [
                new SlidingWindowLogPolicy(5, 20), new SlidingWindowLogPolicy(4, 21), new FixedWindowPolicy(4, 20),
            ]],
            [new TokenBucketPolicy(4, 2, 10), new TokenBucketPolicy(4, 2, 10), [
                new TokenBucketPolicy(5, 2, 10), new TokenBucketPolicy(4, 3, 10), new TokenBucketPolicy(4, 2, 11),
                new TokenBucketPolicy(4, 4, 20), new FixedWindowPolicy(4, 20),
            ]],
        ];
        foreach ($cases as [$policy, $equivalent, $variants]) {
            foreach ($variants as $variant) {
                $clock = new TestClock();
                $backend = new InMemoryBackend($clock, 1, 25);
                $original = new RateLimiter('policy', $policy, $backend);
                $samePolicy = new RateLimiter('policy', $equivalent, $backend);
                $different = new RateLimiter('policy', $variant, $backend);

                self::same($original->consume('x', 2)->accepted, true);
                self::same($samePolicy->inspect('x')->remaining, 2);
                self::same($samePolicy->consume('x', 2)->accepted, true);
                self::same($original->inspect('x')->remaining, 0);
                // Conflict cannot clear, extend or spend the original quota.
                foreach ([0, 19] as $instant) {
                    $clock->ms = $instant;
                    $before = $original->inspect('x');
                    self::mismatch(fn () => $different->consume('x'));
                    self::mismatch(fn () => $different->inspect('x'));
                    self::mismatch(fn () => $different->reset('x'));
                    $after = $samePolicy->inspect('x');
                    self::same([$after->limit, $after->remaining, $after->resetAfterMilliseconds], [$before->limit, $before->remaining, $before->resetAfterMilliseconds]);
                    self::same($after->resetAfterMilliseconds, 20 - $instant);
                }
                // An expired key may be initialized with a different policy.
                $clock->ms = 20;
                $snapshot = $different->inspect('x');
                self::same([$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds], [$variant->capacity, $variant->capacity, 0]);
                self::same($different->consume('x', $variant->capacity)->accepted, true);
                self::mismatch(fn () => $original->reset('x'));
                self::same($different->inspect('x')->remaining, 0);
                $different->reset('x');
                self::same($original->inspect('x')->remaining, 4);
                self::same($original->consume('x')->accepted, true);
            }
        }
        return self::$checks;
    }
}
