<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, ClockRegressionException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

final class ResourceBudgetScenarios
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

    public static function run(): int
    {
        self::$checks = 0;
        self::budget();
        self::reclamation();
        self::cleanup();
        return self::$checks;
    }

    public static function budget(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 10, 2);
        $limiter = new RateLimiter('log', new SlidingWindowLogPolicy(10, 10), $backend);
        $fixed = new RateLimiter('fixed', new FixedWindowPolicy(1, 1), $backend);
        self::same($limiter->consume('a', 2)->accepted, true);
        self::same($limiter->consume('b', 10)->accepted, true);
        // Coalescing an existing timestamp and normal quota denial need no new slot.
        self::same($limiter->consume('a', 3)->accepted, true);
        $denied = $limiter->consume('b');
        self::same([$denied->accepted, $denied->retryAfterMilliseconds], [false, 10]);
        self::throws(BackendCapacityException::class, fn () => $limiter->consume('c'));
        self::same($limiter->inspect('c')->remaining, 10);
        $clock->ms = 1;
        self::throws(BackendCapacityException::class, fn () => $limiter->consume('a'));
        self::same($limiter->inspect('a')->remaining, 5);
        self::same($limiter->inspect('b')->remaining, 0);
        // The global log budget does not affect non-log policies.
        self::same($fixed->consume('x')->accepted, true);
        $limiter->reset('b');
        $limiter->reset('b');
        self::same($limiter->consume('a')->accepted, true);
        self::same($limiter->inspect('a')->remaining, 4);
        // Partially expire the first timestamp, then reuse the freed slot.
        $clock->ms = 10;
        self::same($limiter->consume('a')->snapshot->remaining, 8);
        self::throws(BackendCapacityException::class, fn () => $limiter->consume('c'));
        $clock->ms = 11;
        self::same($limiter->inspect('a')->remaining, 9);
        self::same($limiter->consume('c')->accepted, true);
        $limiter->reset('a');
        self::same($limiter->consume('d')->accepted, true);
        self::throws(BackendCapacityException::class, fn () => $limiter->consume('e'));
    }

    public static function reclamation(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 3, 1);
        $fixed = new RateLimiter('fixed', new FixedWindowPolicy(1, 1), $backend);
        $limiter = new RateLimiter('log', new SlidingWindowLogPolicy(3, 3), $backend);
        $fixed->consume('x');
        $limiter->consume('a');
        $clock->ms = 3;
        // An earlier ordinary expiry must not obscure an expired log.
        self::same($limiter->consume('b')->accepted, true);
        self::same($backend->pruneExpired(1), 1);
        self::same($backend->pruneExpired(1), 0);
        self::same($limiter->inspect('b')->remaining, 2);
        $clock->ms = 6;
        // Logical expiry on the addressed key also releases the budget.
        self::same($limiter->consume('b')->snapshot->remaining, 2);
        self::throws(BackendCapacityException::class, fn () => $limiter->consume('c'));
        $clock->ms = 9;
        self::same($limiter->inspect('b')->remaining, 3);
        self::same($limiter->consume('c')->accepted, true);

        // Under simultaneous key and entry pressure, ordinary expiry is reclaimed first.
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 3, 1);
        $fixed = new RateLimiter('fixed', new FixedWindowPolicy(1, 1), $backend);
        $limiter = new RateLimiter('log', new SlidingWindowLogPolicy(3, 3), $backend);
        $fixed->consume('x');
        $limiter->consume('a');
        $clock->ms = 3;
        self::same($limiter->consume('b')->accepted, true);
        self::same($backend->pruneExpired(2), 0);
        self::same($fixed->consume('y')->accepted, true);
        self::throws(BackendCapacityException::class, fn () => $fixed->consume('z'));

        // Conversely, an earlier log expiry releases both budgets at once.
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 3, 1);
        $fixed = new RateLimiter('fixed', new FixedWindowPolicy(1, 4), $backend);
        $limiter = new RateLimiter('log', new SlidingWindowLogPolicy(3, 3), $backend);
        $fixed->consume('x');
        $limiter->consume('a');
        $clock->ms = 4;
        self::same($limiter->consume('b')->accepted, true);
        self::same($backend->pruneExpired(2), 1);
        self::same($backend->pruneExpired(2), 0);
        self::same($limiter->inspect('b')->remaining, 2);
    }

    public static function cleanup(): void
    {
        $clock = new TestClock();
        foreach ([PHP_INT_MIN, -1, 0, 4503599627370496, PHP_INT_MAX] as $invalid) {
            self::throws(InvalidArgumentException::class, fn () => new InMemoryBackend($clock, 1, 1, $invalid));
        }
        $backend = new InMemoryBackend($clock, 4, 4, 4);
        $fixed = new RateLimiter('fixed', new FixedWindowPolicy(1, 3), $backend);
        $token = new RateLimiter('token', new TokenBucketPolicy(1, 1, 5), $backend);
        $log = new RateLimiter('log', new SlidingWindowLogPolicy(4, 2), $backend);
        $fixed->consume('x');
        $token->consume('x');
        $log->consume('x');
        $log->consume('y');
        $calls = $clock->calls;
        foreach ([0, -1, PHP_INT_MAX] as $invalid) {
            self::throws(InvalidArgumentException::class, fn () => $backend->pruneExpired($invalid));
        }
        self::same($clock->calls, $calls);
        $clock->ms = 2;
        self::same($backend->pruneExpired(1), 1);
        self::same($clock->calls, $calls + 1);
        self::same($backend->pruneExpired(1), 1);
        self::same($backend->pruneExpired(1), 0);
        self::same($fixed->inspect('x')->remaining, 0);
        self::same($token->inspect('x')->remaining, 0);
        $clock->ms = 3;
        self::same($backend->pruneExpired(4), 1);
        $clock->ms = 2;
        self::throws(ClockRegressionException::class, fn () => $backend->pruneExpired(1));
        $clock->ms = 5;
        $clock->fail = true;
        self::throws(BackendFailureException::class, fn () => $backend->pruneExpired(1));
        $clock->fail = false;
        self::same($backend->pruneExpired(4), 1);
        self::same($backend->pruneExpired(4), 0);
        // Cleanup uses no recovery horizon and can run at the last representable instant.
        $clock->ms = 4503599627370495;
        self::same($backend->pruneExpired(1), 0);
    }
}
