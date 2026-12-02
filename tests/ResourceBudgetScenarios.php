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
        self::sparseMaintenance();
        self::smallPeakBoundary();
        self::physicalRecordCompaction();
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

    /** Compaction is explicit maintenance, with independent occupancy thresholds. */
    public static function sparseMaintenance(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2048, 1, 1024);
        $fixed = new RateLimiter('sparse-fixed', new FixedWindowPolicy(1, 100), $backend);
        $log = new RateLimiter('sparse-log', new SlidingWindowLogPolicy(1, 100), $backend);
        $recordPeak = new \ReflectionProperty(InMemoryBackend::class, 'peakRecords');
        $heapPeak = new \ReflectionProperty(\Componenta\RateLimiter\Internal\ExpiryIndex::class, 'peakSize');
        $heaps = array_map(
            static fn (string $name): mixed => (new \ReflectionProperty(InMemoryBackend::class, $name))->getValue($backend),
            ['expiry', 'logExpiry', 'logEntryExpiry'],
        );
        $peaks = static fn (): array => [$recordPeak->getValue($backend), ...array_map($heapPeak->getValue(...), $heaps)];

        for ($i = 0; $i < 1024; ++$i) {
            self::same($fixed->consume((string) $i)->accepted, true);
            self::same($log->consume((string) $i)->accepted, true);
        }
        self::same($peaks(), [2048, 1024, 1024, 1024]);

        for ($i = 0; $i < 768; ++$i) {
            $fixed->reset((string) $i);
            if ($i < 767) {
                $log->reset((string) $i);
            }
        }
        // No rebuilding on ordinary reset. The record table and both
        // log heaps are one entry above their respective quarter thresholds.
        self::same($peaks(), [2048, 1024, 1024, 1024]);
        $calls = $clock->calls;
        self::same($backend->pruneExpired(1), 0);
        self::same($clock->calls, $calls + 1);
        self::same($peaks(), [2048, 256, 1024, 1024]);

        $log->reset('767');
        self::same($peaks(), [2048, 256, 1024, 1024]);
        self::same($backend->pruneExpired(1), 0);
        self::same($peaks(), [512, 256, 256, 256]);
        self::same($backend->pruneExpired(1), 0);
        self::same($peaks(), [512, 256, 256, 256]);

        // Active debits and recovery deadlines survive the rebuild, with
        // no duplicate entry creation or early recovery.
        $clock->ms = 1;
        for ($i = 768; $i < 1024; ++$i) {
            foreach ([$fixed, $log] as $limiter) {
                $snapshot = $limiter->inspect((string) $i);
                self::same([$snapshot->remaining, $snapshot->resetAfterMilliseconds], [0, 99]);
                $result = $limiter->consume((string) $i);
                self::same([$result->accepted, $result->retryAfterMilliseconds], [false, 99]);
            }
        }
        $clock->ms = 100;
        for ($i = 0; $i < 4; ++$i) {
            self::same($backend->pruneExpired(128), 128);
        }
        self::same($backend->pruneExpired(1), 0);
        self::same($peaks(), [0, 0, 0, 0]);
        self::same($fixed->consume('0')->accepted, true);
        self::same($log->consume('0')->accepted, true);
        self::same($peaks(), [2, 1, 1, 1]);
    }

    /** Both the record table and the heap must respect the minimum peak. */
    public static function smallPeakBoundary(): void
    {
        foreach ([1023, 1024, 1025] as $peak) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 1025, 1);
            $limiter = new RateLimiter('small-peak', new FixedWindowPolicy(1, 100), $backend);
            $recordPeak = new \ReflectionProperty(InMemoryBackend::class, 'peakRecords');
            $heapPeak = new \ReflectionProperty(\Componenta\RateLimiter\Internal\ExpiryIndex::class, 'peakSize');
            $heap = new \ReflectionProperty(InMemoryBackend::class, 'expiry')->getValue($backend);

            for ($i = 0; $i < $peak; ++$i) {
                if (!$limiter->consume((string) $i)->accepted) {
                    throw new RuntimeException('Unexpected seed denial.');
                }
            }
            $survivors = intdiv($peak, 4);
            for ($i = 0; $i < $peak - $survivors; ++$i) {
                $limiter->reset((string) $i);
            }
            self::same($recordPeak->getValue($backend), $peak);
            self::same($heapPeak->getValue($heap), $peak);
            self::same($backend->pruneExpired(1), 0);
            $expected = $peak < 1024 ? $peak : $survivors;
            self::same($recordPeak->getValue($backend), $expected);
            self::same($heapPeak->getValue($heap), $expected);
            $snapshot = $limiter->inspect((string) ($peak - 1));
            self::same([$snapshot->remaining, $snapshot->resetAfterMilliseconds], [0, 100]);

            $clock->ms = 100;
            self::same($backend->pruneExpired($peak), $survivors);
            self::same($recordPeak->getValue($backend), 0);
            self::same($heapPeak->getValue($heap), 0);
        }
    }

    /**
     * Compare with a separately warmed backend that was populated only
     * with the same survivors. Checking just the contents or peak counters
     * cannot detect a missing physical rebuild of the record hash table.
     */
    public static function physicalRecordCompaction(): void
    {
        $measure = static function (bool $grow): array {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 16_384, 1);
            $limiter = new RateLimiter('physical-records', new FixedWindowPolicy(1, 100), $backend);
            gc_collect_cycles();
            $baseline = memory_get_usage(false);
            for ($i = $grow ? 0 : 16_256; $i < 16_384; ++$i) {
                if (!$limiter->consume((string) $i)->accepted) {
                    throw new RuntimeException('Unexpected record admission failure.');
                }
            }
            if ($grow) {
                for ($i = 0; $i < 16_256; ++$i) {
                    $limiter->reset((string) $i);
                }
            }
            $before = memory_get_usage(false) - $baseline;
            $removed = $backend->pruneExpired(1);
            $retained = memory_get_usage(false) - $baseline;

            // Reclaiming memory by accidentally deleting the survivors must
            // not pass. Verify the entire live suffix and its actual expiry.
            $valid = $removed === 0;
            foreach (range(16_256, 16_383) as $i) {
                $snapshot = $limiter->inspect((string) $i);
                $valid = $valid && $snapshot->remaining === 0 && $snapshot->resetAfterMilliseconds === 100;
            }
            $clock->ms = 100;
            $valid = $valid && $backend->pruneExpired(16_384) === 128
                && $backend->pruneExpired(1) === 0;
            return [$before, $retained, $valid];
        };
        // Load both paths before measuring; no retained array references.
        $measure(true);
        $measure(false);
        [$before, $retained, $valid] = $measure(true);
        [, $fresh, $freshValid] = $measure(false);
        self::same($valid && $freshValid, true);
        self::same($fresh > 0, true);
        self::same($before > $fresh + 256 * 1024, true);
        // A relative allowance plus a generous fixed floor accommodates
        // PHP instrumentation and allocation variation, but cannot hide
        // the retained hash table of the 16,384-record fixture.
        self::same($retained <= $fresh + max(128 * 1024, intdiv($fresh, 2)), true);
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
