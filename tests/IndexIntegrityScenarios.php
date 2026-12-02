<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\InvalidStoredStateException;
use Componenta\RateLimiter\Internal\{ExpiryIndex, Record, WindowCounters, WindowLog};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{BucketKey, RateLimitBatch, RateLimitCharge};
use PHPUnit\Framework\Assert;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * Deliberately inject inconsistent index deadlines to exercise fail-closed
 * cleanup. The faults cannot be created through the public limiter API.
 * Assertions observe only decisions, exceptions and public snapshots.
 */
final class IndexIntegrityScenarios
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

    private static function index(InMemoryBackend $backend, string $name): ExpiryIndex
    {
        $value = new ReflectionProperty(InMemoryBackend::class, $name)->getValue($backend);
        if (!$value instanceof ExpiryIndex) {
            throw new RuntimeException('Unexpected fault injection target.');
        }
        return $value;
    }

    private static function corrupt(InMemoryBackend $backend, string $index, BucketKey $key, int $deadline): void
    {
        self::index($backend, $index)->set($key->digest, $deadline);
    }

    private static function failsClosed(callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $e) {
            self::same($e::class, InvalidStoredStateException::class);
            return;
        }
        throw new RuntimeException('Expected an invalid stored state failure.');
    }

    public static function run(): int
    {
        self::$checks = 0;
        $fixed = new FixedWindowPolicy(4, 10);
        $log = new SlidingWindowLogPolicy(4, 10);
        $gcra = new GcraPolicy(2, 1, 10);
        $a = BucketKey::from('integrity', 'a');
        $b = BucketKey::from('integrity', 'b');
        $c = BucketKey::from('integrity', 'c');
        $d = BucketKey::from('integrity', 'd');

        // Incorrect full-expiry deadline cannot remove an active quota.
        foreach (['expiry', 'logExpiry'] as $index) {
            $policy = $index === 'expiry' ? $fixed : $log;
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 1, 4, 4);
            self::same($backend->consume($a, $policy, 2)->accepted, true);
            $clock->ms = 1;
            self::corrupt($backend, $index, $a, 1);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::failsClosed(fn () => $backend->consume($b, $fixed, 1));
            self::same($backend->inspect($a, $policy)->remaining, 2);
            self::same($backend->inspect($b, $fixed)->remaining, 4);
        }

        // Stale full-expiry index must not loop on a missing record.
        foreach (['expiry', 'logExpiry'] as $index) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 1, 4, 4);
            self::same($backend->consume($a, $fixed, 1)->accepted, true);
            self::corrupt($backend, $index, $b, 0);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::failsClosed(fn () => $backend->consume($c, $fixed, 1));
            self::same($backend->inspect($a, $fixed)->remaining, 3);
            self::same($backend->inspect($c, $fixed)->remaining, 4);
        }

        // Both heaps have due heads; a missing record cannot cause a
        // PHP undefined-array-key diagnostic during the comparison.
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 2, 4, 4);
        self::same($backend->consume($a, $fixed, 1)->accepted, true);
        $clock->ms = 10;
        self::corrupt($backend, 'logExpiry', $b, 0);
        self::failsClosed(fn () => $backend->pruneExpired(1));
        self::same($backend->inspect($c, $fixed)->remaining, 4);

        // An expired real record placed in the wrong heap must not be deleted
        // through that heap: forget() removes only the record's real indexes.
        foreach (['expiry', 'logExpiry'] as $wrongIndex) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 1, 4, 4);
            $policy = $wrongIndex === 'expiry' ? $log : $fixed;
            self::same($backend->consume($a, $policy, 1)->accepted, true);
            $clock->ms = 10;
            self::corrupt($backend, $wrongIndex, $a, 0);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::failsClosed(fn () => $backend->consume($b, $fixed, 1));
            self::index($backend, $wrongIndex)->remove($a->digest);
            self::same($backend->pruneExpired(1), 1);
            self::same($backend->pruneExpired(1), 0);
        }

        // Even when another heap has an earlier *genuine* expiration, a
        // false deadline in a due peer must not be masked by that candidate.
        foreach ([false, true] as $logFirst) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 2, 4, 4);
            $due = $logFirst ? new SlidingWindowLogPolicy(4, 10) : $fixed;
            $live = $logFirst ? new FixedWindowPolicy(4, 20) : new SlidingWindowLogPolicy(4, 20);
            self::same($backend->consume($a, $due, 1)->accepted, true);
            self::same($backend->consume($b, $live, 1)->accepted, true);
            $clock->ms = 10;
            $wrongIndex = $logFirst ? 'expiry' : 'logExpiry';
            self::corrupt($backend, $wrongIndex, $b, 0);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::corrupt($backend, $wrongIndex, $b, 20);
            self::same($backend->pruneExpired(1), 1);
            self::same($backend->inspect($b, $live)->remaining, 3);
            self::same($backend->pruneExpired(1), 0);
        }

        // Entry pressure on an atomic batch: the other eligible bucket must
        // not be debited when the foreign log's index lies about its expiry.
        foreach (['logExpiry', 'logEntryExpiry'] as $index) {
            foreach ([false, true] as $missing) {
                $clock = new TestClock();
                $backend = new InMemoryBackend($clock, 4, 4, 1);
                self::same($backend->consume($a, $log, 1)->accepted, true);
                self::same($backend->consume($b, $gcra, 1)->accepted, true);
                $clock->ms = 1;
                self::corrupt($backend, $index, $missing ? $d : $a, 1);
                $batch = new RateLimitBatch(new RateLimitCharge($b, $gcra), new RateLimitCharge($c, $log));
                self::failsClosed(fn () => $backend->consumeMany($batch));
                self::same($backend->inspect($a, $log)->remaining, 3);
                self::same($backend->inspect($b, $gcra)->remaining, 1);
                self::same($backend->inspect($c, $log)->remaining, 4);
            }
        }

        // A log-specific index must never erase an unrelated ordinary record.
        foreach (['logExpiry', 'logEntryExpiry'] as $index) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 4, 4, 1);
            self::same($backend->consume($a, $log, 1)->accepted, true);
            self::same($backend->consume($b, $fixed, 1)->accepted, true);
            self::corrupt($backend, $index, $b, 0);
            self::failsClosed(fn () => $backend->consume($c, $log, 1));
            self::same($backend->inspect($b, $fixed)->remaining, 3);
            self::same($backend->inspect($a, $log)->remaining, 3);
            self::same($backend->inspect($c, $log)->remaining, 4);
        }

        self::payloadIntegrity();
        self::reclamationProgress();
        self::temporalIntegrity();
        self::numericIntegrity();
        self::journalIntegrity();
        return self::$checks;
    }

    /** Fault injection: a corrupt journal must never defeat reclamation guards. */
    private static function reclamationProgress(): void
    {
        $records = new ReflectionProperty(InMemoryBackend::class, 'records');
        $entries = new ReflectionProperty(InMemoryBackend::class, 'totalLogEntries');
        $a = BucketKey::from('reclamation-progress', 'expired');
        $b = BucketKey::from('reclamation-progress', 'eligible');
        $c = BucketKey::from('reclamation-progress', 'new');
        $log = new SlidingWindowLogPolicy(4, 10);
        $fixed = new FixedWindowPolicy(4, 100);

        foreach ([false, true] as $atomic) {
            foreach (['empty-expired', 'hidden-expiry', 'empty-live'] as $fault) {
                $clock = new TestClock();
                $backend = new InMemoryBackend($clock, 4, 4, 1);
                self::same($backend->consume($a, $log, 1)->accepted, true);
                self::same($backend->consume($b, $fixed, 1)->accepted, true);

                $stored = $records->getValue($backend);
                $old = $stored[$a->digest];
                if ($fault === 'hidden-expiry') {
                    // The oldest-entry index says due, but a damaged full
                    // expiry index hides a bucket at its exact deadline.
                    // It must not be pruned as though it were still live.
                    $journal = $old->value;
                    self::corrupt($backend, 'logExpiry', $a, 11);
                    $clock->ms = 10;
                } else {
                    $journal = new WindowLog();
                    $stored[$a->digest] = new Record(
                        $old->fingerprint, $old->observedAt, $old->expiresAt, $journal,
                    );
                    $records->setValue($backend, $stored);
                    // Preserve the old global accounting. Removing this
                    // empty expired journal frees zero entry capacity.
                    // An empty live journal must not be dereferenced at all.
                    $clock->ms = $fault === 'empty-expired' ? 10 : 1;
                    if ($fault === 'empty-live') {
                        self::corrupt($backend, 'logEntryExpiry', $a, 1);
                    }
                }
                if (!$journal instanceof WindowLog) {
                    throw new RuntimeException('Unexpected fixture journal.');
                }

                $operation = $atomic
                    ? fn () => $backend->consumeMany(new RateLimitBatch(
                        new RateLimitCharge($b, $fixed),
                        new RateLimitCharge($c, $log),
                    ))
                    : fn () => $backend->consume($c, $log, 1);
                self::failsClosed($operation);
                self::same($entries->getValue($backend), 1);
                self::same($journal->entryCount(), $fault === 'hidden-expiry' ? 1 : 0);
                self::same($backend->inspect($b, $fixed)->remaining, 3);
                self::same($backend->inspect($c, $log)->remaining, 4);
                // Even on an exception the backend's reentrancy latch is
                // released; unrelated active quotas are still inspectable.
                self::same($backend->inspect($b, $fixed)->resetAfterMilliseconds, 100 - $clock->ms);
            }
        }
    }

    /** Invalid immutable timestamps must never authorize cleanup or debit. */
    private static function temporalIntegrity(): void
    {
        $records = new ReflectionProperty(InMemoryBackend::class, 'records');
        $entries = new ReflectionProperty(InMemoryBackend::class, 'totalLogEntries');
        $a = BucketKey::from('time-integrity', 'damaged');
        $b = BucketKey::from('time-integrity', 'eligible');
        $c = BucketKey::from('time-integrity', 'denied');
        $fresh = BucketKey::from('time-integrity', 'fresh');
        $fixed = new FixedWindowPolicy(4, 100);
        $deny = new FixedWindowPolicy(1, 100);
        $maximum = 4503599627370495;
        foreach ([
            $fixed, new SlidingWindowLogPolicy(4, 100),
            new SlidingWindowCounterPolicy(4, 50),
            new TokenBucketPolicy(4, 1, 25), new GcraPolicy(4, 1, 25),
        ] as $policy) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 3, 4, 4);
            $clock->ms = 20;
            self::same($backend->consume($a, $policy, 1)->accepted, true);
            self::same($backend->consume($b, $fixed, 1)->accepted, true);
            self::same($backend->consume($c, $deny, 1)->accepted, true);
            $clock->ms = 21;
            $original = $records->getValue($backend);
            $record = $original[$a->digest];
            $count = $entries->getValue($backend);
            foreach ([
                [PHP_INT_MIN, $record->expiresAt], [-1, $record->expiresAt],
                [22, $record->expiresAt], [20, 20], [20, 19], [22, 21],
                [20, $maximum + 1], [20, PHP_INT_MAX],
            ] as [$observed, $expiry]) {
                $damaged = $original;
                $damaged[$a->digest] = new Record(
                    $record->fingerprint, $observed, $expiry, $record->value,
                );
                $records->setValue($backend, $damaged);

                self::failsClosed(fn () => $backend->inspect($a, $policy));
                self::failsClosed(fn () => $backend->consume($a, $policy, 1));
                self::failsClosed(fn () => $backend->reset($a, $policy));
                self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
                    new RateLimitCharge($b, $fixed), new RateLimitCharge($c, $deny),
                    new RateLimitCharge($a, $policy),
                )));
                self::same($records->getValue($backend), $damaged);
                self::same($entries->getValue($backend), $count);
                self::same($backend->inspect($b, $fixed)->remaining, 3);
                self::same($backend->inspect($c, $deny)->remaining, 0);
            }
            $records->setValue($backend, $original);
            self::same($backend->consume($a, $policy, 1)->accepted, true);
        }

        // A damaged record that appears fully expired is also unsafe to
        // remove through an index. Check both direct maintenance and key
        // pressure, including the independent log-specific entry budget.
        foreach ([$fixed, new SlidingWindowLogPolicy(4, 10)] as $policy) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 1, 4, 1);
            self::same($backend->consume($a, $policy, 1)->accepted, true);
            $clock->ms = 101;
            $original = $records->getValue($backend);
            $record = $original[$a->digest];
            $damaged = $original;
            $damaged[$a->digest] = new Record($record->fingerprint, -1, $record->expiresAt, $record->value);
            $records->setValue($backend, $damaged);
            $count = $entries->getValue($backend);
            self::failsClosed(fn () => $backend->pruneExpired(1));
            self::failsClosed(fn () => $backend->consume($fresh, $fixed, 1));
            self::same($records->getValue($backend), $damaged);
            self::same($entries->getValue($backend), $count);
            $records->setValue($backend, $original);
            self::same($backend->pruneExpired(1), 1);
        }

        // Entry pressure on a still-active foreign log reaches the oldest
        // entry index without preparing the damaged record as a charge.
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 4, 2);
        $log = new SlidingWindowLogPolicy(4, 10);
        self::same($backend->consume($a, $log, 1)->accepted, true);
        $clock->ms = 5;
        self::same($backend->consume($a, $log, 1)->accepted, true);
        self::same($backend->consume($b, $fixed, 1)->accepted, true);
        $clock->ms = 10;
        $original = $records->getValue($backend);
        $record = $original[$a->digest];
        $damaged = $original;
        $damaged[$a->digest] = new Record(
            $record->fingerprint, PHP_INT_MIN, $record->expiresAt, $record->value,
        );
        $records->setValue($backend, $damaged);
        self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
            new RateLimitCharge($b, $fixed), new RateLimitCharge($fresh, $log),
        )));
        self::same($entries->getValue($backend), 2);
        self::same($record->value instanceof WindowLog ? $record->value->entryCount() : -1, 2);
        self::same($backend->inspect($b, $fixed)->remaining, 3);
        $records->setValue($backend, $original);
        self::same($backend->consume($fresh, $log, 1)->accepted, true);
    }

    /** Detect invalid numeric payloads before arithmetic or a speculative debit. */
    private static function numericIntegrity(): void
    {
        $records = new ReflectionProperty(InMemoryBackend::class, 'records');
        $a = BucketKey::from('numeric-integrity', 'a');
        $b = BucketKey::from('numeric-integrity', 'b');
        $c = BucketKey::from('numeric-integrity', 'c');
        $fixed = new FixedWindowPolicy(4, 100);
        $deny = new FixedWindowPolicy(1, 100);
        foreach ([
            $fixed, new SlidingWindowCounterPolicy(4, 50),
            new TokenBucketPolicy(4, 1, 25), new GcraPolicy(4, 1, 25),
        ] as $policy) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 3, 4, 4);
            $clock->ms = 70;
            self::same($backend->consume($a, $policy, 1)->accepted, true);
            self::same($backend->consume($b, $fixed, 1)->accepted, true);
            self::same($backend->consume($c, $deny, 1)->accepted, true);
            $clock->ms = 71;
            $original = $records->getValue($backend);
            $record = $original[$a->digest];
            $badValues = match (true) {
                $policy instanceof FixedWindowPolicy => [PHP_INT_MIN, -1, 0, 5, PHP_INT_MAX],
                $policy instanceof TokenBucketPolicy => [PHP_INT_MIN, -1, 76, 100, PHP_INT_MAX],
                $policy instanceof GcraPolicy => [PHP_INT_MIN, -1, 0, 24, 101, PHP_INT_MAX],
                default => [
                    new WindowCounters(-1, 1), new WindowCounters(5, 1),
                    new WindowCounters(PHP_INT_MAX, 1),
                    new WindowCounters(0, -1), new WindowCounters(0, 0),
                    new WindowCounters(0, 5), new WindowCounters(0, PHP_INT_MAX),
                    // Valid individual counts but inadmissible weighted usage.
                    new WindowCounters(4, 4),
                ],
            };
            $faults = [];
            foreach ($badValues as $value) {
                $faults[] = [$record->observedAt, $record->expiresAt, $value];
            }
            // Both deadlines remain active and obey general timestamp bounds,
            // but neither describes the saved quota. A one-unit fixed debit
            // cannot have been preceded by an earlier acceptance in its window.
            $faults[] = [$record->observedAt, $record->expiresAt - 1, $record->value];
            $faults[] = [$record->observedAt, $record->expiresAt + 1, $record->value];
            if ($policy instanceof FixedWindowPolicy) {
                $faults[] = [70, 99, 2]; // Window would begin before epoch.
            }
            if ($policy instanceof SlidingWindowCounterPolicy) {
                // In the first aligned window previous usage is impossible.
                // Keep the record active at now=71 and its deadline canonical.
                $faults[] = [20, 100, new WindowCounters(1, 1)];
            }
            foreach ($faults as [$observed, $expiry, $value]) {
                $damaged = $original;
                $damaged[$a->digest] = new Record(
                    $record->fingerprint, $observed, $expiry, $value,
                );
                $records->setValue($backend, $damaged);
                self::failsClosed(fn () => $backend->inspect($a, $policy));
                self::failsClosed(fn () => $backend->consume($a, $policy, 1));
                self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
                    new RateLimitCharge($b, $fixed), new RateLimitCharge($a, $policy),
                )));
                self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
                    new RateLimitCharge($b, $fixed), new RateLimitCharge($c, $deny),
                    new RateLimitCharge($a, $policy),
                )));
                self::same($records->getValue($backend), $damaged);
                self::same($backend->inspect($b, $fixed)->remaining, 3);
                self::same($backend->inspect($c, $deny)->remaining, 0);
            }
            $records->setValue($backend, $original);
            self::same($backend->consume($a, $policy, 1)->accepted, true);
        }
    }

    /** Local journal bounds must be checked before expired entries are pruned. */
    private static function journalIntegrity(): void
    {
        $records = new ReflectionProperty(InMemoryBackend::class, 'records');
        $entries = new ReflectionProperty(InMemoryBackend::class, 'totalLogEntries');
        $a = BucketKey::from('journal-integrity', 'a');
        $b = BucketKey::from('journal-integrity', 'b');
        $c = BucketKey::from('journal-integrity', 'c');
        $policy = new SlidingWindowLogPolicy(4, 100);
        $fixed = new FixedWindowPolicy(4, 100);
        $deny = new FixedWindowPolicy(1, 100);

        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 3, 4, 4);
        $clock->ms = 70;
        self::same($backend->consume($a, $policy, 1)->accepted, true);
        $clock->ms = 120;
        self::same($backend->consume($a, $policy, 1)->accepted, true);
        self::same($backend->consume($b, $fixed, 1)->accepted, true);
        self::same($backend->consume($c, $deny, 1)->accepted, true);
        $clock->ms = 170;
        $original = $records->getValue($backend);
        $record = $original[$a->digest];
        $count = $entries->getValue($backend);

        // A width mismatch could discard still-live entries (or retain
        // old quota too long) before noticing the inconsistent snapshot.
        foreach ([220 - 1, 220 + 1] as $expiry) {
            $damaged = $original;
            $damaged[$a->digest] = new Record(
                $record->fingerprint, 120, $expiry, $record->value,
            );
            $records->setValue($backend, $damaged);
            self::failsClosed(fn () => $backend->inspect($a, $policy));
            self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
                new RateLimitCharge($b, $fixed), new RateLimitCharge($a, $policy),
            )));
            self::same($record->value instanceof WindowLog ? $record->value->entryCount() : -1, 2);
            self::same($entries->getValue($backend), $count);
        }

        foreach ([
            [[120, 0]],
            [[120, 5]],
            [[119, 0], [120, 1]], // Fewer used units than distinct timestamps.
            [[-1, 1], [120, 1]],
            [[121, 1], [120, 1]], // A malformed oldest timestamp after the tail.
            [[20, 1], [120, 1]], // Already expired at the last accepted observation.
            [[21, 1], [120, 4503599627370495]], // Beyond the exact credit ceiling.
        ] as $pairs) {
            $journal = new WindowLog();
            foreach ($pairs as [$timestamp, $cost]) {
                $journal->append($timestamp, $cost);
            }
            $damaged = $original;
            $damaged[$a->digest] = new Record($record->fingerprint, 120, 220, $journal);
            $records->setValue($backend, $damaged);
            $used = $journal->used();
            self::failsClosed(fn () => $backend->inspect($a, $policy));
            self::failsClosed(fn () => $backend->consume($a, $policy, 1));
            self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
                new RateLimitCharge($b, $fixed), new RateLimitCharge($c, $deny),
                new RateLimitCharge($a, $policy),
            )));
            self::same($journal->used(), $used);
            self::same($journal->entryCount(), count($pairs));
            self::same($entries->getValue($backend), $count);
            self::same($backend->inspect($b, $fixed)->remaining, 3);
            self::same($backend->inspect($c, $deny)->remaining, 0);
        }

        $records->setValue($backend, $original);
        // Only the genuine first timestamp is now due; the original
        // journal must recover exactly one unit on the boundary.
        self::same($backend->inspect($a, $policy)->remaining, 3);
        self::same($entries->getValue($backend), $count - 1);
        self::same($backend->consume($a, $policy, 3)->accepted, true);
    }

    private static function payloadIntegrity(): void
    {
        $records = new ReflectionProperty(InMemoryBackend::class, 'records');
        $entries = new ReflectionProperty(InMemoryBackend::class, 'totalLogEntries');
        $a = BucketKey::from('payload-integrity', 'a');
        $b = BucketKey::from('payload-integrity', 'b');
        $c = BucketKey::from('payload-integrity', 'c');
        $fixed = new FixedWindowPolicy(4, 100);
        $deny = new FixedWindowPolicy(1, 100);

        // Faults deliberately preserve the policy fingerprint and active
        // deadline so that the payload guard, not policy mismatch, is tested.
        foreach ([
            new FixedWindowPolicy(4, 100),
            new SlidingWindowLogPolicy(4, 100),
            new SlidingWindowCounterPolicy(4, 50),
            new TokenBucketPolicy(4, 1, 25),
            new GcraPolicy(4, 1, 25),
        ] as $policy) {
            $clock = new TestClock();
            $backend = new InMemoryBackend($clock, 4, 4, 4);
            $clock->ms = 20;
            self::same($backend->consume($a, $policy, 1)->accepted, true);
            self::same($backend->consume($b, $fixed, 1)->accepted, true);
            self::same($backend->consume($c, $deny, 1)->accepted, true);
            $clock->ms = 21;
            $original = $records->getValue($backend);
            $record = $original[$a->digest];
            $badValue = $policy instanceof SlidingWindowLogPolicy || $policy instanceof SlidingWindowCounterPolicy
                ? 1 : new WindowCounters(0, 1);
            $damaged = $original;
            $damaged[$a->digest] = new Record($record->fingerprint, $record->observedAt, $record->expiresAt, $badValue);
            $records->setValue($backend, $damaged);
            $count = $entries->getValue($backend);
            self::failsClosed(fn () => $backend->inspect($a, $policy));
            self::failsClosed(fn () => $backend->consume($a, $policy, 1));
            self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
                new RateLimitCharge($b, $fixed),
                new RateLimitCharge($c, $deny),
                new RateLimitCharge($a, $policy),
            )));
            self::same($records->getValue($backend), $damaged);
            self::same($entries->getValue($backend), $count);
            self::same($backend->inspect($b, $fixed)->remaining, 3);
            self::same($backend->inspect($c, $deny)->remaining, 0);
        }

        // A log's newest timestamp must equal the last committed observation.
        // Both an empty journal and a stale tail must be rejected before
        // expiry changes the journal or the global entry count.
        $policy = new SlidingWindowLogPolicy(4, 10);
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 4, 4, 4);
        $clock->ms = 20;
        self::same($backend->consume($a, $policy, 1)->accepted, true);
        self::same($backend->consume($b, $fixed, 1)->accepted, true);
        $clock->ms = 25;
        $original = $records->getValue($backend);
        $record = $original[$a->digest];
        foreach ([null, 0, 19, 21] as $at) {
            $journal = new WindowLog();
            if ($at !== null) {
                $journal->append($at, 1);
            }
            $damaged = $original;
            $damaged[$a->digest] = new Record($record->fingerprint, $record->observedAt, $record->expiresAt, $journal);
            $records->setValue($backend, $damaged);
            $count = $entries->getValue($backend);
            self::failsClosed(fn () => $backend->inspect($a, $policy));
            self::failsClosed(fn () => $backend->consume($a, $policy, 1));
            self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
                new RateLimitCharge($b, $fixed),
                new RateLimitCharge($a, $policy),
            )));
            self::same($journal->entryCount(), $at === null ? 0 : 1);
            self::same($journal->used(), $at === null ? 0 : 1);
            self::same($entries->getValue($backend), $count);
            self::same($backend->inspect($b, $fixed)->remaining, 3);
        }
        // A nonempty journal can have a matching tail yet describe a
        // future observation. The tail check alone cannot reject it.
        $journal = new WindowLog();
        $journal->append(26, 1);
        $damaged = $original;
        $damaged[$a->digest] = new Record($record->fingerprint, 26, 36, $journal);
        $records->setValue($backend, $damaged);
        self::failsClosed(fn () => $backend->inspect($a, $policy));
        self::failsClosed(fn () => $backend->consume($a, $policy, 1));
        self::failsClosed(fn () => $backend->consumeMany(new RateLimitBatch(
            new RateLimitCharge($b, $fixed),
            new RateLimitCharge($a, $policy),
        )));
        self::same($journal->used(), 1);
        self::same($journal->entryCount(), 1);
        self::same($entries->getValue($backend), $count);
        self::same($backend->inspect($b, $fixed)->remaining, 3);

        // Restore the original valid record; a rejected operation must not
        // have altered its quota or kept the backend reentrancy latch set.
        $records->setValue($backend, $original);
        self::same($backend->inspect($a, $policy)->remaining, 3);
        self::same($backend->consume($a, $policy, 1)->accepted, true);
    }
}
