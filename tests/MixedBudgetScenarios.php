<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\BackendCapacityException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/** Independent list-of-events oracle for both resource bounds and maintenance. */
final class MixedBudgetScenarios
{
    public static function run(): int
    {
        $checks = 0;
        foreach ([17, 81, 127, 443, 801, 971] as $seed) {
            $random = new Randomizer(new Mt19937($seed));
            $clock = new TestClock();
            $maxKeys = $random->getInt(2, 6);
            $budget = $random->getInt(1, 8);
            $window = $random->getInt(10, 28);
            $backend = new InMemoryBackend($clock, $maxKeys, 7, $budget);
            $limiters = [
                new RateLimiter('fixed', new FixedWindowPolicy(7, $window), $backend),
                new RateLimiter('log', new SlidingWindowLogPolicy(7, $window), $backend),
                new RateLimiter('token', new TokenBucketPolicy(1, 1, $window), $backend),
            ];
            // Every accepted event at a distinct millisecond belongs to only one key.
            // All three policies have the same expiry horizon, and the token bucket
            // has capacity one, so deadlines across different keys cannot tie.
            // Values retain accepted events, not implementation-specific state.
            $records = [];
            $expiry = static fn (array $record): int => ($record['kind'] === 0
                ? array_key_first($record['events']) : array_key_last($record['events'])) + $window;
            $expired = static function (array $records, int $now, bool $logsOnly = false) use ($expiry): ?string {
                $earliest = null;
                $deadline = PHP_INT_MAX;
                foreach ($records as $key => $record) {
                    $at = $expiry($record);
                    if ((!$logsOnly || $record['kind'] === 1) && $at <= $now && $at < $deadline) {
                        $earliest = $key;
                        $deadline = $at;
                    }
                }
                return $earliest;
            };
            $entries = static function (array $records): int {
                $count = 0;
                foreach ($records as $record) {
                    if ($record['kind'] === 1) {
                        $count += count($record['events']);
                    }
                }
                return $count;
            };
            $kind = 0;
            $subject = '0';
            for ($step = 0; $step < 2500; ++$step) {
                if ($random->getInt(0, 3) !== 0 || $step === 0) {
                    $clock->ms += $random->getInt(1, 3);
                    $kind = $random->getInt(0, 2);
                    $subject = (string) $random->getInt(0, 3);
                }
                $now = $clock->ms;
                $key = $kind . ':' . $subject;
                $limiter = $limiters[$kind];
                $capacity = $kind === 2 ? 1 : 7;
                $cost = $random->getInt(1, $capacity);
                $operation = $random->getInt(0, 11);
                $context = "seed=$seed step=$step operation=$operation key=$key time=$now";
                if ($operation === 0) {
                    $count = 0;
                    $limit = $random->getInt(1, 3);
                    while ($count < $limit && ($old = $expired($records, $now)) !== null) {
                        unset($records[$old]);
                        ++$count;
                    }
                    self::same($backend->pruneExpired($limit), $count, $context);
                    ++$checks;
                    continue;
                }
                if (isset($records[$key]) && $expiry($records[$key]) <= $now) {
                    unset($records[$key]);
                }
                if ($operation === 1) {
                    $limiter->reset($subject);
                    unset($records[$key]);
                    continue;
                }
                if ($kind === 1 && isset($records[$key])) {
                    $records[$key]['events'] = array_filter($records[$key]['events'],
                        static fn (int $at): bool => $at + $window > $now, ARRAY_FILTER_USE_KEY);
                }
                $events = $records[$key]['events'] ?? [];
                $remaining = $capacity - array_sum($events);
                $reset = isset($records[$key]) ? $expiry($records[$key]) - $now : 0;
                if ($operation <= 3) {
                    $snapshot = $limiter->inspect($subject);
                    self::same([$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds],
                        [$capacity, $remaining, $reset], $context);
                    ++$checks;
                    continue;
                }
                $accepted = $remaining >= $cost;
                $failure = false;
                if (!isset($records[$key]) && count($records) >= $maxKeys) {
                    $old = $expired($records, $now);
                    if ($old === null) {
                        $failure = true;
                    } else {
                        unset($records[$old]);
                    }
                }
                if (!$failure && $accepted && $kind === 1 && !isset($events[$now]) && $entries($records) >= $budget) {
                    $old = $expired($records, $now, true);
                    if ($old !== null) {
                        unset($records[$old]);
                    } else {
                        // No fully expired log: find the earliest expired event
                        // across still-active logs by scanning the reference model.
                        $old = null;
                        $deadline = PHP_INT_MAX;
                        foreach ($records as $candidate => $record) {
                            if ($record['kind'] !== 1) {
                                continue;
                            }
                            $at = array_key_first($record['events']) + $window;
                            if ($at <= $now && $at < $deadline) {
                                $old = $candidate;
                                $deadline = $at;
                            }
                        }
                        if ($old === null) {
                            $failure = true;
                        } else {
                            $records[$old]['events'] = array_filter($records[$old]['events'],
                                static fn (int $at): bool => $at + $window > $now, ARRAY_FILTER_USE_KEY);
                        }
                    }
                }
                $retry = 0;
                if (!$failure && $accepted) {
                    $events[$now] = ($events[$now] ?? 0) + $cost;
                    $records[$key] = ['kind' => $kind, 'events' => $events];
                    $remaining -= $cost;
                    $reset = $expiry($records[$key]) - $now;
                } elseif (!$failure) {
                    if ($kind !== 1) {
                        $retry = $reset;
                    } else {
                        $deficit = $cost - $remaining;
                        foreach ($events as $at => $weight) {
                            $deficit -= $weight;
                            if ($deficit <= 0) {
                                $retry = $at + $window - $now;
                                break;
                            }
                        }
                    }
                }
                try {
                    $result = $limiter->consume($subject, $cost);
                    self::same($failure, false, $context);
                    self::same([$result->accepted, $result->snapshot->limit, $result->snapshot->remaining,
                        $result->snapshot->resetAfterMilliseconds, $result->retryAfterMilliseconds],
                        [$accepted, $capacity, $remaining, $reset, $retry], $context);
                    $checks += 2;
                } catch (BackendCapacityException) {
                    self::same($failure, true, $context);
                    ++$checks;
                }
            }
            $clock->ms += $window;
            self::same($backend->pruneExpired($maxKeys), count($records), "seed=$seed final cleanup");
            self::same($backend->pruneExpired($maxKeys), 0, "seed=$seed empty cleanup");
            $checks += 2;
        }
        return $checks;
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
