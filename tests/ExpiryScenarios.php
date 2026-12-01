<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\{BackendCapacityException, PolicyMismatchException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

final class ExpiryScenarios
{
    private static function same(mixed $actual, mixed $expected): void
    {
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
        } elseif ($actual !== $expected) {
            throw new RuntimeException(sprintf('Expected %s, got %s', var_export($expected, true), var_export($actual, true)));
        }
    }

    /** Independent active-bucket model, not an expiry-index model. */
    public static function run(): int
    {
        $clock = new TestClock();
        $backend = new InMemoryBackend($clock, 13, 30);
        $policies = [new FixedWindowPolicy(4, 17), new SlidingWindowLogPolicy(4, 13), new TokenBucketPolicy(4, 2, 9)];
        $limiters = array_map(static fn ($policy) => new RateLimiter('expiry', $policy, $backend), $policies);
        /** @var array<int, array{int, list<int>}> $buckets */
        $buckets = [];
        $count = 0;
        $random = new Randomizer(new Mt19937(170492));
        for ($i = 0; $i < 25_000; ++$i) {
            $clock->ms += $random->getInt(0, 3) === 0 ? $random->getInt(1, 4) : 0;
            $now = $clock->ms;
            $subject = $random->getInt(0, 24);
            $policy = $random->getInt(0, 2);
            $operation = $random->getInt(0, 9);
            $cost = $random->getInt(1, 4);
            // Store only accepted unit-cost events. Token credit is reconstructed
            // from scratch from those events, never using a stored expiry value.
            $snapshot = static function (int $kind, array $events) use ($now): array {
                if ($events === []) {
                    return [4, 0];
                }
                if ($kind === 0) {
                    return $now >= $events[0] + 17 ? [4, 0] : [4 - count($events), $events[0] + 17 - $now];
                }
                if ($kind === 1) {
                    $active = array_filter($events, static fn (int $t): bool => $t > $now - 13);
                    return $active === [] ? [4, 0] : [4 - count($active), max($active) + 13 - $now];
                }
                $balance = 36;
                $previous = $events[0];
                foreach ($events as $time) {
                    $balance = min(36, $balance + 2 * ($time - $previous)) - 9;
                    $previous = $time;
                }
                $balance = min(36, $balance + 2 * ($now - $previous));
                $delay = 0;
                while ($balance + 2 * $delay < 36) {
                    ++$delay;
                }
                return [intdiv($balance, 9), $delay];
            };
            foreach ($buckets as $key => [$kind, $events]) {
                if ($snapshot($kind, $events)[1] === 0) {
                    unset($buckets[$key]);
                }
            }
            $expected = $buckets[$subject] ?? [$policy, []];
            $expectedFailure = $expected[0] !== $policy ? PolicyMismatchException::class : null;
            if ($expectedFailure === null && $operation >= 2 && !isset($buckets[$subject]) && count($buckets) === 13) {
                $expectedFailure = BackendCapacityException::class;
            }
            $limiter = $limiters[$policy];
            $failure = null;
            try {
                if ($operation === 0) {
                    $limiter->reset((string) $subject);
                } elseif ($operation === 1) {
                    $result = $limiter->inspect((string) $subject);
                } else {
                    $decision = $limiter->consume((string) $subject, $cost);
                }
            } catch (PolicyMismatchException|BackendCapacityException $e) {
                $failure = $e::class;
            }
            self::same($failure, $expectedFailure);
            ++$count;
            if ($failure !== null) {
                continue;
            }
            if ($operation === 0) {
                unset($buckets[$subject]);
            } elseif ($operation === 1) {
                self::same([$result->remaining, $result->resetAfterMilliseconds], $snapshot($policy, $expected[1]));
                ++$count;
            } else {
                $events = $expected[1];
                $allowed = $snapshot($policy, $events)[0] >= $cost;
                if ($allowed) {
                    for ($j = 0; $j < $cost; ++$j) {
                        $events[] = $now;
                    }
                    $buckets[$subject] = [$policy, $events];
                }
                self::same([$decision->accepted, $decision->snapshot->remaining, $decision->snapshot->resetAfterMilliseconds], [$allowed, ...$snapshot($policy, $events)]);
                ++$count;
            }
        }
        return $count;
    }
}
