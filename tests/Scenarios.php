<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, ClockRegressionException, PolicyMismatchException, UnsupportedPolicyException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use Componenta\RateLimiter\RateLimitResult;
use Componenta\RateLimiter\RateLimitSnapshot;
use DateTimeImmutable;
use PHPUnit\Framework\Assert;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;

final class Scenarios
{
    private static int $count = 0;

    private static function same(mixed $actual, mixed $expected): void
    {
        ++self::$count;
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
            return;
        }
        if ($actual !== $expected) {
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

    private static function result(RateLimitResult $result, bool $accepted, int $remaining, int $reset, int $retry): void
    {
        self::same([$result->accepted, $result->snapshot->remaining, $result->snapshot->resetAfterMilliseconds, $result->retryAfterMilliseconds], [$accepted, $remaining, $reset, $retry]);
    }

    public static function fixed(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 100);
        $limiter = new RateLimiter('login', new FixedWindowPolicy(3, 1000), $backend);
        $clock->ms = 100;
        self::result($limiter->consume('a', 2), true, 1, 1000, 0);
        $clock->ms = 101;
        self::result($limiter->consume('a', 2), false, 1, 999, 999);
        self::same($limiter->inspect('a')->remaining, 1);
        $clock->ms = 1099;
        self::result($limiter->consume('a', 2), false, 1, 1, 1);
        $clock->ms = 1100;
        self::result($limiter->consume('a', 3), true, 0, 1000, 0);
        self::same($limiter->inspect('a')->limit, 3);
        $limiter->reset('a');
        $limiter->reset('a');
        self::same($limiter->inspect('a')->remaining, 3);
    }

    public static function token(): void
    {
        $clock = new TestClock();
        $limiter = new RateLimiter('token', new TokenBucketPolicy(5, 3, 1000), new InMemoryBackend($clock, 2, 10));
        self::result($limiter->consume('a', 5), true, 0, 1667, 0);
        $clock->ms = 333;
        self::result($limiter->consume('a'), false, 0, 1334, 1);
        $clock->ms = 334;
        self::result($limiter->consume('a'), true, 0, 1666, 0);
        $clock->ms = 667;
        self::result($limiter->consume('a'), true, 0, 1667, 0);
        $clock->ms = 10000000;
        self::result($limiter->consume('a', 5), true, 0, 1667, 0);
    }

    public static function sliding(): void
    {
        $clock = new TestClock();
        $limiter = new RateLimiter('log', new SlidingWindowLogPolicy(5, 1000), new InMemoryBackend($clock, 2, 10));
        self::result($limiter->consume('a', 2), true, 3, 1000, 0);
        $clock->ms = 300;
        self::result($limiter->consume('a', 3), true, 0, 1000, 0);
        $clock->ms = 500;
        self::result($limiter->consume('a', 4), false, 0, 800, 800);
        self::result($limiter->consume('a', 2), false, 0, 800, 500);
        $clock->ms = 1000;
        self::result($limiter->consume('a', 2), true, 0, 1000, 0);
        $clock->ms = 1300;
        self::same([$limiter->inspect('a')->remaining, $limiter->inspect('a')->resetAfterMilliseconds], [3, 700]);
        self::result($limiter->consume('a', 1), true, 2, 1000, 0);
        self::result($limiter->consume('a', 2), true, 0, 1000, 0);
    }

