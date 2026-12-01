<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\BucketKey;
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, IndeterminateOperationException, PolicyMismatchException, RateLimiterExceptionInterface};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\{RateLimitBackendInterface, RateLimiter, RateLimitResult, RateLimitSnapshot};
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

final class PublicContractScenarios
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

    public static function run(): int
    {
        self::$checks = 0;
        self::values();
        self::delegation();
        return self::$checks;
    }

    private static function values(): void
    {
        $max = 4503599627370495;
        foreach ([PHP_INT_MIN, -1, 0, $max + 1, PHP_INT_MAX] as $invalid) {
            foreach ([FixedWindowPolicy::class, SlidingWindowLogPolicy::class] as $class) {
                self::throws(InvalidArgumentException::class, fn () => new $class($invalid, 1));
                self::throws(InvalidArgumentException::class, fn () => new $class(1, $invalid));
            }
            self::throws(InvalidArgumentException::class, fn () => new TokenBucketPolicy($invalid, 1, 1));
            self::throws(InvalidArgumentException::class, fn () => new TokenBucketPolicy(1, $invalid, 1));
            self::throws(InvalidArgumentException::class, fn () => new TokenBucketPolicy(1, 1, $invalid));
            self::throws(InvalidArgumentException::class, fn () => new RateLimitSnapshot($invalid, 0, $invalid === 0 ? 0 : 1));
        }
        foreach ([-1, PHP_INT_MIN, $max + 1, PHP_INT_MAX] as $invalid) {
            self::throws(InvalidArgumentException::class, fn () => new RateLimitSnapshot(1, 0, $invalid));
        }
        foreach ([-1, PHP_INT_MIN, 0, $max + 1, PHP_INT_MAX] as $invalid) {
            self::throws(InvalidArgumentException::class, fn () => new RateLimitResult(false, new RateLimitSnapshot($max, 0, $max), $invalid));
        }
        foreach ([FixedWindowPolicy::class, SlidingWindowLogPolicy::class] as $class) {
            $p = new $class($max, $max);
            self::same([$p->capacity, $p->windowMilliseconds], [$max, $max]);
        }
        $p = new TokenBucketPolicy(1, $max, $max);
        self::same([$p->capacity, $p->refillTokens, $p->refillPeriodMilliseconds], [1, $max, $max]);
        $p = new TokenBucketPolicy($max, 1, 1);
        self::same($p->capacity, $max);
        $snapshot = new RateLimitSnapshot($max, 0, $max);
        self::same((new RateLimitResult(false, $snapshot, $max))->retryAfterMilliseconds, $max);
        self::same((new RateLimitResult(true, $snapshot, 0))->snapshot, $snapshot);
        $subject = str_repeat("\x00\xff", 512);
        self::same(strlen(BucketKey::from($subject, $subject)->digest), 64);
        foreach (['', $subject . 'x'] as $invalid) {
            self::throws(InvalidArgumentException::class, fn () => BucketKey::from($invalid, 'x'));
            self::throws(InvalidArgumentException::class, fn () => BucketKey::from('x', $invalid));
        }
    }

    private static function delegation(): void
    {
        // A controllable external adapter isolates facade behavior from the
        // duplicate validation and failure handling of the memory backend.
        $backend = new class implements RateLimitBackendInterface {
            public array $calls = [];
            public ?RateLimiterExceptionInterface $failure = null;
            public RateLimitResult $result;
            public RateLimitSnapshot $snapshot;

            public function consume(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy, int $cost): RateLimitResult
            {
                $this->calls[] = ['consume', $key->digest, $policy, $cost];
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                return $this->result;
            }

            public function inspect(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): RateLimitSnapshot
            {
                $this->calls[] = ['inspect', $key->digest, $policy];
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                return $this->snapshot;
            }

            public function reset(BucketKey $key, FixedWindowPolicy|SlidingWindowCounterPolicy|SlidingWindowLogPolicy|TokenBucketPolicy|GcraPolicy $policy): void
            {
                $this->calls[] = ['reset', $key->digest, $policy];
                if ($this->failure !== null) {
                    throw $this->failure;
                }
            }
        };
        foreach ([new FixedWindowPolicy(5, 10), new SlidingWindowLogPolicy(5, 10), new TokenBucketPolicy(5, 1, 10), new SlidingWindowCounterPolicy(5, 10), new GcraPolicy(5, 1, 10)] as $policy) {
            $backend->calls = [];
            $backend->failure = null;
            $backend->snapshot = new RateLimitSnapshot(5, 1, 10);
            $backend->result = new RateLimitResult(false, $backend->snapshot, 4);
            $limiter = new RateLimiter('a', $policy, $backend);
            $digest = 'b5b147eed3f5fe4ab788c03cfb45fc92f2e5c6dac8ad2d73cf558b947316bfc9';
            foreach ([PHP_INT_MIN, -1, 0, 6, PHP_INT_MAX] as $invalid) {
                self::throws(InvalidArgumentException::class, fn () => $limiter->consume('bc', $invalid));
            }
            foreach (['', str_repeat('a', 1025)] as $invalid) {
                self::throws(InvalidArgumentException::class, fn () => new RateLimiter($invalid, $policy, $backend));
                self::throws(InvalidArgumentException::class, fn () => $limiter->consume($invalid));
                self::throws(InvalidArgumentException::class, fn () => $limiter->inspect($invalid));
                self::throws(InvalidArgumentException::class, fn () => $limiter->reset($invalid));
            }
            self::same($backend->calls, []);
            self::same($limiter->consume('bc', 4), $backend->result);
            self::same($limiter->inspect('bc'), $backend->snapshot);
            $backend->result = new RateLimitResult(true, $backend->snapshot, 0);
            self::same($limiter->consume('bc'), $backend->result);
            $limiter->reset('bc');
            self::same($backend->calls, [['consume', $digest, $policy, 4], ['inspect', $digest, $policy], ['consume', $digest, $policy, 1], ['reset', $digest, $policy]]);

            foreach ([new BackendFailureException('unavailable'), new PolicyMismatchException('changed')] as $failure) {
                $backend->failure = $failure;
                $backend->calls = [];
                self::same(self::throws($failure::class, fn () => $limiter->consume('bc', 2)), $failure);
                self::same(self::throws($failure::class, fn () => $limiter->inspect('bc')), $failure);
                self::same(self::throws($failure::class, fn () => $limiter->reset('bc')), $failure);
                self::same($backend->calls, [['consume', $digest, $policy, 2], ['inspect', $digest, $policy], ['reset', $digest, $policy]]);
            }
            $backend->failure = new BackendCapacityException('full');
            $backend->calls = [];
            self::same(self::throws(BackendCapacityException::class, fn () => $limiter->consume('bc')), $backend->failure);
            self::same($backend->calls, [['consume', $digest, $policy, 1]]);

            $backend->failure = new IndeterminateOperationException('commit unknown');
            $backend->calls = [];
            self::same(self::throws(IndeterminateOperationException::class, fn () => $limiter->consume('bc', 2)), $backend->failure);
            self::same(self::throws(IndeterminateOperationException::class, fn () => $limiter->reset('bc')), $backend->failure);
            self::same($backend->calls, [['consume', $digest, $policy, 2], ['reset', $digest, $policy]]);
        }
    }
}
