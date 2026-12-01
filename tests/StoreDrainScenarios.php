<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendCapacityException, ClockRegressionException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

final class StoreDrainScenarios
{
    public static function run(): int
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 3, 4);
        $fixed = new FixedWindowPolicy(1, 10);
        $token = new TokenBucketPolicy(1, 1, 10);
        $log = new SlidingWindowLogPolicy(3, 10);
        $a = BucketKey::from('drain', 'a');
        $b = BucketKey::from('drain', 'b');
        $c = BucketKey::from('drain', 'c');
        $d = BucketKey::from('drain', 'd');
        $f = BucketKey::from('drain', 'fixed');
        $t = BucketKey::from('drain', 'token');
        $checks = 0;
        for ($cycle = 0; $cycle < 3; ++$cycle) {
            self::same($backend->consume($f, $fixed, 1)->accepted, true);
            self::same($backend->consume($t, $token, 1)->accepted, true);
            self::same($backend->consume($a, $log, 1)->accepted, true);
            self::same($backend->consume($b, $log, 1)->accepted, true);
            ++$clock->ms;
            self::same($backend->consume($a, $log, 1)->snapshot->remaining, 1);
            self::same($backend->consume($b, $log, 1)->snapshot->remaining, 1);
            self::same($backend->consume($a, $log, 1)->snapshot->remaining, 0);
            // The rolling indexes become empty, while ordinary quota is active.
            $backend->reset($a, $log);
            $backend->reset($b, $log);
            self::same($backend->inspect($f, $fixed)->remaining, 0);
            self::same($backend->inspect($t, $token)->remaining, 0);
            self::same($backend->consume($c, $log, 1)->accepted, true);
            self::same($backend->consume($d, $log, 1)->accepted, true);
            ++$clock->ms;
            self::same($backend->consume($c, $log, 1)->snapshot->remaining, 1);
            self::same($backend->consume($d, $log, 1)->snapshot->remaining, 1);
            ++$clock->ms;
            self::throws(BackendCapacityException::class, fn () => $backend->consume($c, $log, 1));
            // Drain everything in bounded batches, then reuse the same backend.
            $clock->ms += 10;
            self::same($backend->pruneExpired(2), 2);
            self::same($backend->pruneExpired(4), 2);
            self::same($backend->pruneExpired(4), 0);
            --$clock->ms;
            self::throws(ClockRegressionException::class, fn () => $backend->pruneExpired(1));
            ++$clock->ms;
            self::same($backend->inspect($f, $fixed)->remaining, 1);
            self::same($backend->inspect($t, $token)->remaining, 1);
            self::same($backend->inspect($c, $log)->remaining, 3);
            self::same($backend->inspect($d, $log)->remaining, 3);
            $checks += 22;
        }
        return $checks;
    }

    private static function same(mixed $actual, mixed $expected): void
    {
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
}
