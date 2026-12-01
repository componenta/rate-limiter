<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendCapacityException, PolicyMismatchException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{RateLimitBatch, RateLimitCharge, RateLimiter};
use PHPUnit\Framework\Assert;
use RuntimeException;

final class PolicyIdentityScenarios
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

    private static function mismatch(callable $operation): void
    {
        $caught = false;
        try {
            $operation();
        } catch (PolicyMismatchException) {
            $caught = true;
        }
        self::same($caught, true);
    }

    public static function run(): int
    {
        self::$checks = 0;
        // Each variant changes exactly one parameter, or only the algorithm.
        $cases = [
            [new FixedWindowPolicy(4, 20), new FixedWindowPolicy(4, 20), [
                new FixedWindowPolicy(5, 20), new FixedWindowPolicy(4, 21), new SlidingWindowLogPolicy(4, 20),
            ]],
            [new SlidingWindowLogPolicy(4, 20), new SlidingWindowLogPolicy(4, 20), [
                new SlidingWindowLogPolicy(5, 20), new SlidingWindowLogPolicy(4, 21), new FixedWindowPolicy(4, 20),
            ]],
            [new TokenBucketPolicy(4, 2, 10), new TokenBucketPolicy(4, 2, 10), [
                new TokenBucketPolicy(5, 2, 10), new TokenBucketPolicy(4, 3, 10), new TokenBucketPolicy(4, 2, 11),
                new TokenBucketPolicy(4, 4, 20), new FixedWindowPolicy(4, 20), new GcraPolicy(4, 2, 10),
            ]],
            [new SlidingWindowCounterPolicy(4, 10), new SlidingWindowCounterPolicy(4, 10), [
                new SlidingWindowCounterPolicy(5, 10), new SlidingWindowCounterPolicy(4, 11),
                new FixedWindowPolicy(4, 10), new SlidingWindowLogPolicy(4, 10),
            ]],
            [new GcraPolicy(4, 2, 10), new GcraPolicy(4, 2, 10), [
                new GcraPolicy(5, 2, 10), new GcraPolicy(4, 3, 10), new GcraPolicy(4, 2, 11),
                new GcraPolicy(4, 4, 20), new TokenBucketPolicy(4, 2, 10),
            ]],
        ];
        foreach ($cases as [$policy, $equivalent, $variants]) {
            foreach ($variants as $variant) {
                $clock = new TestClock();
                $backend = new InMemoryBackend($clock, 1, 25);
                $original = new RateLimiter('policy', $policy, $backend);
                $samePolicy = new RateLimiter('policy', $equivalent, $backend);
                $different = new RateLimiter('policy', $variant, $backend);

                self::same($original->consume('x', 2)->accepted, true);
                self::same($samePolicy->inspect('x')->remaining, 2);
                self::same($samePolicy->consume('x', 2)->accepted, true);
                self::same($original->inspect('x')->remaining, 0);
                // Conflict cannot clear, extend or spend the original quota.
                foreach ([0, 19] as $instant) {
                    $clock->ms = $instant;
                    $before = $original->inspect('x');
                    self::mismatch(fn () => $different->consume('x'));
                    self::mismatch(fn () => $different->inspect('x'));
                    self::mismatch(fn () => $different->reset('x'));
                    $after = $samePolicy->inspect('x');
                    self::same([$after->limit, $after->remaining, $after->resetAfterMilliseconds], [$before->limit, $before->remaining, $before->resetAfterMilliseconds]);
                    self::same($after->resetAfterMilliseconds, 20 - $instant);
                }
                // An expired key may be initialized with a different policy.
                $clock->ms = 20;
                $snapshot = $different->inspect('x');
                self::same([$snapshot->limit, $snapshot->remaining, $snapshot->resetAfterMilliseconds], [$variant->capacity, $variant->capacity, 0]);
                self::same($different->consume('x', $variant->capacity)->accepted, true);
                self::mismatch(fn () => $original->reset('x'));
                self::same($different->inspect('x')->remaining, 0);
                $different->reset('x');
                self::same($original->inspect('x')->remaining, 4);
                self::same($original->consume('x')->accepted, true);
            }
        }
        self::replacementUnderPressure();
        return self::$checks;
    }

    private static function capacityFailure(callable $operation): void
    {
        $caught = false;
        try {
            $operation();
        } catch (BackendCapacityException) {
            $caught = true;
        }
        self::same($caught, true);
    }

    private static function replacementUnderPressure(): void
    {
        // Cross every old/new algorithm pair, with different fingerprints
        // even for same-algorithm replacement, after expiry or explicit reset.
        foreach ([
            [new FixedWindowPolicy(3, 10), 10],
            [new SlidingWindowLogPolicy(3, 10), 11],
            [new TokenBucketPolicy(3, 1, 10), 20],
            [new SlidingWindowCounterPolicy(3, 10), 20],
            [new GcraPolicy(3, 1, 10), 20],
        ] as [$old, $expiry]) {
            foreach ([new FixedWindowPolicy(4, 100), new SlidingWindowLogPolicy(4, 100),
                new TokenBucketPolicy(4, 1, 100), new SlidingWindowCounterPolicy(4, 100),
                new GcraPolicy(4, 1, 100)] as $new) {
                foreach ([[false, false], [true, false], [false, true], [true, true]] as [$reset, $atomic]) {
                    $clock = new TestClock();
                    $backend = new InMemoryBackend($clock, 2, 4, 3);
                    $target = BucketKey::from('replacement', 'target');
                    $other = BucketKey::from('replacement', 'other');
                    $third = BucketKey::from('replacement', 'third');
                    $neighbor = new SlidingWindowLogPolicy(4, 100);
                    self::same($backend->consume($target, $old, 1)->accepted, true);
                    self::same($backend->consume($other, $neighbor, 1)->accepted, true);
                    $clock->ms = 1;
                    self::same($backend->consume($target, $old, 1)->accepted, true);
                    $clock->ms = $reset ? 2 : $expiry - 1;
                    self::mismatch(fn () => $backend->consume($target, $new, 1));
                    self::mismatch(fn () => $backend->inspect($target, $new));
                    self::mismatch(fn () => $backend->reset($target, $new));
                    $neighborCharge = new RateLimitCharge($other, $neighbor);
                    $replacementCharge = new RateLimitCharge($target, $new);
                    if ($atomic) {
                        $beforeNeighbor = $backend->inspect($other, $neighbor);
                        self::mismatch(fn () => $backend->consumeMany(new RateLimitBatch($neighborCharge, $replacementCharge)));
                        self::mismatch(fn () => $backend->consumeMany(new RateLimitBatch($replacementCharge, $neighborCharge)));
                        $afterNeighbor = $backend->inspect($other, $neighbor);
                        self::same([$afterNeighbor->remaining, $afterNeighbor->resetAfterMilliseconds],
                            [$beforeNeighbor->remaining, $beforeNeighbor->resetAfterMilliseconds]);
                    }
                    self::same($backend->inspect($target, $old)->remaining < $old->capacity, true);
                    if ($reset) {
                        $backend->reset($target, $old);
                    } else {
                        $clock->ms = $expiry;
                    }
                    if ($atomic) {
                        $result = $backend->consumeMany(new RateLimitBatch($replacementCharge, $neighborCharge));
                        self::same($result->accepted, true);
                        self::same(array_map(static fn ($snapshot): int => $snapshot->remaining, $result->snapshots), [3, 2]);
                    } else {
                        self::same($backend->consume($target, $new, 1)->snapshot->remaining, 3);
                        self::same($backend->consume($other, $neighbor, 1)->snapshot->remaining, 2);
                    }
                    if (!$new instanceof SlidingWindowLogPolicy) {
                        ++$clock->ms;
                        self::same($backend->consume($other, $neighbor, 1)->snapshot->remaining, 1);
                    }
                    ++$clock->ms;
                    $expected = $new instanceof SlidingWindowLogPolicy ? 2 : 1;
                    // Both budgets are exhausted. The old policy must not leave
                    // a stale expiry entry that could select the new active bucket.
                    self::capacityFailure(fn () => $backend->consume($other, $neighbor, 1));
                    self::same($backend->inspect($other, $neighbor)->remaining, $expected);
                    self::same($backend->inspect($target, $new)->remaining, 3);
                    self::capacityFailure(fn () => $backend->consume($third, new FixedWindowPolicy(1, 100), 1));
                    if ($atomic) {
                        // A late key-capacity failure must not debit an already
                        // active candidate, even when it needs no log entries.
                        $thirdCharge = new RateLimitCharge($third, new FixedWindowPolicy(1, 100));
                        self::capacityFailure(fn () => $backend->consumeMany(new RateLimitBatch($replacementCharge, $thirdCharge)));
                        self::same($backend->inspect($target, $new)->remaining, 3);
                        self::same($backend->inspect($third, $thirdCharge->policy)->remaining, 1);
                    }
                    $clock->ms = 100;
                    self::same($backend->consume($other, $neighbor, 1)->snapshot->remaining, $expected);
                    self::same($backend->inspect($target, $new)->remaining, 3);
                    self::same($backend->pruneExpired(2), 0);
                    $backend->reset($target, $new);
                    self::same($backend->inspect($target, $old)->remaining, 3);
                    self::same($backend->consume($third, new FixedWindowPolicy(1, 100), 1)->accepted, true);
                    self::same($backend->inspect($other, $neighbor)->remaining, $expected);
                }
            }
        }
    }
}
