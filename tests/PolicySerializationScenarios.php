<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\PolicyMismatchException;
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class PolicySerializationScenarios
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

    /** Encode a controlled object fixture without invoking its constructor. */
    private static function payload(string $class, array $data): string
    {
        $encoded = serialize($data);
        return sprintf('O:%d:"%s":%s', strlen($class), $class, substr($encoded, 2));
    }

    private static function rejects(string $class, array $data): void
    {
        $rejected = false;
        try {
            unserialize(self::payload($class, $data), ['allowed_classes' => [$class]]);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        self::same($rejected, true);
    }

    public static function run(): int
    {
        self::$checks = 0;
        $max = 4503599627370495;
        $cases = [
            [new FixedWindowPolicy(4, 20), ['capacity' => 4, 'windowMilliseconds' => 20]],
            [new SlidingWindowLogPolicy(4, 20), ['capacity' => 4, 'windowMilliseconds' => 20]],
            [new TokenBucketPolicy(4, 2, 10), ['capacity' => 4, 'refillTokens' => 2, 'refillPeriodMilliseconds' => 10]],
            [new SlidingWindowCounterPolicy(4, 20), ['capacity' => 4, 'windowMilliseconds' => 20]],
            [new GcraPolicy(4, 2, 10), ['capacity' => 4, 'refillTokens' => 2, 'refillPeriodMilliseconds' => 10]],
            [new SlidingWindowCounterPolicy($max, 1), ['capacity' => $max, 'windowMilliseconds' => 1]],
            [new GcraPolicy(1, 1, $max), ['capacity' => 1, 'refillTokens' => 1, 'refillPeriodMilliseconds' => $max]],
            [new FixedWindowPolicy($max, 1), ['capacity' => $max, 'windowMilliseconds' => 1]],
            [new SlidingWindowLogPolicy(1, $max), ['capacity' => 1, 'windowMilliseconds' => $max]],
            [new TokenBucketPolicy(1, 1, $max), ['capacity' => 1, 'refillTokens' => 1, 'refillPeriodMilliseconds' => $max]],
        ];
        foreach ($cases as [$policy, $parameters]) {
            $class = $policy::class;
            $serialized = serialize($policy);
            self::same(str_contains($serialized, 's:11:"fingerprint";'), false);
            foreach ([$serialized, self::payload($class, array_reverse($parameters, true))] as $encoded) {
                $restored = unserialize($encoded, ['allowed_classes' => [$class]]);
                self::same($restored::class, $class);
                self::same($restored->fingerprint, $policy->fingerprint);
                foreach ($parameters as $name => $value) {
                    self::same($restored->$name, $value);
                }
            }
            foreach ($parameters as $name => $value) {
                $missing = $parameters;
                unset($missing[$name]);
                self::rejects($class, $missing);
                foreach ([null, false, (string) $value, (float) $value, [], 0, -1, $max + 1] as $invalid) {
                    self::rejects($class, array_replace($parameters, [$name => $invalid]));
                }
            }
            self::rejects($class, $parameters + ['unexpected' => 1]);
            self::rejects($class, $parameters + ['fingerprint' => $policy->fingerprint]);
        }
        self::rejects(TokenBucketPolicy::class, ['capacity' => $max, 'refillTokens' => 1, 'refillPeriodMilliseconds' => 2]);
        self::rejects(GcraPolicy::class, ['capacity' => $max, 'refillTokens' => 1, 'refillPeriodMilliseconds' => 2]);
        self::rejects(SlidingWindowCounterPolicy::class, ['capacity' => $max, 'windowMilliseconds' => 2]);
        self::rejects(SlidingWindowCounterPolicy::class, ['capacity' => 1, 'windowMilliseconds' => intdiv($max, 2) + 1]);

        foreach (array_slice($cases, 0, 5) as [$policy, $parameters]) {
            $class = $policy::class;
            $backend = new InMemoryBackend(new TestClock(), 1, 40);
            $limiter = new RateLimiter('policy', $policy, $backend);
            self::same($limiter->consume('x', 4)->accepted, true);
            $changed = array_replace($parameters, ['capacity' => 40]);
            // Old representation with a stale cached identity must not grant quota.
            self::rejects($class, $changed + ['fingerprint' => $policy->fingerprint]);
            $different = unserialize(self::payload($class, $changed), ['allowed_classes' => [$class]]);
            self::same($different->fingerprint === $policy->fingerprint, false);
            $other = new RateLimiter('policy', $different, $backend);
            $rejected = false;
            try {
                $other->consume('x', 36);
            } catch (PolicyMismatchException) {
                $rejected = true;
            }
            self::same($rejected, true);
            $restored = unserialize(serialize($policy), ['allowed_classes' => [$class]]);
            $same = new RateLimiter('policy', $restored, $backend);
            self::same($same->consume('x')->accepted, false);
            self::same($same->inspect('x')->remaining, 0);
        }
        return self::$checks;
    }
}
