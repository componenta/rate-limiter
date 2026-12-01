<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\BackendCapacityException;
use Componenta\RateLimiter\Internal\WindowLog;
use Componenta\RateLimiter\Policy\SlidingWindowLogPolicy;
use Componenta\RateLimiter\RateLimiter;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class WindowLogScenarios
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
        self::bulkExpiry();
        self::budgetAfterBulkExpiry();
        return self::$checks;
    }

    public static function bulkExpiry(): void
    {
        $log = new WindowLog();
        $events = [];
        $now = 0;
        $weight = intdiv(4503599627370495, 300);
        // Cover short and long expiry batches, nonzero head, both compaction
        // paths and repeated modular wraparound using plain weighted events.
        foreach ([0, 1, 62, 63, 64, 65, 129, 130, 131, 259, 260, 64, 260] as $batch) {
            while (count($events) < 260) {
                ++$now;
                $log->append($now, $weight);
                $events[] = [$now, $weight];
            }
            $log->append($now, 1);
            ++$events[array_key_last($events)][1];
            $cutoff = $batch === 0 ? $events[0][0] - 1 : $events[$batch - 1][0];
            $log->expire($cutoff);
            $events = array_values(array_filter($events, static fn (array $event): bool => $event[0] > $cutoff));
            $used = array_sum(array_column($events, 1));
            self::same($log->used(), $used);
            self::same($log->entryCount(), count($events));
            self::same($log->needsEntry($now), $events === []);
            self::same($log->needsEntry($now + 1), true);
            if ($events !== []) {
                foreach ([1, $events[0][1], min($used, $events[0][1] + 1), intdiv($used, 2), $used] as $deficit) {
                    $sum = 0;
                    $expected = null;
                    foreach ($events as [$time, $cost]) {
                        $sum += $cost;
                        if ($sum >= $deficit) {
                            $expected = $time + 1000 - $now;
                            break;
                        }
                    }
                    self::same($log->retryAfter($deficit, $now, 1000), $expected);
                }
            }
        }
        foreach ([0, 1] as $invalid) {
            try {
                $log->retryAfter($invalid, $now, 1000);
                throw new RuntimeException('Expected invalid deficit to fail.');
            } catch (\LogicException $e) {
                self::same($e::class, \LogicException::class);
            }
        }
    }

    public static function budgetAfterBulkExpiry(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 200, 200);
        $limiter = new RateLimiter('bulk', new SlidingWindowLogPolicy(200, 200), $backend);
        for ($i = 0; $i < 200; ++$i) {
            $clock->ms = $i;
            self::same($limiter->consume('a')->accepted, true);
        }
        // Release exactly 64 entries from a still-active bucket; neither the
        // log budget nor the weighted quota may lose or gain a slot.
        $clock->ms = 263;
        self::same($limiter->inspect('a')->remaining, 64);
        for ($i = 263; $i < 327; ++$i) {
            $clock->ms = $i;
            self::same($limiter->consume('b')->accepted, true);
        }
        ++$clock->ms;
        try {
            $limiter->consume('b');
            throw new RuntimeException('Expected log budget exhaustion.');
        } catch (BackendCapacityException $e) {
            self::same($e::class, BackendCapacityException::class);
        }
        self::same($limiter->inspect('b')->remaining, 136);
        self::same($limiter->inspect('a')->remaining, 128);
        self::same($limiter->consume('b')->snapshot->remaining, 135);
    }
}
