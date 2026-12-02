<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\{BackendFailureException, ClockRegressionException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{RateLimitBatch, RateLimitCharge, RateLimiter};
use DateTimeImmutable;
use Fiber;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Throwable;

final class ClockScenarios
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
        self::instants();
        self::negativeInstants();
        self::resetLookup();
        self::overlap();
        self::atomicOverlap();
        return self::$checks;
    }

    private static function instants(): void
    {
        foreach ([new FixedWindowPolicy(1, 200), new SlidingWindowLogPolicy(1, 200), new TokenBucketPolicy(1, 1, 200),
            new SlidingWindowCounterPolicy(1, 100), new GcraPolicy(1, 1, 200)] as $policy) {
            $clock = new class implements ClockInterface {
                public DateTimeImmutable $date;
                public int $calls = 0;
                public function now(): DateTimeImmutable
                {
                    ++$this->calls;
                    return $this->date;
                }
            };
            $limiter = new RateLimiter('clock', $policy, new InMemoryBackend($clock, 1, 1));
            // A valid instant may be carried by a subclass with a custom formatter.
            $clock->date = new class ('1970-01-01T00:00:00.200999Z') extends DateTimeImmutable {
                public function format(string $format): string
                {
                    return $format === 'v' ? 'localized' : parent::format($format);
                }
            };
            self::same($limiter->consume('x')->accepted, true);
            self::same($clock->calls, 1);
            // Same truncated millisecond, different timezone and microseconds.
            $clock->date = new DateTimeImmutable('1970-01-01T01:00:00.200001+01:00');
            $snapshot = $limiter->inspect('x');
            self::same([$snapshot->remaining, $snapshot->resetAfterMilliseconds], [0, 200]);
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.399999Z');
            $denied = $limiter->consume('x');
            self::same([$denied->accepted, $denied->retryAfterMilliseconds], [false, 1]);
            // A custom timestamp accessor must not bypass the underlying date value.
            $clock->date = new class ('1970-01-01T00:00:00.399Z') extends DateTimeImmutable {
                public function getTimestamp(): int
                {
                    return 1000;
                }
            };
            self::same($limiter->consume('x')->accepted, false);
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.398999Z');
            self::throws(ClockRegressionException::class, fn () => $limiter->consume('x'));
            // An uninitialized subclass is not a valid instant and cannot change quota.
            $clock->date = new class extends DateTimeImmutable {
                public function __construct() {}
            };
            self::throws(BackendFailureException::class, fn () => $limiter->reset('x'));
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.399Z');
            self::same($limiter->inspect('x')->remaining, 0);
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.400Z');
            self::same($limiter->consume('x')->accepted, true);
            self::same($clock->calls, 8);
        }
    }

    private static function negativeInstants(): void
    {
        $clock = new TestClock();
        // Confirm that the fixture produces actual negative fractional instants
        // rather than throwing during date construction.
        foreach ([-1001 => [-2, '999'], -1000 => [-1, '000'],
            -999 => [-1, '001'], -1 => [-1, '999'], 0 => [0, '000'], 1 => [0, '001']] as $ms => $expected) {
            $clock->ms = $ms;
            $date = $clock->now();
            self::same([$date->getTimestamp(), $date->format('v')], $expected);
        }
        foreach ([new FixedWindowPolicy(1, 2), new SlidingWindowLogPolicy(1, 2), new TokenBucketPolicy(1, 1, 2),
            new SlidingWindowCounterPolicy(1, 1), new GcraPolicy(1, 1, 2)] as $policy) {
            $clock->ms = 0;
            $backend = new InMemoryBackend($clock, 1, 1);
            $limiter = new RateLimiter('negative', $policy, $backend);
            self::same($limiter->consume('x')->accepted, true);
            foreach ([-1, -999, -1000, -1001] as $ms) {
                $clock->ms = $ms;
                foreach ([fn () => $limiter->consume('x'), fn () => $limiter->inspect('x'),
                    fn () => $limiter->reset('x'), fn () => $backend->pruneExpired(1)] as $operation) {
                    self::throws(BackendFailureException::class, $operation);
                }
            }
            $clock->ms = 0;
            $snapshot = $limiter->inspect('x');
            self::same([$snapshot->remaining, $snapshot->resetAfterMilliseconds], [0, 2]);
            $clock->ms = 1;
            self::same($limiter->consume('x')->retryAfterMilliseconds, 1);
            $clock->ms = 2;
            self::same($limiter->consume('x')->accepted, true);
        }
    }

    /** Every reset observes time once, including absence, mismatch and expiry. */
    private static function resetLookup(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 1, 2, 1);
        $old = new RateLimiter('reset-lookup', new SlidingWindowLogPolicy(2, 2), $backend);
        $changed = new RateLimiter('reset-lookup', new FixedWindowPolicy(1, 10), $backend);
        $other = new RateLimiter('reset-lookup-other', new SlidingWindowLogPolicy(1, 2), $backend);

        $calls = $clock->calls;
        $old->reset('absent');
        self::same($clock->calls, $calls + 1);
        self::same($old->consume('x')->accepted, true);

        $calls = $clock->calls;
        self::throws(\Componenta\RateLimiter\Exception\PolicyMismatchException::class, fn () => $changed->reset('x'));
        self::same($clock->calls, $calls + 1);
        self::same($old->inspect('x')->remaining, 1);

        $calls = $clock->calls;
        $old->reset('x');
        self::same($clock->calls, $calls + 1);
        // Both the key and journal-entry budgets must have been released.
        self::same($other->consume('y')->accepted, true);
        $other->reset('y');
        self::same($old->consume('x')->accepted, true);

        $clock->ms = 2;
        $calls = $clock->calls;
        // A logically expired record no longer owns the policy identity.
        $changed->reset('x');
        self::same($clock->calls, $calls + 1);
        self::same($other->consume('y')->accepted, true);
        $other->reset('y');
        self::same($changed->consume('x')->accepted, true);

        $clock->ms = 1;
        $calls = $clock->calls;
        self::throws(ClockRegressionException::class, fn () => $changed->reset('x'));
        self::same($clock->calls, $calls + 1);
        $clock->ms = 2;
        self::same($changed->inspect('x')->remaining, 0);
    }

    private static function overlap(): void
    {
        $clock = new class implements ClockInterface {
            public bool $suspend = true;
            public int $calls = 0;
            public function now(): DateTimeImmutable
            {
                ++$this->calls;
                if ($this->suspend) {
                    Fiber::suspend();
                }
                return new DateTimeImmutable('1970-01-01T00:00:00Z');
            }
        };
        $backend = new InMemoryBackend($clock, 2, 1);
        $limiter = new RateLimiter('fiber', new FixedWindowPolicy(1, 100), $backend);
        $fiber = new Fiber(fn () => $limiter->consume('x'));
        $fiber->start();
        self::same($fiber->isSuspended(), true);
        self::throws(BackendFailureException::class, fn () => $limiter->consume('y'));
        self::throws(BackendFailureException::class, fn () => $limiter->inspect('x'));
        self::throws(BackendFailureException::class, fn () => $limiter->reset('x'));
        self::throws(BackendFailureException::class, fn () => $backend->pruneExpired(1));
        self::same($clock->calls, 1);
        $fiber->resume();
        self::same($fiber->getReturn()->accepted, true);
        $clock->suspend = false;
        self::same($limiter->consume('x')->accepted, false);
        // Abort a second suspended clock observation. No debit or busy leak.
        $clock->suspend = true;
        $fiber = new Fiber(fn () => $limiter->consume('y'));
        $fiber->start();
        self::throws(BackendFailureException::class, fn () => $fiber->throw(new RuntimeException('cancelled')));
        self::same($fiber->isTerminated(), true);
        $clock->suspend = false;
        self::same($limiter->inspect('y')->remaining, 1);
        self::same($limiter->consume('y')->accepted, true);
        self::same($limiter->inspect('x')->remaining, 0);
        // Abandoning a suspended clock call must release the guard without debit.
        $limiter->reset('y');
        $clock->suspend = true;
        $fiber = new Fiber(fn () => $limiter->consume('y'));
        $fiber->start();
        self::same($fiber->isSuspended(), true);
        unset($fiber);
        gc_collect_cycles();
        $clock->suspend = false;
        self::same($limiter->inspect('y')->remaining, 1);
        // Cleanup itself also owns the operation guard.
        $clock->suspend = true;
        $fiber = new Fiber(fn () => $backend->pruneExpired(1));
        $fiber->start();
        self::throws(BackendFailureException::class, fn () => $limiter->consume('y'));
        self::throws(BackendFailureException::class, fn () => $backend->pruneExpired(1));
        unset($fiber);
        gc_collect_cycles();
        $clock->suspend = false;
        self::same($limiter->consume('y')->accepted, true);
        self::same($limiter->inspect('x')->remaining, 0);
    }

    /** The same operation guard protects all public entry points in both directions. */
    public static function atomicOverlap(): void
    {
        $clock = new class implements ClockInterface {
            public bool $suspend = false;
            public int $calls = 0;
            public function now(): DateTimeImmutable
            {
                ++$this->calls;
                if ($this->suspend) {
                    Fiber::suspend();
                }
                return new DateTimeImmutable('1970-01-01T00:00:00Z');
            }
        };
        $backend = new InMemoryBackend($clock, 2, 4);
        $a = RateLimitCharge::from('atomic-fiber', 'a', new FixedWindowPolicy(4, 100));
        $b = RateLimitCharge::from('atomic-fiber', 'b', new SlidingWindowLogPolicy(4, 100));
        $batch = new RateLimitBatch($a, $b);
        $consume = fn () => $backend->consume($a->key, $a->policy, 1);
        $inspect = fn () => $backend->inspect($a->key, $a->policy);
        $reset = fn () => $backend->reset($a->key, $a->policy);
        $prune = fn () => $backend->pruneExpired(1);
        $atomic = fn () => $backend->consumeMany($batch);
        $operations = [$consume, $inspect, $reset, $prune, $atomic];
        self::same($consume()->accepted, true);

        // A suspended batch excludes every competing operation before it
        // samples the clock, then commits the original request exactly once.
        $clock->suspend = true;
        $fiber = new Fiber($atomic);
        $fiber->start();
        self::same($fiber->isSuspended(), true);
        $calls = $clock->calls;
        foreach ($operations as $operation) {
            self::throws(BackendFailureException::class, $operation);
        }
        self::same($clock->calls, $calls);
        $fiber->resume();
        $result = $fiber->getReturn();
        self::same($result->accepted, true);
        self::same(array_map(static fn ($snapshot): int => $snapshot->remaining, $result->snapshots), [2, 3]);

        // Cancellation and abandonment before the clock returns must not
        // debit either charge or leave the backend permanently busy.
        foreach ([false, true] as $abandon) {
            $fiber = new Fiber($atomic);
            $fiber->start();
            self::same($fiber->isSuspended(), true);
            if ($abandon) {
                unset($fiber);
                gc_collect_cycles();
            } else {
                self::throws(BackendFailureException::class, fn () => $fiber->throw(new RuntimeException('cancelled')));
                self::same($fiber->isTerminated(), true);
                unset($fiber);
            }
            $clock->suspend = false;
            self::same($inspect()->remaining, 2);
            self::same($backend->inspect($b->key, $b->policy)->remaining, 3);
            $clock->suspend = true;
        }

        // A suspended single-key operation or cleanup also excludes a batch.
        foreach ([$consume, $inspect, $reset, $prune] as $operation) {
            $fiber = new Fiber($operation);
            $fiber->start();
            self::same($fiber->isSuspended(), true);
            $calls = $clock->calls;
            self::throws(BackendFailureException::class, $atomic);
            self::same($clock->calls, $calls);
            unset($fiber);
            gc_collect_cycles();
        }
        $clock->suspend = false;
        self::same($inspect()->remaining, 2);
        self::same($backend->inspect($b->key, $b->policy)->remaining, 3);
        $result = $atomic();
        self::same($result->accepted, true);
        self::same(array_map(static fn ($snapshot): int => $snapshot->remaining, $result->snapshots), [1, 2]);
    }
}