    public static function boundaries(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 1, 2);
        $p = new FixedWindowPolicy(2, 10);
        $a = new RateLimiter('ab', $p, $backend);
        $b = new RateLimiter('a', $p, $backend);
        self::same(BucketKey::from('ab', 'c')->digest === BucketKey::from('a', 'bc')->digest, false);
        self::same(BucketKey::from('ab', "c\0")->digest === BucketKey::from('ab', 'c')->digest, false);
        self::same($a->inspect('c')->remaining, 2);
        self::result($b->consume('bc'), true, 1, 10, 0);
        self::same($a->inspect('c')->remaining, 2);
        self::throws(BackendCapacityException::class, fn () => $a->consume('c'));
        $other = new RateLimiter('a', new FixedWindowPolicy(3, 10), $backend);
        self::throws(PolicyMismatchException::class, fn () => $other->consume('bc'));
        self::throws(PolicyMismatchException::class, fn () => $other->inspect('bc'));
        self::throws(PolicyMismatchException::class, fn () => $other->reset('bc'));
        self::throws(UnsupportedPolicyException::class, fn () => $backend->inspect(BucketKey::from('a', 'bc'), new SlidingWindowLogPolicy(3, 5)));
        $calls = $clock->calls;
        self::throws(InvalidArgumentException::class, fn () => $b->consume('bc', 0));
        self::throws(InvalidArgumentException::class, fn () => $backend->consume(BucketKey::from('a', 'bc'), $p, 3));
        self::same($clock->calls, $calls);
        $clock->ms = 10;
        self::result($a->consume('c'), true, 1, 10, 0);
        $clock->ms = 9;
        self::throws(ClockRegressionException::class, fn () => $a->reset('c'));
        $clock->ms = 10;
        $clock->fail = true;
        self::throws(BackendFailureException::class, fn () => $a->consume('c'));
        $clock->fail = false;
        self::same($a->inspect('c')->remaining, 1);
        $clock->ms = 20;
        self::result($other->consume('bc', 3), true, 0, 10, 0);
        foreach ([0, -1, 4503599627370496] as $n) {
            self::throws(InvalidArgumentException::class, fn () => new FixedWindowPolicy($n, 1));
            self::throws(InvalidArgumentException::class, fn () => new SlidingWindowLogPolicy(1, $n));
            self::throws(InvalidArgumentException::class, fn () => new TokenBucketPolicy(1, $n, 1));
        }
        self::throws(InvalidArgumentException::class, fn () => new TokenBucketPolicy(4503599627370495, 1, 2));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitSnapshot(1, 1, 1));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitResult(false, new RateLimitSnapshot(1, 0, 1), 0));
        self::throws(InvalidArgumentException::class, fn () => BucketKey::from('', 'a'));
        self::throws(InvalidArgumentException::class, fn () => BucketKey::from('a', str_repeat('x', 1025)));
    }

    public static function advanced(): void
    {
        $clock = new TestClock();
        $max = 4503599627370495;
        $backend = new InMemoryBackend($clock, 2, 1);
        $limiter = new RateLimiter('large', new TokenBucketPolicy($max, $max, 1), $backend);
        self::result($limiter->consume('a', $max), true, 0, 1, 0);
        self::result($limiter->consume('a', $max), false, 0, 1, 1);
        $clock->ms = $max - 1;
        self::result($limiter->consume('a', $max), true, 0, 1, 0);
        $clock->ms = $max;
        self::throws(BackendFailureException::class, fn () => $limiter->inspect('a'));
        $clock->ms = $max - 1;
        self::same($limiter->inspect('a')->remaining, 0);
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 1, 1);
        $log = new RateLimiter('log', new SlidingWindowLogPolicy(100, 1), $backend);
        self::result($log->consume('x', 30), true, 70, 1, 0);
        self::result($log->consume('x', 70), true, 0, 1, 0);
        self::result($log->consume('x'), false, 0, 1, 1);
        $clock->ms = 1;
        self::same($log->inspect('x')->remaining, 100);
        $other = new RateLimiter('log', new FixedWindowPolicy(4, 10), $backend);
        self::result($other->consume('x'), true, 3, 10, 0);
        $clock->ms = 3;
        self::same($other->inspect('not-present')->remaining, 4);
        $clock->ms = 2;
        self::throws(ClockRegressionException::class, fn () => $other->consume('x'));
        $clock->ms = 3;
        self::same($other->inspect('x')->remaining, 3);
        self::throws(InvalidArgumentException::class, fn () => new RateLimitResult(true, new RateLimitSnapshot(1, 1, 0), 0));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitResult(true, new RateLimitSnapshot(1, 0, 1), 1));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitResult(false, new RateLimitSnapshot(1, 0, 1), 2));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitSnapshot(1, 0, 0));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitSnapshot(1, -1, 1));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitSnapshot(1, 2, 1));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitSnapshot(1, 0, -1));
        self::throws(InvalidArgumentException::class, fn () => new InMemoryBackend($clock, 0, 1));
        self::throws(InvalidArgumentException::class, fn () => new InMemoryBackend($clock, 1, 0));
        self::throws(InvalidArgumentException::class, fn () => new TokenBucketPolicy(1, 1, 0));
        self::throws(InvalidArgumentException::class, fn () => new RateLimiter('', new FixedWindowPolicy(1, 1), $backend));
        $clock = new class implements ClockInterface {
            public ?RateLimiter $limiter = null;
            public bool $overlap = false;
            public function now(): DateTimeImmutable
            {
                if ($this->overlap) {
                    $this->limiter?->consume('a');
                }
                return new DateTimeImmutable('1970-01-01T00:00:00.001999Z');
            }
        };
        $limiter = new RateLimiter('reentrant', new FixedWindowPolicy(2, 1), new InMemoryBackend($clock, 1, 1));
        $clock->limiter = $limiter;
        $clock->overlap = true;
        self::throws(BackendFailureException::class, fn () => $limiter->consume('a'));
        $clock->overlap = false;
        self::result($limiter->consume('a'), true, 1, 1, 0);
        self::result($limiter->consume('a'), true, 0, 1, 0);
        self::result($limiter->consume('a'), false, 0, 1, 1);
    }

    public static function pressure(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 1);
        $long = new RateLimiter('long', new FixedWindowPolicy(1, 100), $backend);
        $short = new RateLimiter('short', new FixedWindowPolicy(1, 5), $backend);
        self::result($long->consume('a'), true, 0, 100, 0);
        self::result($long->consume('b'), true, 0, 100, 0);
        // Repeated capacity failures cannot evict active state or extend expiry.
        for ($i = 0; $i < 20; ++$i) {
            self::throws(BackendCapacityException::class, fn () => $short->consume((string) $i));
        }
        $clock->ms = 1;
        $long->reset('b');
        self::result($short->consume('c'), true, 0, 5, 0);
        $clock->ms = 5;
        self::throws(BackendCapacityException::class, fn () => $long->consume('d'));
        self::result($short->consume('c'), false, 0, 1, 1);
        $clock->ms = 6;
        // A newly inserted bucket may expire earlier than any previously scanned bucket.
        self::result($long->consume('d'), true, 0, 100, 0);
        self::same($long->inspect('a')->remaining, 0);
        $clock->ms = 99;
        self::throws(BackendCapacityException::class, fn () => $short->consume('e'));
        $clock->ms = 100;
        self::result($short->consume('e'), true, 0, 5, 0);
        self::same($long->inspect('d')->remaining, 0);
        $clock->ms = 105;
        self::result($long->consume('f'), true, 0, 100, 0);
        $clock->ms = 106;
        self::result($long->consume('g'), true, 0, 100, 0);
    }

    public static function contractEdges(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 3, 10);
        self::same(BucketKey::from('a', 'bc')->digest, 'b5b147eed3f5fe4ab788c03cfb45fc92f2e5c6dac8ad2d73cf558b947316bfc9');
        self::same(BucketKey::from("\x00\xff", "\xfe\x00")->digest, '4e1c649238ac91dfcc654994f01c1ab0a6ef7de3ab18296528b5423ebd71dc2b');
        foreach ([new FixedWindowPolicy(5, 10), new SlidingWindowLogPolicy(5, 10), new TokenBucketPolicy(5, 1, 10)] as $i => $policy) {
            $key = BucketKey::from('direct', (string) $i);
            self::same($backend->inspect($key, $policy)->remaining, 5);
            $first = $backend->consume($key, $policy, 2);
            self::same([$first->accepted, $first->snapshot->limit, $first->snapshot->remaining], [true, 5, 3]);
            $calls = $clock->calls;
            foreach ([-1, 0, 6] as $cost) {
                self::throws(InvalidArgumentException::class, fn () => $backend->consume($key, $policy, $cost));
            }
            self::same($clock->calls, $calls);
            self::same($backend->consume($key, $policy, 4)->accepted, false);
            self::same($backend->inspect($key, $policy)->remaining, 3);
            $other = new RateLimiter('direct', $policy, $backend);
            self::same($other->consume((string) $i, 3)->accepted, true);
            self::same($backend->inspect($key, $policy)->remaining, 0);
            $backend->reset($key, $policy);
            self::same($backend->inspect($key, $policy)->remaining, 5);
            // Old immutable results remain snapshots after subsequent operations.
            self::same($first->snapshot->remaining, 3);
        }
        $before = $clock->calls;
        $tooLarge = new SlidingWindowLogPolicy(11, 11);
        $key = BucketKey::from('direct', 'unsupported');
        self::throws(UnsupportedPolicyException::class, fn () => $backend->consume($key, $tooLarge, 1));
        self::throws(UnsupportedPolicyException::class, fn () => $backend->reset($key, $tooLarge));
        self::same($clock->calls, $before);
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('1969-12-31T23:59:59.999Z');
            }
        };
        $negative = new RateLimiter('negative', new FixedWindowPolicy(1, 1), new InMemoryBackend($clock, 1, 1));
        self::throws(BackendFailureException::class, fn () => $negative->consume('a'));
    }

    public static function mixedModel(): void
    {
        // Independent model: track accepted events, and integrate token credits
        // at every clock tick instead of deriving the next persisted record.
        $random = new Randomizer(new Mt19937(74219));
        foreach ([new FixedWindowPolicy(7, 11), new SlidingWindowLogPolicy(7, 11), new TokenBucketPolicy(7, 3, 5)] as $policy) {
            $clock = new TestClock();
            $limiter = new RateLimiter('mixed', $policy, new InMemoryBackend($clock, 3, 11));
            $events = [[], [], []];
            $credits = [35, 35, 35];
            for ($i = 0; $i < 3000; ++$i) {
                $elapsed = $random->getInt(0, 7);
                $clock->ms += $elapsed;
                $now = $clock->ms;
                $key = $random->getInt(0, 2);
                $operation = $random->getInt(0, 7);
                $cost = $random->getInt(1, 7);
                foreach ($events as $k => $list) {
                    if ($policy instanceof FixedWindowPolicy) {
                        if ($list !== [] && $now >= $list[0] + 11) {
                            $events[$k] = [];
                        }
                    } elseif ($policy instanceof SlidingWindowLogPolicy) {
                        $events[$k] = array_values(array_filter($list, static fn (int $t): bool => $t > $now - 11));
                    } else {
                        for ($j = 0; $j < $elapsed; ++$j) {
                            $credits[$k] = min(35, $credits[$k] + 3);
                        }
                    }
                }
                if ($operation === 0) {
                    $limiter->reset((string) $key);
                    $events[$key] = [];
                    $credits[$key] = 35;
                }
                $remaining = $policy instanceof TokenBucketPolicy ? intdiv($credits[$key], 5) : 7 - count($events[$key]);
                $accepted = $remaining >= $cost;
                $retry = 0;
                if ($operation >= 2 && !$accepted) {
                    if ($policy instanceof FixedWindowPolicy) {
                        $retry = $events[$key][0] + 11 - $now;
                    } elseif ($policy instanceof SlidingWindowLogPolicy) {
                        $retry = $events[$key][$cost - $remaining - 1] + 11 - $now;
                    } else {
                        while ($credits[$key] + $retry * 3 < $cost * 5) {
                            ++$retry;
                        }
                    }
                }
                if ($operation >= 2 && $accepted) {
                    $remaining -= $cost;
                    if ($policy instanceof TokenBucketPolicy) {
                        $credits[$key] -= $cost * 5;
                    } else {
                        for ($j = 0; $j < $cost; ++$j) {
                            $events[$key][] = $now;
                        }
                    }
                }
                $reset = 0;
                if ($policy instanceof TokenBucketPolicy) {
                    while ($credits[$key] + $reset * 3 < 35) {
                        ++$reset;
                    }
                } elseif ($events[$key] !== []) {
                    $last = $policy instanceof FixedWindowPolicy ? $events[$key][0] : max($events[$key]);
                    $reset = $last + 11 - $now;
                }
                if ($operation >= 2) {
                    self::result($limiter->consume((string) $key, $cost), $accepted, $remaining, $reset, $retry);
                }
                $snapshot = $limiter->inspect((string) $key);
                self::same([$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds], [7, $remaining, $reset]);
            }
        }
    }

    public static function models(): void
    {
        $random = new Randomizer(new Mt19937(9173));
        foreach ([1, 2, 7, 19] as $capacity) {
            $clock = new TestClock();
            $window = 17;
            $backend = new InMemoryBackend($clock, 2, 20);
            $limiter = new RateLimiter('rolling', new SlidingWindowLogPolicy($capacity, $window), $backend);
            $events = [];
            for ($i = 0; $i < 3000; ++$i) {
                $clock->ms += $random->getInt(0, 4);
                $now = $clock->ms;
                $events = array_values(array_filter($events, static fn (int $t): bool => $t > $now - $window));
                $cost = $random->getInt(1, $capacity);
                $accepted = count($events) + $cost <= $capacity;
                $retry = $accepted ? 0 : $events[count($events) + $cost - $capacity - 1] + $window - $now;
                if ($accepted) {
                    for ($j = 0; $j < $cost; ++$j) {
                        $events[] = $now;
                    }
                }
                self::result($limiter->consume('a', $cost), $accepted, $capacity - count($events), $events === [] ? 0 : max($events) + $window - $now, $retry);
            }
        }
        foreach ([[1, 3, 17], [5, 3, 1000], [13, 19, 7], [17, 1, 53]] as [$capacity, $rate, $period]) {
            $clock = new TestClock();
            $limiter = new RateLimiter('token', new TokenBucketPolicy($capacity, $rate, $period), new InMemoryBackend($clock, 2, 20));
            // Independent small-range model: retain fractional tokens, refill one millisecond at a time.
            $credit = $capacity * $period;
            for ($i = 0; $i < 3000; ++$i) {
                $elapsed = $random->getInt(0, 23);
                $clock->ms += $elapsed;
                for ($j = 0; $j < $elapsed; ++$j) {
                    $credit = min($capacity * $period, $credit + $rate);
                }
                $cost = $random->getInt(1, $capacity);
                $accepted = $credit >= $cost * $period;
                if ($accepted) {
                    $credit -= $cost * $period;
                }
                $retry = 0;
                while (!$accepted && $credit + $retry * $rate < $cost * $period) {
                    ++$retry;
                }
                $reset = 0;
                while ($credit + $reset * $rate < $capacity * $period) {
                    ++$reset;
                }
                self::result($limiter->consume('a', $cost), $accepted, intdiv($credit, $period), $reset, $retry);
            }
        }
    }

    public static function run(): int
    {
        self::$count = 0;
        self::fixed();
        self::token();
        self::sliding();
        self::boundaries();
        self::advanced();
        self::pressure();
        self::contractEdges();
        self::mixedModel();
        self::models();
        return self::$count;
    }
}
