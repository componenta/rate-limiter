<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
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
        self::expiryBoundaries();
        self::weightedPrefixOracle();
        self::storageInvariants();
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

    public static function expiryBoundaries(): void
    {
        // Exercise the length of the *live* suffix, not only the number of
        // expired entries in a much larger queue. A nonzero head also covers
        // sparse numeric indexes left by an earlier short expiration.
        foreach ([1, 2, 62, 63, 64, 65, 66, 127, 128, 129] as $size) {
            foreach ([0, 3] as $prefix) {
                foreach (array_unique([0, 1, intdiv($size, 2), min(63, $size), min(64, $size), $size - 1, $size]) as $expired) {
                    $log = new WindowLog();
                    $events = [];
                    for ($i = 0; $i < $size + $prefix; ++$i) {
                        $time = 10 + 2 * $i;
                        $weight = 1 + $i % 5;
                        $log->append($time, $weight);
                        $events[] = [$time, $weight];
                    }
                    if ($prefix > 0) {
                        $log->expire($events[$prefix - 1][0]);
                        $events = array_slice($events, $prefix);
                    }
                    $now = $events[array_key_last($events)][0];
                    $cutoff = $expired === 0 ? $events[0][0] - 1 : $events[$expired - 1][0];
                    // Check both sides of the boundary, then repeat the same
                    // expiration to verify that it cannot release quota twice.
                    foreach ([$cutoff - 1, $cutoff, $cutoff] as $at) {
                        $log->expire($at);
                        $events = array_values(array_filter($events, static fn (array $event): bool => $event[0] > $at));
                        $used = array_sum(array_column($events, 1));
                        self::same($log->used(), $used);
                        self::same($log->entryCount(), count($events));
                        self::same($log->needsEntry($now), $events === []);
                        if ($events !== []) {
                            self::same($log->firstTimestamp(), $events[0][0]);
                            self::same($log->retryAfter(1, $now, 1000), $events[0][0] + 1000 - $now);
                            self::same($log->retryAfter($used, $now, 1000), $events[array_key_last($events)][0] + 1000 - $now);
                        }
                    }
                    // An emptied or compacted queue must still accept new
                    // timestamps and coalesce multiple operations at one time.
                    $log->append($now + 1, 2);
                    $log->append($now + 1, 3);
                    $events[] = [$now + 1, 5];
                    self::same($log->used(), array_sum(array_column($events, 1)));
                    self::same($log->entryCount(), count($events));
                    self::same($log->firstTimestamp(), $events[0][0]);
                    self::same($log->needsEntry($now + 1), false);
                    $log->expire($now + 1);
                    self::same($log->used(), 0);
                    self::same($log->entryCount(), 0);
                    self::same($log->needsEntry($now + 1), true);
                }
            }
        }
    }

    public static function weightedPrefixOracle(): void
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(4361107));
        $maximum = 4503599627370495;
        foreach ([2, 64, 129, 257] as $window) {
            $log = new WindowLog();
            $events = [];
            $now = $used = 0;
            for ($step = 0; $step < 600; ++$step) {
                // Short gaps, same-tick merges and periodic full expiration.
                $now += $step % 79 === 0 ? $window + 1 : $random->getInt(0, 3);
                $cutoff = $now - $window;
                $log->expire($cutoff);
                foreach ($events as $time => $cost) {
                    if ($time > $cutoff) {
                        break;
                    }
                    $used -= $cost;
                    unset($events[$time]);
                }
                // Large varying weights cause modular prefix wraparound
                // without ever exceeding the supported active quota.
                if ($step % 5 !== 0 && $used < $maximum) {
                    $weight = min(intdiv($maximum, $random->getInt(3, 100)), $maximum - $used);
                    $log->append($now, $weight);
                    $events[$now] = ($events[$now] ?? 0) + $weight;
                    $used += $weight;
                }
                self::same($log->used(), $used);
                self::same($log->entryCount(), count($events));
                self::same($log->needsEntry($now), !isset($events[$now]));
                if ($events === []) {
                    continue;
                }
                $first = array_key_first($events);
                self::same($log->firstTimestamp(), $first);
                // Fast paths and exact edges of intermediate prefixes.
                $deficits = [1, $events[$first], min($used, $events[$first] + 1), $used,
                    $random->getInt(1, $used)];
                foreach ($deficits as $deficit) {
                    $sum = 0;
                    $expected = null;
                    foreach ($events as $time => $cost) {
                        $sum += $cost;
                        if ($sum >= $deficit) {
                            $expected = $time + $window - $now;
                            break;
                        }
                    }
                    self::same($log->retryAfter($deficit, $now, $window), $expected);
                }
            }
        }
    }

    /**
     * Check physical storage, not merely the effective quota. The two
     * arrays must have matching live indexes, never retain expired entries,
     * and compact before the index range grows beyond twice the live size.
     */
    public static function storageInvariants(): void
    {
        $properties = [];
        foreach (['timestamps', 'prefixes', 'head', 'tail', 'base'] as $name) {
            $properties[$name] = new \ReflectionProperty(WindowLog::class, $name);
        }
        $maximum = 4503599627370495;
        $log = new WindowLog();
        $events = [];
        $used = 0;
        $now = 0;

        $verify = static function () use ($log, $properties, &$events, &$used, $maximum): void {
            $timestamps = $properties['timestamps']->getValue($log);
            $prefixes = $properties['prefixes']->getValue($log);
            $head = $properties['head']->getValue($log);
            $tail = $properties['tail']->getValue($log);
            $base = $properties['base']->getValue($log);
            $size = count($events);

            self::same($tail - $head, $size);
            self::same(count($timestamps), $size);
            self::same(count($prefixes), $size);
            self::same($log->used(), $used);
            self::same($log->entryCount(), $size);
            if ($size === 0) {
                self::same([$head, $tail, $base, $timestamps, $prefixes], [0, 0, 0, [], []]);
                return;
            }

            // Do not require a particular compaction branch or heap-like
            // ordering of equivalent states; assert a storage-space bound.
            self::same($head >= 0 && $tail <= 2 * $size, true);
            self::same(array_keys($timestamps), range($head, $tail - 1));
            self::same(array_keys($prefixes), array_keys($timestamps));
            self::same(array_values($timestamps), array_keys($events));
            $sum = 0;
            $weights = [];
            foreach ($events as $weight) {
                $sum += $weight;
                $weights[] = $sum;
            }
            $actual = array_map(static fn (int $prefix): int => ($prefix - $base) & $maximum, $prefixes);
            self::same(array_values($actual), $weights);
        };

        // Move through short scans, long searches and compactions with
        // a nonzero head. The weights repeatedly cross the modular limit.
        foreach ([1, 2, 63, 64, 65, 128, 129, 255, 256, 257] as $expireCount) {
            while (count($events) < 257) {
                ++$now;
                $weight = intdiv($maximum, 300) + ($now % 7);
                $log->append($now, $weight);
                $events[$now] = $weight;
                $used += $weight;
            }
            $log->append($now, 3);
            $events[$now] += 3;
            $used += 3;
            $verify();
            $cutoff = array_keys($events)[$expireCount - 1];
            $log->expire($cutoff);
            foreach ($events as $timestamp => $weight) {
                if ($timestamp > $cutoff) {
                    break;
                }
                $used -= $weight;
                unset($events[$timestamp]);
            }
            $verify();
            $log->expire($cutoff);
            $verify();
        }

        // End with a fresh bucket after the complete drain.
        ++$now;
        $log->append($now, 1);
        $events[$now] = 1;
        $used = 1;
        $verify();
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
        // The budget is full, but another 64 entries of the still-active
        // foreign log have expired. Reclaim them without touching active weight.
        self::same($limiter->consume('b')->snapshot->remaining, 135);
        self::same($limiter->inspect('a')->remaining, 128);
        self::same($limiter->inspect('b')->remaining, 135);
    }
}
