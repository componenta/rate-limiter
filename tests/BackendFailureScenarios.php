<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Exception\{BackendCapacityException, BackendFailureException, ClockRegressionException, IndeterminateOperationException, InvalidStoredStateException, PolicyMismatchException, RateLimiterExceptionInterface, UnsupportedPolicyException};
use Componenta\RateLimiter\Policy\{FixedWindowPolicy, GcraPolicy, SlidingWindowCounterPolicy, SlidingWindowLogPolicy, TokenBucketPolicy};
use Componenta\RateLimiter\RateLimiter;
use DateTimeImmutable;
use Error;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Throwable;

final class BackendFailureScenarios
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
    private static function throws(string $type, callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $e) {
            self::same($e::class, $type);
            return $e;
        }
        throw new RuntimeException('Expected ' . $type);
    }

    public static function run(): int
    {
        self::$checks = 0;
        self::boundsAndOwnership();
        self::failureMatrix();
        self::exceptionContract();
        return self::$checks;
    }

    private static function boundsAndOwnership(): void
    {
        $clock = new TestClock();
        $max = 4503599627370495;
        foreach ([PHP_INT_MIN, -1, 0, $max + 1, PHP_INT_MAX] as $invalid) {
            self::throws(InvalidArgumentException::class, fn () => new InMemoryBackend($clock, $invalid, 1));
            self::throws(InvalidArgumentException::class, fn () => new InMemoryBackend($clock, 1, $invalid));
        }
        // Configuring large bounds does not allocate that many entries eagerly.
        $backend = new InMemoryBackend($clock, $max, $max);
        $limiter = new RateLimiter('ownership', new SlidingWindowLogPolicy(2, 100), $backend);
        self::same($limiter->consume('x')->accepted, true);
        // A shallow copy would share the mutable expiry index and rolling log.
        self::throws(Error::class, static fn () => clone $backend);
        self::same($limiter->inspect('x')->remaining, 1);
        self::same($limiter->consume('x')->accepted, true);
        self::same($limiter->consume('x')->accepted, false);
    }

    private static function failureMatrix(): void
    {
        foreach ([new FixedWindowPolicy(2, 10), new SlidingWindowLogPolicy(2, 10), new TokenBucketPolicy(2, 2, 10),
            new SlidingWindowCounterPolicy(2, 5), new GcraPolicy(2, 2, 10)] as $policy) {
            $clock = new class implements ClockInterface {
                public DateTimeImmutable $date;
                public ?Throwable $failure = null;
                public int $calls = 0;

                public function now(): DateTimeImmutable
                {
                    ++$this->calls;
                    if ($this->failure !== null) {
                        throw $this->failure;
                    }
                    return $this->date;
                }
            };
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.010Z');
            $backend = new InMemoryBackend($clock, 1, 2);
            $limiter = new RateLimiter('failures', $policy, $backend);
            self::same($limiter->consume('x', 2)->accepted, true);
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.011Z');
            // Even inspection of a missing key advances the backend-wide high-water mark.
            self::same($limiter->inspect('missing')->remaining, 2);
            $operations = [fn () => $limiter->consume('x'), fn () => $limiter->inspect('x'), fn () => $limiter->reset('x')];
            foreach ([new RuntimeException('clock failed'), new Error('clock error')] as $cause) {
                $clock->failure = $cause;
                foreach ($operations as $operation) {
                    $calls = $clock->calls;
                    $e = self::throws(BackendFailureException::class, $operation);
                    self::same($e->getPrevious(), $cause);
                    self::same($clock->calls, $calls + 1);
                }
                $clock->failure = null;
                $snapshot = $limiter->inspect('x');
                self::same([$snapshot->remaining, $snapshot->resetAfterMilliseconds], [0, 9]);
                self::throws(BackendCapacityException::class, fn () => $limiter->consume('missing'));
            }
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.010Z');
            foreach ($operations as $operation) {
                $calls = $clock->calls;
                self::throws(ClockRegressionException::class, $operation);
                self::same($clock->calls, $calls + 1);
            }
            // Rejected policy must not observe the clock, poison time or clear quota.
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:01.000Z');
            $unsupported = new RateLimiter('failures', new SlidingWindowLogPolicy(3, 10), $backend);
            $calls = $clock->calls;
            self::throws(UnsupportedPolicyException::class, fn () => $unsupported->consume('x'));
            self::throws(UnsupportedPolicyException::class, fn () => $unsupported->inspect('x'));
            self::throws(UnsupportedPolicyException::class, fn () => $unsupported->reset('x'));
            self::same($clock->calls, $calls);
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.011Z');
            $snapshot = $limiter->inspect('x');
            self::same([$snapshot->remaining, $snapshot->resetAfterMilliseconds], [0, 9]);
            self::same($limiter->consume('x', 2)->accepted, false);
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.019Z');
            self::same($limiter->consume('x', 2)->accepted, false);
            $clock->date = new DateTimeImmutable('1970-01-01T00:00:00.020Z');
            self::same($limiter->consume('missing', 2)->accepted, true);
            $limiter->reset('missing');
            self::same($limiter->consume('x', 2)->accepted, true);
        }
    }

    private static function exceptionContract(): void
    {
        foreach ([BackendCapacityException::class, BackendFailureException::class, ClockRegressionException::class,
            IndeterminateOperationException::class, InvalidStoredStateException::class, PolicyMismatchException::class,
            UnsupportedPolicyException::class] as $class) {
            $caught = null;
            try {
                throw new $class('test');
            } catch (RateLimiterExceptionInterface $e) {
                $caught = $e::class;
            }
            self::same($caught, $class);
        }
    }
}
