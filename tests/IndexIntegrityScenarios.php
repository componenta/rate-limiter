<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\InvalidStoredStateException;
use Componenta\RateLimiter\Internal\ExpiryIndex;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowLogPolicy};
use Componenta\RateLimiter\{BucketKey, RateLimitBatch, RateLimitCharge};
use PHPUnit\Framework\Assert;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * Deliberately inject inconsistent index deadlines to exercise fail-closed
 * cleanup. The faults cannot be created through the public limiter API.
 * Assertions observe only decisions, exceptions and public snapshots.
 */
final class IndexIntegrityScenarios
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

    private static function index(InMemoryBackend $backend, string $name): ExpiryIndex
    {
        $value = new ReflectionProperty(InMemoryBackend::class, $name)->getValue($backend);
        if (!$value instanceof ExpiryIndex) {
            throw new RuntimeException('Unexpected fault injection target.');
        }
        return $value;
    }

    private static function corrupt(InMemoryBackend $backend, string $index, BucketKey $key, int $deadline): void
    {
        self::index($backend, $index)->set($key->digest, $deadline);
    }

    private static function failsClosed(callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $e) {
            self::same($e::class, InvalidStoredStateException::class);
            return;
        }
        throw new RuntimeException('Expected an invalid stored state failure.');
    }

    public static function run(): int
    {
        self::$checks = 0;
        $fixed = new FixedWindowPolicy(4, 10);
        $log = new SlidingWindowLogPolicy(4, 10);
        $gcra = new GcraPolicy(2, 1, 10);
        $a = BucketKey::from('integrity', 'a');
        $b = BucketKey::from('integrity', 'b');
        $c = BucketKey::from('integrity', 'c');
        $d = BucketKey::from('integrity', 'd');

        // Incorrect full-expiry deadline cannot remove an active quota.
        foreach (['expiry', 'logExpiry'] as $index) {
            $policy = $index === 'expiry' ? $fixed : $log;
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 1, 4, 4);
            self::same($backend->consume($a, $policy, 2)->accepted, true);
            $clock->ms = 1;
            self::corrupt($backend, $index, $a, 1);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::failsClosed(fn () => $backend->consume($b, $fixed, 1));
            self::same($backend->inspect($a, $policy)->remaining, 2);
            self::same($backend->inspect($b, $fixed)->remaining, 4);
        }

        // Stale full-expiry index must not loop on a missing record.
        foreach (['expiry', 'logExpiry'] as $index) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 1, 4, 4);
            self::same($backend->consume($a, $fixed, 1)->accepted, true);
            self::corrupt($backend, $index, $b, 0);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::failsClosed(fn () => $backend->consume($c, $fixed, 1));
            self::same($backend->inspect($a, $fixed)->remaining, 3);
            self::same($backend->inspect($c, $fixed)->remaining, 4);
        }

        // Both heaps have due heads; a missing record cannot cause a
        // PHP undefined-array-key diagnostic during the comparison.
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 4, 4);
        self::same($backend->consume($a, $fixed, 1)->accepted, true);
        $clock->ms = 10;
        self::corrupt($backend, 'logExpiry', $b, 0);
        self::failsClosed(fn () => $backend->pruneExpired(1));
        self::same($backend->inspect($c, $fixed)->remaining, 4);

        // An expired real record placed in the wrong heap must not be deleted
        // through that heap: forget() removes only the record's real indexes.
        foreach (['expiry', 'logExpiry'] as $wrongIndex) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 1, 4, 4);
            $policy = $wrongIndex === 'expiry' ? $log : $fixed;
            self::same($backend->consume($a, $policy, 1)->accepted, true);
            $clock->ms = 10;
            self::corrupt($backend, $wrongIndex, $a, 0);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::failsClosed(fn () => $backend->consume($b, $fixed, 1));
            self::index($backend, $wrongIndex)->remove($a->digest);
            self::same($backend->pruneExpired(1), 1);
            self::same($backend->pruneExpired(1), 0);
        }

        // Even when another heap has an earlier *genuine* expiration, a
        // false deadline in a due peer must not be masked by that candidate.
        foreach ([false, true] as $logFirst) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 2, 4, 4);
            $due = $logFirst ? new SlidingWindowLogPolicy(4, 10) : $fixed;
            $live = $logFirst ? new FixedWindowPolicy(4, 20) : new SlidingWindowLogPolicy(4, 20);
            self::same($backend->consume($a, $due, 1)->accepted, true);
            self::same($backend->consume($b, $live, 1)->accepted, true);
            $clock->ms = 10;
            $wrongIndex = $logFirst ? 'expiry' : 'logExpiry';
            self::corrupt($backend, $wrongIndex, $b, 0);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::corrupt($backend, $wrongIndex, $b, 20);
            self::same($backend->pruneExpired(1), 1);
            self::same($backend->inspect($b, $live)->remaining, 3);
            self::same($backend->pruneExpired(1), 0);
        }

        // Entry pressure on an atomic batch: the other eligible bucket must
        // not be debited when the foreign log's index lies about its expiry.
        foreach (['logExpiry', 'logEntryExpiry'] as $index) {
            foreach ([false, true] as $missing) {
                $clock = new TestClock();
                $backend = new InMemoryBackend($clock, 4, 4, 1);
                self::same($backend->consume($a, $log, 1)->accepted, true);
                self::same($backend->consume($b, $gcra, 1)->accepted, true);
                $clock->ms = 1;
                self::corrupt($backend, $index, $missing ? $d : $a, 1);
                $batch = new RateLimitBatch(new RateLimitCharge($b, $gcra), new RateLimitCharge($c, $log));
                self::failsClosed(fn () => $backend->consumeMany($batch));
                self::same($backend->inspect($a, $log)->remaining, 3);
                self::same($backend->inspect($b, $gcra)->remaining, 1);
                self::same($backend->inspect($c, $log)->remaining, 4);
            }
        }

        // A log-specific index must never erase an unrelated ordinary record.
        foreach (['logExpiry', 'logEntryExpiry'] as $index) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 4, 4, 1);
            self::same($backend->consume($a, $log, 1)->accepted, true);
            self::same($backend->consume($b, $fixed, 1)->accepted, true);
            self::corrupt($backend, $index, $b, 0);
            self::failsClosed(fn () => $backend->consume($c, $log, 1));
            self::same($backend->inspect($b, $fixed)->remaining, 3);
            self::same($backend->inspect($a, $log)->remaining, 3);
            self::same($backend->inspect($c, $log)->remaining, 4);
        }

        return self::$checks;
    }
}
