<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\PolicyMismatchException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{AtomicMultiBucketBackendInterface, CompositeRateLimitResult, RateLimitBackendInterface, RateLimitBatch, RateLimitCharge, RateLimitResult, RateLimitSnapshot};
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

/** Deterministic contract suite: no access to backend implementation internals. */
final class BackendConformance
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

    /**
     * Each fixture supplies a fresh isolated backend supporting the tested policies
     * and a function that advances its authoritative clock by integer milliseconds.
     * @param callable(): array{RateLimitBackendInterface, callable(int): void} $fixture
     */
    public static function run(callable $fixture): int
    {
        return self::runCases($fixture, [
            self::fixedWindowCase(),
            [new SlidingWindowLogPolicy(4, 8), new SlidingWindowLogPolicy(5, 8), 8, 8, 2, 8],
            [new TokenBucketPolicy(4, 2, 4), new TokenBucketPolicy(5, 2, 4), 6, 2, 0, 8],
            [new GcraPolicy(4, 2, 4), new GcraPolicy(5, 2, 4), 6, 2, 0, 8],
            // A one-millisecond window is aligned for every valid initial instant.
            [new SlidingWindowCounterPolicy(4, 1), new SlidingWindowCounterPolicy(5, 1), 2, 2, 2, 2],
        ]);
    }

    /** @param callable(): array{RateLimitBackendInterface, callable(int): void} $fixture */
    public static function runFixedWindow(callable $fixture): int
    {
        return self::runCases($fixture, [self::fixedWindowCase()]);
    }

    /** @return array{FixedWindowPolicy, FixedWindowPolicy, int, int, int, int} */
    private static function fixedWindowCase(): array
    {
        return [new FixedWindowPolicy(4, 8), new FixedWindowPolicy(5, 8), 8, 8, 2, 8];
    }

    /** Run only the explicitly supplied policy cases; full conformance still uses all five. */
    private static function runCases(callable $fixture, array $cases): int
    {
        self::$checks = 0;
        foreach ($cases as [$policy, $changed, $initialReset, $retry, $afterRetry, $afterReset]) {
            [$backend, $advance] = $fixture();
            $key = BucketKey::from('conformance', 'x');
            $other = BucketKey::from('conformance', 'y');
            self::same(self::snapshot($backend->inspect($key, $policy)), [4, 4, 0]);
            foreach ([0, -1, 5, PHP_INT_MAX] as $cost) {
                self::throws(InvalidArgumentException::class, fn () => $backend->consume($key, $policy, $cost));
            }
            $first = $backend->consume($key, $policy, 3);
            self::same(self::result($first), [true, 4, 1, $initialReset, 0]);
            self::same(self::result($backend->consume($key, $policy, 2)), [false, 4, 1, $initialReset, $retry]);
            self::same(self::snapshot($backend->inspect($key, $policy)), [4, 1, $initialReset]);
            self::throws(PolicyMismatchException::class, fn () => $backend->consume($key, $changed, 1));
            self::throws(PolicyMismatchException::class, fn () => $backend->inspect($key, $changed));
            self::throws(PolicyMismatchException::class, fn () => $backend->reset($key, $changed));
            self::same(self::snapshot($backend->inspect($key, $policy)), [4, 1, $initialReset]);
            $advance($retry - 1);
            $early = $backend->consume($key, $policy, 2);
            self::same([$early->accepted, $early->retryAfterMilliseconds], [false, 1]);
            $advance(1);
            self::same(self::result($backend->consume($key, $policy, 2)), [true, 4, $afterRetry, $afterReset, 0]);
            self::same(self::result($first), [true, 4, 1, $initialReset, 0]);
            self::same($backend->consume($other, $policy, 4)->accepted, true);
            $backend->reset($key, $policy);
            $backend->reset($key, $policy);
            self::same(self::snapshot($backend->inspect($key, $policy)), [4, 4, 0]);
            self::same($backend->inspect($other, $policy)->remaining, 0);
            self::same($backend->inspect($key, $changed)->limit, 5);
            $backend->reset($other, $policy);
            self::same(self::snapshot($backend->inspect($other, $policy)), [4, 4, 0]);
        }
        return self::$checks;
    }

    /** @return array{bool, list<array{int, int, int}>, int} */
    private static function batchResult(CompositeRateLimitResult $result): array
    {
        return [$result->accepted, array_map(self::snapshot(...), $result->snapshots), $result->retryAfterMilliseconds];
    }

    /**
     * Reusable optional multi-bucket contract, with no memory-backend-specific
     * assumptions. The fixture must permit at least six buckets and five
     * simultaneous charges in one atomic domain, with a controllable clock.
     * @param callable(): array{RateLimitBackendInterface&AtomicMultiBucketBackendInterface, callable(int): void} $fixture
     */
    public static function runAtomic(callable $fixture): int
    {
        self::$checks = 0;
        [$backend, $advance] = $fixture();
        $charges = [
            RateLimitCharge::from('atomic-conformance', 'fixed', new FixedWindowPolicy(4, 9), 3),
            RateLimitCharge::from('atomic-conformance', 'log', new SlidingWindowLogPolicy(5, 7), 4),
            RateLimitCharge::from('atomic-conformance', 'counter', new SlidingWindowCounterPolicy(3, 1), 2),
            RateLimitCharge::from('atomic-conformance', 'token', new TokenBucketPolicy(6, 2, 4), 5),
            RateLimitCharge::from('atomic-conformance', 'gcra', new GcraPolicy(5, 1, 3), 4),
        ];
        $batch = new RateLimitBatch(...$charges);
        $reverse = new RateLimitBatch(...array_reverse($charges));
        foreach ($charges as $charge) {
            self::same(self::snapshot($backend->inspect($charge->key, $charge->policy)), [$charge->policy->capacity, $charge->policy->capacity, 0]);
        }

        $expected = [[4, 1, 9], [5, 1, 7], [3, 1, 2], [6, 1, 10], [5, 1, 12]];
        $first = $backend->consumeMany($batch);
        self::same(self::batchResult($first), [true, $expected, 0]);
        self::same(self::batchResult($backend->consumeMany($reverse)), [false, array_reverse($expected), 9]);
        foreach ($charges as $index => $charge) {
            self::same(self::snapshot($backend->inspect($charge->key, $charge->policy)), $expected[$index]);
        }

        // A mismatch after an eligible absent bucket, and vice versa, must
        // reject the entire batch even if no quota debit would otherwise fit.
        $missing = RateLimitCharge::from('atomic-conformance', 'missing', new FixedWindowPolicy(2, 10));
        $changed = new RateLimitCharge($charges[0]->key, new FixedWindowPolicy(5, 9));
        foreach ([
            new RateLimitBatch($missing, $changed),
            new RateLimitBatch($changed, $missing),
            // The rolling log is already denying; an invalid policy must
            // still be reported instead of hidden behind that quota denial.
            new RateLimitBatch($charges[1], $missing, $changed),
            new RateLimitBatch($changed, $missing, $charges[1]),
        ] as $invalid) {
            self::throws(PolicyMismatchException::class, fn () => $backend->consumeMany($invalid));
            self::same(self::snapshot($backend->inspect($missing->key, $missing->policy)), [2, 2, 0]);
            foreach ($charges as $index => $charge) {
                self::same(self::snapshot($backend->inspect($charge->key, $charge->policy)), $expected[$index]);
            }
        }

        // Retry exactly one tick too early: the already recovered buckets
        // cannot be charged when the fixed window and GCRA still deny.
        $advance(8);
        $early = [[4, 1, 1], [5, 5, 0], [3, 3, 0], [6, 5, 2], [5, 3, 4]];
        self::same(self::batchResult($backend->consumeMany($batch)), [false, $early, 1]);
        foreach ($charges as $index => $charge) {
            self::same(self::snapshot($backend->inspect($charge->key, $charge->policy)), $early[$index]);
        }
        $advance(1);
        $after = [[4, 1, 9], [5, 1, 7], [3, 1, 2], [6, 0, 11], [5, 0, 15]];
        self::same(self::batchResult($backend->consumeMany($batch)), [true, $after, 0]);
        self::same(self::batchResult($first), [true, $expected, 0]);

        // Single-bucket consumption, reset and batch admission share state.
        self::same(self::result($backend->consume($charges[0]->key, $charges[0]->policy, 1)), [true, 4, 0, 9, 0]);
        $backend->reset($charges[0]->key, $charges[0]->policy);
        $denied = [[4, 4, 0], ...array_slice($after, 1)];
        self::same(self::batchResult($backend->consumeMany($batch)), [false, $denied, 12]);
        self::same(self::snapshot($backend->inspect($charges[0]->key, $charges[0]->policy)), [4, 4, 0]);
        $advance(15);
        self::same(self::batchResult($backend->consumeMany($batch)), [true, $expected, 0]);
        return self::$checks;
    }

    public static function memoryAtomic(): int
    {
        return self::runAtomic(static function (): array {
            $clock = new TestClock();
            return [new InMemoryBackend($clock, 8, 16, 32), static function (int $milliseconds) use ($clock): void {
                $clock->ms += $milliseconds;
            }];
        });
    }

    public static function memory(): int
    {
        return self::run(static function (): array {
            $clock = new TestClock();
            return [new InMemoryBackend($clock, 8, 16, 32), static function (int $milliseconds) use ($clock): void {
                $clock->ms += $milliseconds;
            }];
        });
    }
}
