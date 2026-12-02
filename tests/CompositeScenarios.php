<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, ClockRegressionException, IndeterminateOperationException, PolicyMismatchException, RateLimiterExceptionInterface, UnsupportedPolicyException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{AtomicMultiBucketBackendInterface, BucketKey, CompositeRateLimiter, CompositeRateLimitResult, RateLimitBatch, RateLimitCharge, RateLimitSnapshot};
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;

final class CompositeScenarios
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
    private static function throws(string $type, callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            self::same($e::class, $type);
            return $e;
        }
        throw new RuntimeException('Expected ' . $type);
    }

    /** @return array{int, int, int} */
    private static function snapshot(RateLimitSnapshot $snapshot): array
    {
        return [$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds];
    }

    /** @return array{bool, list<array{int, int, int}>, int} */
    private static function result(CompositeRateLimitResult $result): array
    {
        return [$result->accepted, array_map(self::snapshot(...), $result->snapshots), $result->retryAfterMilliseconds];
    }

    public static function atomicDecisions(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 8, 8);
        $limiter = new CompositeRateLimiter($backend);
        $ip = RateLimitCharge::from('ip', 'a', new FixedWindowPolicy(5, 10), 2);
        $user = RateLimitCharge::from('user', 'b', new SlidingWindowLogPolicy(3, 8), 3);
        $global = RateLimitCharge::from('global', 'all', new GcraPolicy(2, 1, 5), 2);

        $calls = $clock->calls;
        $first = $limiter->consume($ip, $user, $global);
        self::same($clock->calls, $calls + 1);
        self::same(self::result($first), [true, [[5, 3, 10], [3, 0, 8], [2, 0, 10]], 0]);
        $calls = $clock->calls;
        $denied = $limiter->consume($ip, $user, $global);
        self::same($clock->calls, $calls + 1);
        self::same(self::result($denied), [false, [[5, 3, 10], [3, 0, 8], [2, 0, 10]], 10]);
        $clock->ms = 8;
        self::same(self::result($limiter->consume($user, $ip, $global)),
            [false, [[3, 3, 0], [5, 3, 2], [2, 1, 2]], 2]);
        self::same($backend->inspect($user->key, $user->policy)->remaining, 3);
        self::same($backend->inspect($ip->key, $ip->policy)->remaining, 3);
        $clock->ms = 10;
        self::same(self::result($limiter->consume($ip, $user, $global)), self::result($first));
        self::same(self::result($first), [true, [[5, 3, 10], [3, 0, 8], [2, 0, 10]], 0]);

        // A later mismatched policy must not spend an earlier eligible quota.
        $wrong = RateLimitCharge::from('user', 'b', new FixedWindowPolicy(3, 8));
        self::throws(PolicyMismatchException::class, fn () => $limiter->consume($ip, $wrong));
        self::same($backend->inspect($ip->key, $ip->policy)->remaining, 3);
        $calls = $clock->calls;
        self::throws(InvalidArgumentException::class, fn () => $limiter->consume($ip, $ip));
        self::throws(InvalidArgumentException::class, fn () => $limiter->consume($user, $wrong));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitCharge($ip->key, $ip->policy, 6));
        self::throws(InvalidArgumentException::class, fn () => new RateLimitCharge($ip->key, $ip->policy, 0));
        self::same($clock->calls, $calls);
        $unsupported = RateLimitCharge::from('big', 'x', new SlidingWindowLogPolicy(9, 9));
        self::throws(UnsupportedPolicyException::class, fn () => $limiter->consume($ip, $unsupported));
        self::throws(UnsupportedPolicyException::class, fn () => $limiter->consume($user, $unsupported));
        self::throws(UnsupportedPolicyException::class, fn () => $limiter->consume($unsupported, $user));
        self::same($clock->calls, $calls);
        $clock->fail = true;
        self::throws(BackendFailureException::class, fn () => $limiter->consume($ip, $user));
        $clock->fail = false;
        $clock->ms = 9;
        self::throws(ClockRegressionException::class, fn () => $limiter->consume($ip, $user));
        $clock->ms = 10;
        self::same($backend->inspect($ip->key, $ip->policy)->remaining, 3);
    }

    public static function denialPositions(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 32, 16, 64);
        $limiter = new CompositeRateLimiter($backend);
        $policies = [
            new FixedWindowPolicy(12, 16),
            new SlidingWindowLogPolicy(12, 16),
            new SlidingWindowCounterPolicy(12, 8),
            new TokenBucketPolicy(12, 3, 5),
            new GcraPolicy(12, 3, 5),
        ];
        $eligible = [];
        foreach ($policies as $i => $policy) {
            $live = RateLimitCharge::from('denial-position', 'live-' . $i, $policy, 2);
            $fresh = RateLimitCharge::from('denial-position', 'fresh-' . $i, $policy, 3);
            // Each policy has a live partially charged bucket and an absent
            // bucket. At time 17 the log has an expired prefix, the counter
            // has rolled over, and continuous quotas have fractional credit.
            $eligible[] = $live;
            $eligible[] = $fresh;
        }
        $early = RateLimitCharge::from('denial-position', 'early', new FixedWindowPolicy(1, 25));
        $late = RateLimitCharge::from('denial-position', 'late', new FixedWindowPolicy(1, 40));
        $clock->ms = 0;
        // Seed just the log at time zero to exercise partial expiry.
        self::same($backend->consume($eligible[2]->key, $eligible[2]->policy, 2)->accepted, true);
        $clock->ms = 10;
        foreach ([0, 2, 4] as $i) {
            self::same($backend->consume($eligible[$i]->key, $eligible[$i]->policy, 2)->accepted, true);
        }
        $clock->ms = 15;
        foreach ([6, 8] as $i) {
            self::same($backend->consume($eligible[$i]->key, $eligible[$i]->policy, 6)->accepted, true);
        }
        self::same($backend->consume($early->key, $early->policy, 1)->accepted, true);
        self::same($backend->consume($late->key, $late->policy, 1)->accepted, true);
        $clock->ms = 17;

        // Exercise eligible and denying members on both sides of the first
        // denial, and ensure the later, longer denial is not skipped.
        foreach ([
            [$early, ...$eligible, $late],
            [...array_slice($eligible, 0, 5), $early, ...array_slice($eligible, 5), $late],
            [...$eligible, $early, $late],
            [$late, ...array_reverse($eligible), $early],
        ] as $charges) {
            $expected = array_map(fn (RateLimitCharge $charge): array => self::snapshot($backend->inspect($charge->key, $charge->policy)), $charges);
            $calls = $clock->calls;
            self::same(self::result($limiter->consume(...$charges)), [false, $expected, 38]);
            self::same($clock->calls, $calls + 1);
            foreach ($charges as $i => $charge) {
                self::same(self::snapshot($backend->inspect($charge->key, $charge->policy)), $expected[$i]);
            }
        }
        $wrong = new RateLimitCharge($eligible[0]->key, new FixedWindowPolicy(13, 16));
        self::throws(PolicyMismatchException::class, fn () => $limiter->consume($early, $eligible[1], $wrong));
        self::same($backend->inspect($eligible[1]->key, $eligible[1]->policy)->remaining, 12);
        // All eligible members must still commit exactly once afterwards.
        $result = $limiter->consume(...$eligible);
        self::same($result->accepted, true);
        foreach ($eligible as $i => $charge) {
            self::same(self::snapshot($backend->inspect($charge->key, $charge->policy)), self::snapshot($result->snapshots[$i]));
        }
    }

    public static function committedDeadlines(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 5, 8, 2);
        $limiter = new CompositeRateLimiter($backend);
        $policies = [
            new FixedWindowPolicy(8, 10),
            new SlidingWindowLogPolicy(8, 10),
            new SlidingWindowCounterPolicy(8, 5),
            new TokenBucketPolicy(8, 1, 3),
            new GcraPolicy(8, 1, 3),
        ];
        $charges = [];
        foreach ($policies as $i => $policy) {
            $charge = RateLimitCharge::from('commit-deadline', (string) $i, $policy);
            $charges[] = $charge;
            self::same($backend->consume($charge->key, $policy, 1)->accepted, true);
        }
        // Every same-tick journal debit coalesces. Fixed and counter
        // deadlines are unchanged; continuous deadlines move forward.
        self::same(self::result($limiter->consume(...$charges)),
            [true, [[8, 6, 10], [8, 6, 10], [8, 6, 10], [8, 6, 6], [8, 6, 6]], 0]);
        $clock->ms = 1;
        self::same(self::result($limiter->consume(...$charges)),
            [true, [[8, 5, 9], [8, 5, 10], [8, 5, 9], [8, 5, 8], [8, 5, 8]], 0]);
        $log = $charges[1];
        self::same($backend->consume($log->key, $log->policy, 1)->snapshot->remaining, 4);

        // Exactly two timestamps are retained; same-tick admission must
        // not double-charge the storage budget, and a new tick must fail.
        $clock->ms = 2;
        self::throws(BackendCapacityException::class, fn () => $limiter->consume($charges[0], $log));
        self::same($backend->inspect($charges[0]->key, $charges[0]->policy)->remaining, 5);
        self::same($backend->inspect($log->key, $log->policy)->remaining, 4);

        // Verify all heap deadlines through actual maintenance, without
        // inspecting/removing the expiring buckets first.
        foreach ([8 => 0, 9 => 2, 10 => 2, 11 => 1, 12 => 0] as $at => $expected) {
            $clock->ms = $at;
            self::same($backend->pruneExpired(5), $expected);
        }
        self::same($limiter->consume(...$charges)->accepted, true);
    }

    public static function capacity(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 4, 2, 3);
        $limiter = new CompositeRateLimiter($backend);
        $p = new SlidingWindowLogPolicy(4, 10);
        $a = RateLimitCharge::from('log', 'a', $p);
        $b = RateLimitCharge::from('log', 'b', $p);
        $c = RateLimitCharge::from('fixed', 'c', new FixedWindowPolicy(2, 100));
        $d = RateLimitCharge::from('fixed', 'd', new FixedWindowPolicy(2, 100));
        self::same($limiter->consume($a, $b)->accepted, true);
        // Same millisecond coalescing requires no additional entry.
        self::same($limiter->consume($a, $b)->accepted, true);
        $clock->ms = 1;
        self::throws(BackendCapacityException::class, fn () => $limiter->consume($a, $b));
        self::same($backend->inspect($a->key, $p)->remaining, 2);
        self::same($backend->inspect($b->key, $p)->remaining, 2);
        self::throws(BackendCapacityException::class, fn () => $limiter->consume($a, $c));
        self::same($backend->inspect($a->key, $p)->remaining, 2);
        // Denied batch does not require room for uncharged missing keys.
        $heavy = new RateLimitCharge($a->key, $p, 3);
        self::same(self::result($limiter->consume($c, $heavy)), [false, [[2, 2, 0], [4, 2, 9]], 9]);
        $calls = $clock->calls;
        self::throws(BackendCapacityException::class, fn () => $limiter->consume($a, $b, $c, $d));
        self::same($clock->calls, $calls);
        // Expired buckets can be reclaimed as a group, not just one per batch.
        $clock->ms = 10;
        self::same($limiter->consume($c, $d)->accepted, true);
        self::same($backend->inspect($a->key, $p)->remaining, 4);
        self::same($backend->inspect($b->key, $p)->remaining, 4);
        self::same($backend->inspect($c->key, $c->policy)->remaining, 1);
        self::same($backend->inspect($d->key, $d->policy)->remaining, 1);

        // Entry pressure on one candidate must not debit another policy.
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 4, 1);
        $limiter = new CompositeRateLimiter($backend);
        self::throws(BackendCapacityException::class, fn () => $limiter->consume($a, $b, $c));
        self::same($backend->inspect($a->key, $p)->remaining, 4);
        self::same($backend->inspect($b->key, $p)->remaining, 4);
        self::same($backend->inspect($c->key, $c->policy)->remaining, 2);

        // Multiple active foreign logs each have one reclaimable expired entry.
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 4, 4);
        $limiter = new CompositeRateLimiter($backend);
        $foreignA = RateLimitCharge::from('log', 'foreign-a', $p);
        $foreignB = RateLimitCharge::from('log', 'foreign-b', $p);
        self::same($limiter->consume($foreignA, $foreignB)->accepted, true);
        $clock->ms = 5;
        self::same($limiter->consume($foreignA, $foreignB)->accepted, true);
        $clock->ms = 10;
        self::same($limiter->consume($a, $b)->accepted, true);
        self::same($backend->inspect($foreignA->key, $p)->remaining, 3);
        self::same($backend->inspect($foreignB->key, $p)->remaining, 3);
        self::same($backend->inspect($a->key, $p)->remaining, 3);
        self::same($backend->inspect($b->key, $p)->remaining, 3);
    }

    public static function batchBoundaries(): void
    {
        $clock = new TestClock();
        $policy = new FixedWindowPolicy(2, 10);
        $backend = new InMemoryBackend($clock, 129, 1);
        $limiter = new CompositeRateLimiter($backend);
        $charges = [];
        for ($i = 0; $i < 129; ++$i) {
            $charges[] = new RateLimitCharge(BucketKey::from('bound', (string) $i), $policy);
        }
        self::same($charges[0]->cost, 1);
        $calls = $clock->calls;
        self::throws(BackendCapacityException::class, fn () => $limiter->consume(...$charges));
        self::same($clock->calls, $calls);
        $result = $limiter->consume(...array_slice($charges, 0, 128));
        self::same($clock->calls, $calls + 1);
        self::same(count($result->snapshots), 128);
        self::same($result->accepted, true);
        foreach (array_slice($charges, 0, 128) as $i => $charge) {
            self::same(self::snapshot($result->snapshots[$i]), [2, 1, 10]);
            self::same($backend->inspect($charge->key, $policy)->remaining, 1);
        }
        self::same($backend->inspect($charges[128]->key, $policy)->remaining, 2);

        // A valid batch length does not imply enough space for its new keys.
        // Check the whole batch, not just the first failing allocation.
        $backend = new InMemoryBackend($clock, 2, 1, 2, 3);
        $limiter = new CompositeRateLimiter($backend);
        $a = $charges[0];
        $b = $charges[1];
        $c = $charges[2];
        self::throws(BackendCapacityException::class, fn () => $limiter->consume($a, $b, $c));
        foreach ([$a, $b, $c] as $charge) {
            self::same($backend->inspect($charge->key, $policy)->remaining, 2);
        }
        self::same($limiter->consume($a)->accepted, true);
        self::throws(BackendCapacityException::class, fn () => $limiter->consume($a, $b, $c));
        self::same($backend->inspect($a->key, $policy)->remaining, 1);
        self::same($backend->inspect($b->key, $policy)->remaining, 2);
        self::same($backend->inspect($c->key, $policy)->remaining, 2);

        // The largest policy horizon governs the one shared clock sample,
        // irrespective of charge order or whether a shorter policy could fit.
        $max = 4503599627370495;
        foreach ([false, true] as $reverse) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 3, 1);
            $limiter = new CompositeRateLimiter($backend);
            $short = RateLimitCharge::from('short', 'x', new FixedWindowPolicy(2, 1));
            $long = RateLimitCharge::from('long', 'x', new SlidingWindowCounterPolicy(1, 2));
            $charges = $reverse ? [$long, $short] : [$short, $long];
            $clock->ms = $max - 4;
            self::same($limiter->consume(...$charges)->accepted, true);
            $clock->ms = $max - 3;
            $calls = $clock->calls;
            self::throws(BackendFailureException::class, fn () => $limiter->consume(...$charges));
            self::same($clock->calls, $calls + 1);
            // A rejected time sample must not advance high-water or change quota.
            $clock->ms = $max - 4;
            self::same($backend->inspect($short->key, $short->policy)->remaining, 1);
            self::same($backend->inspect($long->key, $long->policy)->remaining, 0);
        }
    }

    public static function drainAndRefill(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 5, 2, 1, 5);
        $limiter = new CompositeRateLimiter($backend);
        $policies = [
            new FixedWindowPolicy(2, 8),
            new SlidingWindowLogPolicy(2, 8),
            new SlidingWindowCounterPolicy(2, 4),
            new TokenBucketPolicy(2, 1, 4),
            new GcraPolicy(2, 1, 4),
        ];
        $previous = [];
        $expected = array_fill(0, 5, [2, 0, 8]);
        for ($cycle = 0; $cycle < 6; ++$cycle) {
            $charges = [];
            foreach ($policies as $i => $policy) {
                // Use a different namespace on every cycle, so ordinary
                // admission must reclaim expired foreign keys from the heaps.
                $charges[] = RateLimitCharge::from('drain-' . $cycle, (string) $i, $policy, 2);
            }
            $result = $limiter->consume(...$charges);
            self::same(self::result($result), [true, $expected, 0]);
            self::same($backend->pruneExpired(5), 0);
            foreach ($previous as $charge) {
                self::same(self::snapshot($backend->inspect($charge->key, $charge->policy)), [2, 2, 0]);
            }
            $missing = RateLimitCharge::from('future', 'x', $policies[0]);
            self::throws(BackendCapacityException::class, fn () => $limiter->consume($missing));
            // Logical denial takes precedence over resource admission for
            // an otherwise uncharged missing key.
            $denied = $limiter->consume($missing, ...array_slice($charges, 0, 4));
            self::same(self::result($denied), [false, [[2, 2, 0], ...array_slice($expected, 0, 4)], 8]);
            self::same($backend->pruneExpired(5), 0);
            foreach ($charges as $charge) {
                self::same(self::snapshot($backend->inspect($charge->key, $charge->policy)), [2, 0, 8]);
            }
            $clock->ms += 8;
            // Alternate explicit bounded draining and lazy reclamation by
            // the next batch; both paths must release the final index entry.
            if ($cycle % 2 !== 0) {
                self::same($backend->pruneExpired(2), 2);
                self::same($backend->pruneExpired(5), 3);
                self::same($backend->pruneExpired(5), 0);
                --$clock->ms;
                self::throws(ClockRegressionException::class, fn () => $limiter->consume($missing));
                ++$clock->ms;
            }
            $previous = $charges;
        }
    }

    public static function reentrancy(): void
    {
        $clock = new class implements ClockInterface {
            public ?CompositeRateLimiter $limiter = null;
            public ?RateLimitCharge $charge = null;
            public bool $overlap = false;

            public function now(): DateTimeImmutable
            {
                if ($this->overlap && $this->charge !== null) {
                    $this->limiter?->consume($this->charge);
                }
                return new DateTimeImmutable('1970-01-01T00:00:00.001Z');
            }
        };
        $backend = new InMemoryBackend($clock, 2, 1);
        $limiter = new CompositeRateLimiter($backend);
        $charge = RateLimitCharge::from('fixed', 'x', new FixedWindowPolicy(1, 8));
        $clock->limiter = $limiter;
        $clock->charge = $charge;
        $clock->overlap = true;
        self::throws(BackendFailureException::class, fn () => $limiter->consume($charge));
        $clock->overlap = false;
        self::same($backend->inspect($charge->key, $charge->policy)->remaining, 1);
        self::same($limiter->consume($charge)->accepted, true);
    }

    public static function model(): void
    {
        $clock = new TestClock();
        $actual = new InMemoryBackend($clock, 12, 12, 120);
        $mirror = new InMemoryBackend($clock, 12, 12, 120);
        $limiter = new CompositeRateLimiter($actual);
        $policies = [
            new FixedWindowPolicy(7, 9), new SlidingWindowLogPolicy(8, 12),
            new SlidingWindowCounterPolicy(6, 8), new TokenBucketPolicy(9, 2, 7),
            new GcraPolicy(5, 3, 11),
        ];
        $rng = new Randomizer(new Mt19937(13574));
        for ($i = 0; $i < 3000; ++$i) {
            $clock->ms += $rng->getInt(0, 10);
            $charges = [];
            $accepted = true;
            $retry = 0;
            $expected = [];
            foreach ($policies as $n => $policy) {
                if ($rng->getInt(0, 2) === 0) {
                    continue;
                }
                $charge = RateLimitCharge::from('model-' . $n, 'x', $policy, $rng->getInt(1, $policy->capacity));
                if ($rng->getInt(0, 31) === 0) {
                    $actual->reset($charge->key, $policy);
                    $mirror->reset($charge->key, $policy);
                }
                $charges[] = $charge;
                $before = $mirror->inspect($charge->key, $policy);
                $expected[] = self::snapshot($before);
                if ($before->remaining < $charge->cost) {
                    $accepted = false;
                    $denial = $mirror->consume($charge->key, $policy, $charge->cost);
                    self::same($denial->accepted, false);
                    $retry = max($retry, $denial->retryAfterMilliseconds);
                }
            }
            if ($charges === []) {
                continue;
            }
            if ($accepted) {
                $expected = [];
                foreach ($charges as $charge) {
                    $decision = $mirror->consume($charge->key, $charge->policy, $charge->cost);
                    self::same($decision->accepted, true);
                    $expected[] = self::snapshot($decision->snapshot);
                }
            }
            $calls = $clock->calls;
            $result = $limiter->consume(...$charges);
            self::same($clock->calls, $calls + 1);
            self::same(self::result($result), [$accepted, $expected, $retry]);
            foreach ($policies as $n => $policy) {
                $key = BucketKey::from('model-' . $n, 'x');
                self::same(self::snapshot($actual->inspect($key, $policy)), self::snapshot($mirror->inspect($key, $policy)));
            }
        }
    }

    public static function valuesAndDelegation(): void
    {
        $a = RateLimitCharge::from('a', 'x', new SlidingWindowCounterPolicy(4, 10), 2);
        $b = RateLimitCharge::from('b', 'x', new GcraPolicy(5, 2, 10), 3);
        $batch = new RateLimitBatch($a, other: $b);
        self::same($batch->charges, [$a, $b]);
        $restored = unserialize(serialize($batch));
        self::same(array_map(static fn (RateLimitCharge $charge): array => [$charge->key->digest, $charge->policy->fingerprint, $charge->cost], $restored->charges),
            [[$a->key->digest, $a->policy->fingerprint, 2], [$b->key->digest, $b->policy->fingerprint, 3]]);
        $result = new CompositeRateLimitResult(true, [new RateLimitSnapshot(4, 2, 20), new RateLimitSnapshot(5, 2, 15)], 0);
        self::same(self::result(unserialize(serialize($result))), self::result($result));
        foreach ([[], [1], ['named' => new RateLimitSnapshot(4, 2, 20)], [new RateLimitSnapshot(4, 4, 0)]] as $bad) {
            self::throws(InvalidArgumentException::class, fn () => new CompositeRateLimitResult(true, $bad, 0));
        }
        self::throws(InvalidArgumentException::class, fn () => new CompositeRateLimitResult(false, [new RateLimitSnapshot(4, 4, 0)], 1));
        self::throws(InvalidArgumentException::class, fn () => new CompositeRateLimitResult(false, [new RateLimitSnapshot(4, 3, 20)], 21));
        self::throws(InvalidArgumentException::class, fn () => new CompositeRateLimitResult(true, [new RateLimitSnapshot(4, 3, 20)], 1));
        self::throws(InvalidArgumentException::class, fn () => new CompositeRateLimitResult(false, [new RateLimitSnapshot(4, 3, 20)], 0));
        $backend = new class($result) implements AtomicMultiBucketBackendInterface {
            public ?RateLimitBatch $batch = null;
            public ?RateLimiterExceptionInterface $failure = null;
            public int $calls = 0;

            public function __construct(private readonly CompositeRateLimitResult $result)
            {
            }

            public function consumeMany(RateLimitBatch $batch): CompositeRateLimitResult
            {
                ++$this->calls;
                $this->batch = $batch;
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                return $this->result;
            }
        };
        $limiter = new CompositeRateLimiter($backend);
        self::same($limiter->consume($a, other: $b), $result);
        self::same($backend->batch?->charges, [$a, $b]);
        $calls = $backend->calls;
        self::throws(InvalidArgumentException::class, fn () => $limiter->consume($a, $a));
        self::same($backend->calls, $calls);
        foreach ([
            new BackendFailureException('known no-commit'),
            new BackendCapacityException('capacity'),
            new PolicyMismatchException('policy changed'),
            new UnsupportedPolicyException('unsupported atomic domain'),
            new IndeterminateOperationException('commit unknown'),
        ] as $failure) {
            $backend->failure = $failure;
            $calls = $backend->calls;
            self::same(self::throws($failure::class, fn () => $limiter->consume($a, $b)), $failure);
            self::same($backend->calls, $calls + 1);
            self::same($backend->batch?->charges, [$a, $b]);
        }
    }

    /** Exercise reconstruction from malformed object layouts, not only constructor calls. */
    public static function serialization(): void
    {
        $key = BucketKey::from('scope', 'subject');
        $snapshot = new RateLimitSnapshot(5, 2, 10);
        $policies = [
            new FixedWindowPolicy(5, 8), new SlidingWindowLogPolicy(5, 8),
            new SlidingWindowCounterPolicy(5, 8), new TokenBucketPolicy(5, 2, 8),
            new GcraPolicy(5, 2, 8),
        ];
        $a = new RateLimitCharge($key, $policies[0], 2);
        $b = new RateLimitCharge(BucketKey::from('scope', 'other'), $policies[1], 3);
        $full = new RateLimitSnapshot(5, 5, 0);
        $cases = [
            [new RateLimitBatch($a, $b), ['charges' => [$a, $b]]],
            [new CompositeRateLimitResult(true, [$snapshot], 0), ['accepted' => true, 'snapshots' => [$snapshot], 'retryAfterMilliseconds' => 0]],
            [new CompositeRateLimitResult(false, [$full, $snapshot], 9), ['accepted' => false, 'snapshots' => [$full, $snapshot], 'retryAfterMilliseconds' => 9]],
        ];
        foreach ($policies as $policy) {
            $cases[] = [new RateLimitCharge($key, $policy, 2), ['key' => $key, 'policy' => $policy, 'cost' => 2]];
        }
        // Fixtures contain only locally constructed known value objects.
        $payload = static fn (string $class, array $fields): string
            => sprintf('O:%d:"%s":%s', strlen($class), $class, substr(serialize($fields), 2));
        foreach ($cases as [$value, $fields]) {
            $class = $value::class;
            $encoded = serialize($value);
            self::same($encoded, $payload($class, $fields));
            foreach ([$encoded, $payload($class, array_reverse($fields, true))] as $input) {
                self::same(serialize(unserialize($input)), $encoded);
            }
            foreach (array_keys($fields) as $name) {
                $missing = $fields;
                unset($missing[$name]);
                foreach ([$missing, $missing + ['unexpected' => 1], array_replace($fields, [$name => null])] as $bad) {
                    self::throws(InvalidArgumentException::class, fn () => unserialize($payload($class, $bad)));
                }
            }
            self::throws(InvalidArgumentException::class, fn () => unserialize($payload($class, $fields + ['unexpected' => 1])));
        }

        $charge = ['key' => $key, 'policy' => $policies[0], 'cost' => 2];
        foreach ([
            'key' => [$snapshot, [], 'x'],
            'policy' => [$key, $snapshot, 1, []],
            'cost' => [-1, 0, 6, PHP_INT_MAX, '2', 2.0, false],
        ] as $name => $badValues) {
            foreach ($badValues as $bad) {
                self::throws(InvalidArgumentException::class, fn () => unserialize($payload(RateLimitCharge::class, array_replace($charge, [$name => $bad]))));
            }
        }
        foreach ([[], [$a, $a], [$a, new RateLimitCharge($key, $policies[1])], [$a, 1], ['named' => $a], 'x'] as $bad) {
            self::throws(InvalidArgumentException::class, fn () => unserialize($payload(RateLimitBatch::class, ['charges' => $bad])));
        }
        $decision = ['accepted' => false, 'snapshots' => [$full, $snapshot], 'retryAfterMilliseconds' => 10];
        foreach ([
            'accepted' => [true, 'false', 0],
            'snapshots' => [[], [1], [$full], ['named' => $snapshot], 'x'],
            'retryAfterMilliseconds' => [-1, 0, 11, '10', 10.0, false],
        ] as $name => $badValues) {
            foreach ($badValues as $bad) {
                self::throws(InvalidArgumentException::class, fn () => unserialize($payload(CompositeRateLimitResult::class, array_replace($decision, [$name => $bad]))));
            }
        }
        foreach ([0, -1, 4503599627370496, PHP_INT_MAX] as $bound) {
            self::throws(InvalidArgumentException::class, fn () => new InMemoryBackend(new TestClock(), 1, 1, 1, $bound));
        }
    }

    /** Exercise the backend's defensive validation independently of the VO constructor. */
    public static function defensiveAdmission(): void
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 8, 8);
        $fixed = new FixedWindowPolicy(4, 100);
        $eligible = RateLimitCharge::from('defensive-admission', 'eligible', $fixed);
        $denied = RateLimitCharge::from('defensive-admission', 'denied', new FixedWindowPolicy(1, 100));
        self::same($backend->consume($eligible->key, $eligible->policy, 1)->accepted, true);
        self::same($backend->consume($denied->key, $denied->policy, 1)->accepted, true);
        $key = BucketKey::from('defensive-admission', 'forged');
        $class = new \ReflectionClass(RateLimitCharge::class);
        $properties = [];
        foreach (['key', 'policy', 'cost'] as $name) {
            $properties[$name] = $class->getProperty($name);
        }
        foreach ([
            $fixed, new SlidingWindowLogPolicy(4, 100), new SlidingWindowCounterPolicy(4, 50),
            new TokenBucketPolicy(4, 1, 25), new GcraPolicy(4, 1, 25),
        ] as $policy) {
            foreach ([PHP_INT_MIN, -1, 0, 5, PHP_INT_MAX] as $cost) {
                // Reflection deliberately bypasses constructor validation.
                // This is a fault-injection test, not a supported creation API.
                $forged = $class->newInstanceWithoutConstructor();
                $properties['key']->setValue($forged, $key);
                $properties['policy']->setValue($forged, $policy);
                $properties['cost']->setValue($forged, $cost);
                $calls = $clock->calls;
                foreach ([
                    [$forged, $eligible, $denied],
                    [$eligible, $forged, $denied],
                    [$eligible, $denied, $forged],
                ] as $charges) {
                    self::throws(InvalidArgumentException::class, fn () => $backend->consumeMany(new RateLimitBatch(...$charges)));
                    self::same($clock->calls, $calls);
                }
                self::same(self::snapshot($backend->inspect($eligible->key, $eligible->policy)), [4, 3, 100]);
                self::same(self::snapshot($backend->inspect($denied->key, $denied->policy)), [1, 0, 100]);
                self::same(self::snapshot($backend->inspect($key, $policy)), [4, 4, 0]);
            }
        }
        self::same($backend->consumeMany(new RateLimitBatch($eligible))->accepted, true);
    }

    public static function run(): int
    {
        self::$checks = 0;
        self::atomicDecisions();
        self::denialPositions();
        self::committedDeadlines();
        self::capacity();
        self::batchBoundaries();
        self::drainAndRefill();
        self::reentrancy();
        self::model();
        self::valuesAndDelegation();
        self::serialization();
        self::defensiveAdmission();
        return self::$checks;
    }
}
