<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\{BackendFailureException, PolicyMismatchException};
use Componenta\RateLimiter\Policy\{GcraPolicy, SlidingWindowCounterPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{RateLimiter, RateLimitResult, RateLimitSnapshot};
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;

final class ExtendedPolicyScenarios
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

    /** @return array{int, int, int} */
    private static function snapshot(RateLimitSnapshot $snapshot): array
    {
        return [$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds];
    }

    /** @return array{bool, int, int, int, int} */
    private static function result(RateLimitResult $result): array
    {
        return [$result->accepted, ...self::snapshot($result->snapshot), $result->retryAfterMilliseconds];
    }

    /** Independent event-list oracle; numerator of the estimated weight at time t.
     * @param list<array{int, int}> $events
     */
    private static function used(array $events, int $window, int $t): int
    {
        $boundary = $t - $t % $window;
        $sum = 0;
        foreach ($events as [$time, $cost]) {
            if ($time >= $boundary) {
                $sum += $cost * $window;
            } elseif ($time >= $boundary - $window) {
                $sum += $cost * ($boundary + $window - $t);
            }
        }
        return $sum;
    }

    private static function counterModel(): void
    {
        $rng = new Randomizer(new Mt19937(7145));
        foreach ([[1, 1], [4, 8], [7, 11], [17, 3], [3, 29]] as [$capacity, $window]) {
            $clock = new TestClock();
            $limiter = new RateLimiter('counter', new SlidingWindowCounterPolicy($capacity, $window), new InMemoryBackend($clock, 2, 1));
            $events = [];
            for ($i = 0; $i < 1800; ++$i) {
                $clock->ms += $rng->getInt(0, $window + 2);
                $now = $clock->ms;
                $events = array_values(array_filter($events, static fn (array $event): bool => $event[0] >= $now - 2 * $window));
                $cost = $rng->getInt(1, $capacity);
                $operation = $rng->getInt(0, 9);
                if ($operation === 0) {
                    $limiter->reset('x');
                    $events = [];
                }
                $accepted = self::used($events, $window, $now) + $cost * $window <= $capacity * $window;
                $retry = 0;
                if ($operation >= 2) {
                    if ($accepted) {
                        $events[] = [$now, $cost];
                    } else {
                        // Search millisecond by millisecond rather than reuse the production formula.
                        while (self::used($events, $window, $now + $retry) + $cost * $window > $capacity * $window) {
                            ++$retry;
                        }
                    }
                }
                $reset = 0;
                while (self::used($events, $window, $now + $reset) > 0) {
                    ++$reset;
                }
                $remaining = intdiv($capacity * $window - self::used($events, $window, $now), $window);
                if ($operation >= 2) {
                    self::same(self::result($limiter->consume('x', $cost)), [$accepted, $capacity, $remaining, $reset, $retry]);
                }
                self::same(self::snapshot($limiter->inspect('x')), [$capacity, $remaining, $reset]);
            }
        }
    }

    private static function gcraModel(): void
    {
        $rng = new Randomizer(new Mt19937(81563));
        foreach ([[1, 3, 17], [5, 3, 1000], [13, 19, 7], [17, 1, 53]] as [$capacity, $rate, $period]) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 2, 1);
            $gcra = new RateLimiter('gcra', new GcraPolicy($capacity, $rate, $period), $backend);
            $token = new RateLimiter('token', new TokenBucketPolicy($capacity, $rate, $period), $backend);
            for ($i = 0; $i < 3000; ++$i) {
                $clock->ms += $rng->getInt(0, 31);
                $cost = $rng->getInt(1, $capacity);
                if ($rng->getInt(0, 20) === 0) {
                    $gcra->reset('x');
                    $token->reset('x');
                }
                self::same(self::snapshot($gcra->inspect('x')), self::snapshot($token->inspect('x')));
                self::same(self::result($gcra->consume('x', $cost)), self::result($token->consume('x', $cost)));
            }
        }
    }

    private static function boundaries(): void
    {
        $max = 4503599627370495;
        foreach ([0, -1, $max + 1, PHP_INT_MAX] as $n) {
            self::throws(InvalidArgumentException::class, fn () => new SlidingWindowCounterPolicy($n, 1));
            self::throws(InvalidArgumentException::class, fn () => new SlidingWindowCounterPolicy(1, $n));
            self::throws(InvalidArgumentException::class, fn () => new GcraPolicy($n, 1, 1));
            self::throws(InvalidArgumentException::class, fn () => new GcraPolicy(1, $n, 1));
            self::throws(InvalidArgumentException::class, fn () => new GcraPolicy(1, 1, $n));
        }
        self::throws(InvalidArgumentException::class, fn () => new SlidingWindowCounterPolicy(1, intdiv($max, 2) + 1));
        self::throws(InvalidArgumentException::class, fn () => new SlidingWindowCounterPolicy($max, 2));
        self::throws(InvalidArgumentException::class, fn () => new GcraPolicy($max, 1, 2));

        // Equality at the constructor's maximum scaled capacity and horizon
        // is valid. The clock may reach M - 2*W exactly, not one tick later.
        $largestWindow = intdiv($max, 2);
        $clock = new TestClock();
        $clock->ms = 1;
        $maximumCounter = new RateLimiter('max-window', new SlidingWindowCounterPolicy(2, $largestWindow), new InMemoryBackend($clock, 1, 1));
        self::same(self::result($maximumCounter->consume('x', 2)), [true, 2, 0, $max - 2, 0]);
        self::same(self::result($maximumCounter->consume('x', 1)), [false, 2, 0, $max - 2, $largestWindow - 1 + intdiv($largestWindow, 2) + $largestWindow % 2]);
        $clock->ms = 2;
        self::throws(BackendFailureException::class, fn () => $maximumCounter->inspect('x'));

        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 1);
        $counter = new RateLimiter('counter', new SlidingWindowCounterPolicy(4, 8), $backend);
        self::same(self::result($counter->consume('x', 3)), [true, 4, 1, 16, 0]);
        self::same(self::result($counter->consume('x', 2)), [false, 4, 1, 16, 11]);
        $clock->ms = 10;
        self::same(self::result($counter->consume('x', 2)), [false, 4, 1, 6, 1]);
        $clock->ms = 11;
        self::same(self::result($counter->consume('x', 2)), [true, 4, 0, 13, 0]);
        // A denial whose recovery spans both windows.
        self::same(self::result($counter->consume('x', 4)), [false, 4, 0, 13, 13]);
        $clock->ms = 24;
        self::same(self::snapshot($counter->inspect('x')), [4, 4, 0]);
        self::same($backend->pruneExpired(1), 0); // inspect already reclaimed the record
        $gcra = new RateLimiter('g', new GcraPolicy($max, $max, 1), $backend);
        $clock->ms = $max - 1;
        self::same(self::result($gcra->consume('x', $max)), [true, $max, 0, 1, 0]);
        self::same(self::result($gcra->consume('x')), [false, $max, 0, 1, 1]);
        $other = new RateLimiter('g', new TokenBucketPolicy($max, $max, 1), $backend);
        self::throws(PolicyMismatchException::class, fn () => $other->consume('x'));
        $clock->ms = $max;
        self::throws(BackendFailureException::class, fn () => $gcra->inspect('x'));

        $clock = new TestClock();
        $huge = new RateLimiter('large-counter', new SlidingWindowCounterPolicy($max, 1), new InMemoryBackend($clock, 1, 1));
        self::same(self::result($huge->consume('x', $max)), [true, $max, 0, 2, 0]);
        $clock->ms = 1;
        self::same(self::result($huge->consume('x')), [false, $max, 0, 1, 1]);
        $clock->ms = 2;
        self::same(self::result($huge->consume('x', $max)), [true, $max, 0, 2, 0]);
    }

    public static function run(): int
    {
        self::$checks = 0;
        self::boundaries();
        self::counterModel();
        self::gcraModel();
        return self::$checks;
    }
}
