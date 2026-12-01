<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\BackendCapacityException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy};
use Componenta\RateLimiter\RateLimiter;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class ForeignExpiryScenarios
{
    private static int $checks = 0;

    public static function run(): int
    {
        self::$checks = 0;
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 5, 3);
        $short = new RateLimiter('short', new SlidingWindowLogPolicy(5, 10), $backend);
        $long = new RateLimiter('long', new SlidingWindowLogPolicy(5, 30), $backend);
        // Use different windows: cleanup must use the foreign log's horizon,
        // not the policy of the operation that happens to need space.
        $short->consume('a', 2);
        $clock->ms = 1;
        $short->consume('a');
        $clock->ms = 8;
        $short->consume('a');
        $clock->ms = 9;
        self::capacityFailure(fn () => $long->consume('b'));
        $clock->ms = 10;
        self::same($long->consume('b')->snapshot->remaining, 4);
        // Next expiration in the same log must be indexed, without inspecting it.
        $clock->ms = 11;
        self::same($long->consume('b')->snapshot->remaining, 3);
        $clock->ms = 12;
        self::capacityFailure(fn () => $long->consume('b'));
        self::same($short->inspect('a')->remaining, 4);
        self::same($short->inspect('a')->resetAfterMilliseconds, 6);
        self::same($long->inspect('b')->remaining, 3);
        self::same($backend->pruneExpired(4), 0);
        $clock->ms = 18;
        self::same($long->consume('b')->snapshot->remaining, 2);
        // Full expiry and reset must remove both deadlines. A stale deadline
        // would either falsely free capacity or refer to a missing bucket.
        $clock->ms = 19;
        self::capacityFailure(fn () => $long->consume('c'));
        $long->reset('b');
        self::same($long->consume('c')->snapshot->remaining, 4);
        $clock->ms = 20;
        self::same($long->consume('c')->snapshot->remaining, 3);
        $clock->ms = 21;
        self::same($long->consume('c')->snapshot->remaining, 2);
        $clock->ms = 22;
        self::capacityFailure(fn () => $long->consume('d'));
        // Ordinary key pressure and partial log pressure together.
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 5, 2);
        $fixed = new RateLimiter('fixed', new FixedWindowPolicy(1, 10), $backend);
        $log = new RateLimiter('log', new SlidingWindowLogPolicy(5, 10), $backend);
        $fixed->consume('x');
        $log->consume('a');
        $clock->ms = 5;
        $log->consume('a');
        $clock->ms = 10;
        self::same($log->consume('b')->snapshot->remaining, 4);
        self::same($log->inspect('a')->remaining, 4);
        self::capacityFailure(fn () => $fixed->consume('y'));
        $clock->ms = 15;
        self::same($fixed->consume('y')->accepted, true);
        self::same($log->inspect('b')->remaining, 4);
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

    private static function capacityFailure(callable $operation): void
    {
        try {
            $operation();
        } catch (BackendCapacityException $e) {
            self::same($e::class, BackendCapacityException::class);
            return;
        }
        throw new RuntimeException('Expected capacity failure.');
    }
}
