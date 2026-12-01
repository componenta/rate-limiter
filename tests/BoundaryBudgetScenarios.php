<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, PolicyMismatchException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy};
use Componenta\RateLimiter\RateLimitSnapshot;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

final class BoundaryBudgetScenarios
{
    private static int $checks = 0;

    public static function run(): int
    {
        self::$checks = 0;
        self::quotaVersusAdmission();
        self::maximumTime();
        return self::$checks;
    }

    private static function same(mixed $actual, mixed $expected): void
    {
        ++self::$checks;
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
        } elseif ($actual !== $expected) {
            throw new RuntimeException(sprintf('Expected %s, got %s', var_export($expected, true), var_export($actual, true)));
        }
    }

    /** @param class-string<Throwable> $type */
    private static function throws(string $type, callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            self::same($e::class, $type);
            return;
        }
        throw new RuntimeException('Expected ' . $type);
    }

    /** @return array{int, int, int} */
    private static function snapshot(RateLimitSnapshot $snapshot): array
    {
        return [$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds];
    }

    private static function quotaVersusAdmission(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 4, 1);
        $log = new SlidingWindowLogPolicy(4, 10);
        $fixed = new FixedWindowPolicy(1, 10);
        $a = BucketKey::from('quota', 'a');
        $b = BucketKey::from('quota', 'b');
        $c = BucketKey::from('quota', 'c');
        self::same(self::snapshot($backend->consume($a, $log, 1)->snapshot), [4, 3, 10]);
        self::same($backend->consume($b, $fixed, 1)->accepted, true);
        // A missing bucket is logically full, even though its creation would
        // exceed the key bound. Inspect is not an admission check.
        self::same(self::snapshot($backend->inspect($c, $fixed)), [1, 1, 0]);
        self::throws(BackendCapacityException::class, fn () => $backend->consume($c, $fixed, 1));
        $clock->ms = 1;
        // Positive quota can also coexist with an exhausted timestamp budget.
        self::same(self::snapshot($backend->inspect($a, $log)), [4, 3, 9]);
        self::throws(BackendCapacityException::class, fn () => $backend->consume($a, $log, 1));
        self::same(self::snapshot($backend->inspect($a, $log)), [4, 3, 9]);
        self::same(self::snapshot($backend->inspect($b, $fixed)), [1, 0, 9]);
        $clock->ms = 10;
        self::same($backend->consume($c, $fixed, 1)->accepted, true);
        self::same(self::snapshot($backend->consume($a, $log, 1)->snapshot), [4, 3, 10]);
    }

    private static function maximumTime(): void
    {
        $m = 4503599627370495;
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 4, 3);
        $long = new SlidingWindowLogPolicy(4, $m - 10);
        $a = BucketKey::from('extreme', 'a');
        $b = BucketKey::from('extreme', 'b');
        $c = BucketKey::from('extreme', 'c');
        $d = BucketKey::from('extreme', 'd');
        $short = new SlidingWindowLogPolicy(1, 1);
        $nine = new SlidingWindowLogPolicy(1, 9);
        $five = new SlidingWindowLogPolicy(1, 5);
        // The large window has a small entry bound because capacity is four.
        self::same($backend->consume($a, $long, 1)->snapshot->remaining, 3);
        $clock->ms = 5;
        self::same($backend->consume($a, $long, 1)->snapshot->remaining, 2);
        $clock->ms = 9;
        self::same($backend->consume($a, $long, 1)->snapshot->remaining, 1);
        $clock->ms = $m - 11;
        self::throws(BackendCapacityException::class, fn () => $backend->consume($b, $nine, 1));
        $clock->ms = $m - 10;
        // The foreign window is no longer usable as an incoming policy at this
        // instant. Its stored expiry timestamps are still valid for reclamation.
        self::throws(BackendFailureException::class, fn () => $backend->inspect($a, $long));
        self::same(self::snapshot($backend->consume($b, $nine, 1)->snapshot), [1, 0, 9]);
        self::same($backend->pruneExpired(4), 0);
        $clock->ms = $m - 6;
        self::throws(BackendCapacityException::class, fn () => $backend->consume($c, $five, 1));
        $clock->ms = $m - 5;
        self::same(self::snapshot($backend->consume($c, $five, 1)->snapshot), [1, 0, 5]);
        $clock->ms = $m - 2;
        self::throws(BackendCapacityException::class, fn () => $backend->consume($d, $short, 1));
        self::throws(PolicyMismatchException::class, fn () => $backend->reset($a, $short));
        $clock->ms = $m - 1;
        // Two full-expiry deadlines coincide. Reinitialize one key with a
        // different policy and ensure old indexes cannot remove the new bucket.
        self::same($backend->consume($a, $short, 1)->accepted, true);
        self::same($backend->pruneExpired(1), 1);
        self::same(self::snapshot($backend->inspect($a, $short)), [1, 0, 1]);
        self::same($backend->consume($d, $short, 1)->accepted, true);
        self::same($backend->pruneExpired(4), 0);
        $clock->ms = $m;
        self::same($backend->pruneExpired(4), 3);
        self::same($backend->pruneExpired(4), 0);
        $clock->ms = $m + 1;
        self::throws(BackendFailureException::class, fn () => $backend->pruneExpired(4));
        $clock->ms = $m;
        self::same($backend->pruneExpired(4), 0);
    }
}
