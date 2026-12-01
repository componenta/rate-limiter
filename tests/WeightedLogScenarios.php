<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\SlidingWindowLogPolicy;
use Componenta\RateLimiter\RateLimiter;
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

final class WeightedLogScenarios
{
    public static function run(): int
    {
        $checks = 0;
        $max = 4503599627370495;
        // Independent, bounded weighted event list: never expand large costs into units.
        foreach ([[3, $max], [11, $max], [37, 97], [127, 1000]] as [$window, $capacity]) {
            $clock = new TestClock();
            $limiter = new RateLimiter('weighted-log', new SlidingWindowLogPolicy($capacity, $window), new InMemoryBackend($clock, 1, $window));
            $events = [];
            $sequence = [];
            if ($window === 3 && $capacity === $max) {
                // Force the cumulative prefix across its modulus while older entries remain.
                $sequence = [[0, $max - 2], [1, 1], [1, 1], [1, $max - 2], [0, 1], [0, 2], [0, 3], [1, 1], [0, 1], [1, 1]];
            }
            $random = new Randomizer(new Mt19937(2317 + $window));
            for ($i = 0; $i < 5000; ++$i) {
                $sequence[] = [$random->getInt(0, 3), match ($random->getInt(0, 5)) {
                    0 => $capacity,
                    1 => $capacity - 1,
                    2 => intdiv($capacity, 2),
                    3 => 1,
                    default => $random->getInt(1, min(100, $capacity)),
                }];
            }
            foreach ($sequence as [$elapsed, $cost]) {
                $clock->ms += $elapsed;
                $now = $clock->ms;
                $events = array_values(array_filter($events, static fn (array $e): bool => $e[0] + $window > $now));
                $used = array_sum(array_column($events, 1));
                $accepted = $cost <= $capacity - $used;
                $retry = 0;
                if ($accepted) {
                    $events[] = [$now, $cost];
                    $used += $cost;
                } else {
                    $need = $cost - ($capacity - $used);
                    foreach ($events as [$time, $weight]) {
                        $need -= $weight;
                        if ($need <= 0) {
                            $retry = $time + $window - $now;
                            break;
                        }
                    }
                }
                $expected = [$accepted, $capacity, $capacity - $used, $events === [] ? 0 : $events[array_key_last($events)][0] + $window - $now, $retry];
                $r = $limiter->consume('x', $cost);
                $actual = [$r->accepted, $r->snapshot->limit, $r->snapshot->remaining, $r->snapshot->resetAfterMilliseconds, $r->retryAfterMilliseconds];
                if (class_exists(Assert::class)) {
                    Assert::assertSame($expected, $actual);
                } elseif ($expected !== $actual) {
                    throw new RuntimeException('Weighted-log oracle mismatch: ' . json_encode([$window, $capacity, $now, $cost, $expected, $actual], JSON_THROW_ON_ERROR));
                }
                ++$checks;
            }
        }
        // Fill a long window, then keep it full through repeated partial expiry
        // and index compaction. Every denied cost identifies a distinct prefix.
        $clock = new TestClock();
        $size = 257;
        $limiter = new RateLimiter('churn', new SlidingWindowLogPolicy($size, $size), new InMemoryBackend($clock, 1, $size));
        for ($i = 0; $i < 5000; ++$i) {
            $clock->ms = $i;
            $accepted = $limiter->consume('x');
            $expected = [true, max(0, $size - $i - 1), $size, 0];
            $actual = [$accepted->accepted, $accepted->snapshot->remaining, $accepted->snapshot->resetAfterMilliseconds, $accepted->retryAfterMilliseconds];
            self::same($expected, $actual);
            ++$checks;
            if ($i >= $size - 1) {
                $cost = 1 + ($i % $size);
                $denied = $limiter->consume('x', $cost);
                self::same([false, 0, $size, $cost], [$denied->accepted, $denied->snapshot->remaining, $denied->snapshot->resetAfterMilliseconds, $denied->retryAfterMilliseconds]);
                ++$checks;
            }
        }
        return $checks;
    }

    /** @param array<mixed> $expected @param array<mixed> $actual */
    private static function same(array $expected, array $actual): void
    {
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
        } elseif ($expected !== $actual) {
            throw new RuntimeException('Weighted-log oracle mismatch: ' . json_encode([$expected, $actual], JSON_THROW_ON_ERROR));
        }
    }
}
