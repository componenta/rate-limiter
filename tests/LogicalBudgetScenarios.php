<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\BackendCapacityException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/** Model only logically active quota, independent of physical cleanup order and indexes. */
final class LogicalBudgetScenarios
{
    public static function run(): int
    {
        $checks = 0;
        foreach ([11, 72, 179, 511, 873, 1103] as $seed) {
            $random = new Randomizer(new Mt19937($seed));
            $clock = new TestClock();
            $maxKeys = $random->getInt(2, 8);
            $budget = $random->getInt(2, 12);
            $backend = new InMemoryBackend($clock, $maxKeys, 12, $budget);
            $policies = [];
            $keys = [];
            $events = [];
            $credits = [];
            for ($key = 0; $key < 12; ++$key) {
                $capacity = $random->getInt(2, 12);
                $period = $random->getInt(5, 28);
                $policies[$key] = match ($key % 4) {
                    0 => new FixedWindowPolicy($capacity, $period),
                    1, 2 => new SlidingWindowLogPolicy($capacity, $period),
                    3 => new TokenBucketPolicy($capacity, $random->getInt(1, 7), $period),
                };
                $keys[$key] = BucketKey::from('logical-budget', (string) $key);
                $events[$key] = [];
                if ($policies[$key] instanceof TokenBucketPolicy) {
                    $credits[$key] = $capacity * $period;
                }
            }
            for ($step = 0; $step < 5000; ++$step) {
                $elapsed = $random->getInt(0, 3) === 0 ? $random->getInt(1, 4) : 0;
                $clock->ms += $elapsed;
                $now = $clock->ms;
                $activeKeys = 0;
                $activeEntries = 0;
                foreach ($policies as $key => $policy) {
                    if ($policy instanceof TokenBucketPolicy) {
                        $maximum = $policy->capacity * $policy->refillPeriodMilliseconds;
                        // Integrate small refill steps rather than use the backend's transition formula.
                        for ($tick = 0; $tick < $elapsed; ++$tick) {
                            $credits[$key] = min($maximum, $credits[$key] + $policy->refillTokens);
                        }
                        $activeKeys += (int) ($credits[$key] < $maximum);
                    } else {
                        if ($policy instanceof FixedWindowPolicy) {
                            if ($events[$key] !== [] && array_key_first($events[$key]) + $policy->windowMilliseconds <= $now) {
                                $events[$key] = [];
                            }
                        } else {
                            $events[$key] = array_filter($events[$key], static fn (int $at): bool => $at + $policy->windowMilliseconds > $now, ARRAY_FILTER_USE_KEY);
                            $activeEntries += count($events[$key]);
                        }
                        $activeKeys += (int) ($events[$key] !== []);
                    }
                }
                $key = $random->getInt(0, 11);
                $policy = $policies[$key];
                $capacity = $policy->capacity;
                $cost = $random->getInt(1, $capacity);
                $operation = $random->getInt(0, 15);
                $context = "seed=$seed step=$step time=$now key=$key operation=$operation";
                if ($operation === 0) {
                    $bound = $random->getInt(1, 3);
                    $removed = $backend->pruneExpired($bound);
                    self::same($removed >= 0 && $removed <= $bound, true, $context);
                    ++$checks;
                    continue;
                }
                if ($operation === 1) {
                    $backend->reset($keys[$key], $policy);
                    if ($policy instanceof TokenBucketPolicy) {
                        $credits[$key] = $capacity * $policy->refillPeriodMilliseconds;
                    } else {
                        $events[$key] = [];
                    }
                    $snapshot = $backend->inspect($keys[$key], $policy);
                    self::same([$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds], [$capacity, $capacity, 0], $context);
                    ++$checks;
                    continue;
                }
                if ($policy instanceof TokenBucketPolicy) {
                    $remaining = intdiv($credits[$key], $policy->refillPeriodMilliseconds);
                    $active = $credits[$key] < $capacity * $policy->refillPeriodMilliseconds;
                } else {
                    $remaining = $capacity - array_sum($events[$key]);
                    $active = $events[$key] !== [];
                }
                if ($operation <= 3) {
                    $snapshot = $backend->inspect($keys[$key], $policy);
                    self::same([$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds], [$capacity, $remaining, self::resetDelay($policy, $events[$key], $credits[$key] ?? 0, $now)], $context);
                    ++$checks;
                    continue;
                }
                $accepted = $remaining >= $cost;
                // No physical eviction model: admission must be possible whenever the
                // number of *logically* active keys and timestamps allows it, regardless
                // of ties, window lengths or which expired log the backend picks.
                $failure = (!$active && $activeKeys >= $maxKeys)
                    || ($accepted && $policy instanceof SlidingWindowLogPolicy && !isset($events[$key][$now]) && $activeEntries >= $budget);
                try {
                    $result = $backend->consume($keys[$key], $policy, $cost);
                } catch (BackendCapacityException) {
                    self::same($failure, true, $context);
                    ++$checks;
                    continue;
                }
                self::same($failure, false, $context);
                ++$checks;
                $retry = 0;
                if ($accepted) {
                    if ($policy instanceof TokenBucketPolicy) {
                        $credits[$key] -= $cost * $policy->refillPeriodMilliseconds;
                    } else {
                        $events[$key][$now] = ($events[$key][$now] ?? 0) + $cost;
                    }
                    $remaining -= $cost;
                } elseif ($policy instanceof TokenBucketPolicy) {
                    $retry = self::refillDelay($cost * $policy->refillPeriodMilliseconds - $credits[$key], $policy->refillTokens);
                } elseif ($policy instanceof FixedWindowPolicy) {
                    $retry = array_key_first($events[$key]) + $policy->windowMilliseconds - $now;
                } else {
                    $deficit = $cost - $remaining;
                    foreach ($events[$key] as $at => $weight) {
                        $deficit -= $weight;
                        if ($deficit <= 0) {
                            $retry = $at + $policy->windowMilliseconds - $now;
                            break;
                        }
                    }
                }
                self::same([$result->accepted, $result->snapshot->limit, $result->snapshot->remaining, $result->snapshot->resetAfterMilliseconds, $result->retryAfterMilliseconds],
                    [$accepted, $capacity, $remaining, self::resetDelay($policy, $events[$key], $credits[$key] ?? 0, $now), $retry], $context);
                ++$checks;
            }
            $clock->ms += 1000;
            $backend->pruneExpired($maxKeys);
            self::same($backend->pruneExpired($maxKeys), 0, "seed=$seed final cleanup");
            ++$checks;
            foreach ($policies as $key => $policy) {
                $snapshot = $backend->inspect($keys[$key], $policy);
                self::same([$snapshot->remaining, $snapshot->resetAfterMilliseconds], [$policy->capacity, 0], "seed=$seed final quota key=$key");
                ++$checks;
            }
        }
        return $checks;
    }

    /** @param array<int, int> $events */
    private static function resetDelay(FixedWindowPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy, array $events, int $credit, int $now): int
    {
        if ($policy instanceof TokenBucketPolicy) {
            return self::refillDelay($policy->capacity * $policy->refillPeriodMilliseconds - $credit, $policy->refillTokens);
        }
        if ($events === []) {
            return 0;
        }
        $anchor = $policy instanceof FixedWindowPolicy ? array_key_first($events) : array_key_last($events);
        return $anchor + $policy->windowMilliseconds - $now;
    }

    private static function refillDelay(int $deficit, int $rate): int
    {
        $delay = 0;
        while ($deficit > 0) {
            $deficit -= $rate;
            ++$delay;
        }
        return $delay;
    }

    private static function same(mixed $actual, mixed $expected, string $context): void
    {
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual, $context);
        } elseif ($actual !== $expected) {
            throw new RuntimeException($context . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }
}
