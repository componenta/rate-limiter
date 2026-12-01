<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\BackendCapacityException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{BucketKey, CompositeRateLimiter, RateLimitCharge, RateLimitSnapshot};
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Independent logical-state model: no backend transition, heap or cleanup
 * implementation is used. Interleave ordinary operations and weighted batches
 * without inspecting all keys before admission (which would mask stale pressure).
 */
final class CompositeBudgetScenarios
{
    private static function same(mixed $actual, mixed $expected, string $context, int &$checks): void
    {
        ++$checks;
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual, $context);
        } elseif ($actual !== $expected) {
            throw new RuntimeException($context . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    /** @param array<int, int> $events Timestamp => accepted weight. */
    private static function remaining(
        FixedWindowPolicy|GcraPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy,
        array $events,
        int $credit,
        int $time,
        int $delay = 0,
    ): int {
        if ($policy instanceof TokenBucketPolicy || $policy instanceof GcraPolicy) {
            // Small-range oracle: refill one tick at a time.
            for ($tick = 0; $tick < $delay; ++$tick) {
                $credit = min($policy->capacity * $policy->refillPeriodMilliseconds, $credit + $policy->refillTokens);
            }
            return intdiv($credit, $policy->refillPeriodMilliseconds);
        }
        $at = $time + $delay;
        $window = $policy->windowMilliseconds;
        if ($policy instanceof FixedWindowPolicy) {
            $first = array_key_first($events);
            return $first !== null && $first + $window > $at ? $policy->capacity - array_sum($events) : $policy->capacity;
        }
        $weight = 0;
        if ($policy instanceof SlidingWindowLogPolicy) {
            foreach ($events as $timestamp => $cost) {
                if ($timestamp + $window > $at) {
                    $weight += $cost;
                }
            }
            return $policy->capacity - $weight;
        }
        // Count each accepted event in its aligned window. Compare integer
        // thresholds to avoid a second floating-point rounding policy.
        $start = $at - $at % $window;
        foreach ($events as $timestamp => $cost) {
            if ($timestamp >= $start) {
                $weight += $cost * $window;
            } elseif ($timestamp >= $start - $window) {
                $weight += $cost * ($start + $window - $at);
            }
        }
        return intdiv($policy->capacity * $window - $weight, $window);
    }

    /** @param array<int, int> $events @return array{int, int, int} */
    private static function snapshot(
        FixedWindowPolicy|GcraPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy $policy,
        array $events,
        int $credit,
        int $time,
    ): array {
        $remaining = self::remaining($policy, $events, $credit, $time);
        $reset = 0;
        while (self::remaining($policy, $events, $credit, $time, $reset) < $policy->capacity) {
            if (++$reset > 200) {
                throw new RuntimeException('Oracle full-recovery bound exceeded.');
            }
        }
        return [$policy->capacity, $remaining, $reset];
    }

    /** @return array{int, int, int} */
    private static function actual(RateLimitSnapshot $snapshot): array
    {
        return [$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds];
    }

    public static function run(): int
    {
        $checks = 0;
        foreach ([19, 118, 503, 910] as $seed) {
            $rng = new Randomizer(new Mt19937($seed));
            $clock = new TestClock();
            $keyLimit = $rng->getInt(3, 7);
            $entryLimit = $rng->getInt(3, 9);
            $backend = new InMemoryBackend($clock, $keyLimit, 8, $entryLimit, 5);
            $composite = new CompositeRateLimiter($backend);
            $policies = $keys = $events = $credits = [];
            for ($i = 0; $i < 10; ++$i) {
                $capacity = $rng->getInt(2, 8);
                $window = $rng->getInt(3, 17);
                $policies[$i] = match ($i % 5) {
                    0 => new FixedWindowPolicy($capacity, $window),
                    1 => new SlidingWindowLogPolicy($capacity, $window),
                    2 => new SlidingWindowCounterPolicy($capacity, $window),
                    3 => new TokenBucketPolicy($capacity, $rng->getInt(1, 5), $window),
                    4 => new GcraPolicy($capacity, $rng->getInt(1, 5), $window),
                };
                $keys[$i] = BucketKey::from('batch-budget', (string) $i);
                $events[$i] = [];
                $credits[$i] = $capacity * $window;
            }

            for ($step = 0; $step < 600; ++$step) {
                $elapsed = $rng->getInt(0, 3) === 0 ? $rng->getInt(1, 5) : 0;
                $clock->ms += $elapsed;
                $now = $clock->ms;
                $activeKeys = $activeEntries = 0;
                $remaining = [];
                foreach ($policies as $i => $policy) {
                    if ($policy instanceof TokenBucketPolicy || $policy instanceof GcraPolicy) {
                        for ($tick = 0; $tick < $elapsed; ++$tick) {
                            $credits[$i] = min($policy->capacity * $policy->refillPeriodMilliseconds, $credits[$i] + $policy->refillTokens);
                        }
                    } elseif ($policy instanceof FixedWindowPolicy) {
                        $first = array_key_first($events[$i]);
                        if ($first !== null && $first + $policy->windowMilliseconds <= $now) {
                            $events[$i] = [];
                        }
                    } elseif ($policy instanceof SlidingWindowLogPolicy) {
                        foreach ($events[$i] as $at => $cost) {
                            if ($at + $policy->windowMilliseconds <= $now) {
                                unset($events[$i][$at]);
                            }
                        }
                        $activeEntries += count($events[$i]);
                    } else {
                        $boundary = $now - $now % $policy->windowMilliseconds;
                        foreach ($events[$i] as $at => $cost) {
                            if ($at < $boundary - $policy->windowMilliseconds) {
                                unset($events[$i][$at]);
                            }
                        }
                    }
                    $remaining[$i] = self::remaining($policy, $events[$i], $credits[$i], $now);
                    $activeKeys += (int) ($remaining[$i] < $policy->capacity);
                }

                $context = "seed=$seed step=$step time=$now";
                $operation = $rng->getInt(0, 11);
                $subject = $rng->getInt(0, 9);
                if ($operation === 0) {
                    $backend->reset($keys[$subject], $policies[$subject]);
                    $events[$subject] = [];
                    $policy = $policies[$subject];
                    if ($policy instanceof TokenBucketPolicy || $policy instanceof GcraPolicy) {
                        $credits[$subject] = $policy->capacity * $policy->refillPeriodMilliseconds;
                    }
                    self::same($backend->inspect($keys[$subject], $policy)->remaining, $policy->capacity, $context, $checks);
                    continue;
                }
                if ($operation === 1) {
                    $bound = $rng->getInt(1, 3);
                    $removed = $backend->pruneExpired($bound);
                    self::same($removed >= 0 && $removed <= $bound, true, $context, $checks);
                    continue;
                }

                $selected = $operation === 2 ? [$subject] : array_slice($rng->shuffleArray(range(0, 9)), 0, $rng->getInt(1, 5));
                $charges = $costs = [];
                $expectedRetry = $newKeys = $newEntries = 0;
                foreach ($selected as $i) {
                    $policy = $policies[$i];
                    $cost = $rng->getInt(1, $policy->capacity);
                    $costs[$i] = $cost;
                    $charges[] = new RateLimitCharge($keys[$i], $policy, $cost);
                    if ($remaining[$i] < $cost) {
                        $retry = 0;
                        while (self::remaining($policy, $events[$i], $credits[$i], $now, $retry) < $cost) {
                            if (++$retry > 200) {
                                throw new RuntimeException('Oracle retry bound exceeded.');
                            }
                        }
                        $expectedRetry = max($expectedRetry, $retry);
                    }
                    $newKeys += (int) ($remaining[$i] === $policy->capacity);
                    $newEntries += (int) ($policy instanceof SlidingWindowLogPolicy && !isset($events[$i][$now]));
                }
                $expectedFailure = $expectedRetry === 0 && ($activeKeys + $newKeys > $keyLimit || $activeEntries + $newEntries > $entryLimit);
                $expectedAcceptance = $expectedRetry === 0 && !$expectedFailure;

                $calls = $clock->calls;
                $actualFailure = false;
                $result = null;
                try {
                    if ($operation === 2) {
                        $one = $backend->consume($charges[0]->key, $charges[0]->policy, $charges[0]->cost);
                        $result = [$one->accepted, [$one->snapshot], $one->retryAfterMilliseconds];
                    } else {
                        $batch = $composite->consume(...$charges);
                        $result = [$batch->accepted, $batch->snapshots, $batch->retryAfterMilliseconds];
                    }
                } catch (BackendCapacityException) {
                    $actualFailure = true;
                }
                self::same($clock->calls, $calls + 1, $context, $checks);
                self::same($actualFailure, $expectedFailure, $context . ' capacity', $checks);
                if ($expectedAcceptance) {
                    foreach ($selected as $i) {
                        $policy = $policies[$i];
                        if ($policy instanceof TokenBucketPolicy || $policy instanceof GcraPolicy) {
                            $credits[$i] -= $costs[$i] * $policy->refillPeriodMilliseconds;
                        } else {
                            $events[$i][$now] = ($events[$i][$now] ?? 0) + $costs[$i];
                        }
                    }
                }
                if (!$actualFailure) {
                    $expected = [];
                    foreach ($selected as $i) {
                        $expected[] = self::snapshot($policies[$i], $events[$i], $credits[$i], $now);
                    }
                    self::same([$result[0], array_map(self::actual(...), $result[1]), $result[2]],
                        [$expectedAcceptance, $expected, $expectedRetry], $context . ' result', $checks);
                }
                // Rotate inspections; do not clean every retained key between batches.
                $i = $rng->getInt(0, 9);
                self::same(self::actual($backend->inspect($keys[$i], $policies[$i])),
                    self::snapshot($policies[$i], $events[$i], $credits[$i], $now), $context . ' untouched state', $checks);
            }
            foreach ($policies as $i => $policy) {
                self::same(self::actual($backend->inspect($keys[$i], $policy)),
                    self::snapshot($policy, $events[$i], $credits[$i], $clock->ms), "seed=$seed final key=$i", $checks);
            }
        }
        return $checks;
    }
}
