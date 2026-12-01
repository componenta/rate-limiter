<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Backend\InMemoryBackend;
use Componenta\RateLimiter\Policy\FixedWindowPolicy;
use Componenta\RateLimiter\{BucketKey, RateLimiter, RateLimitResult, RateLimitSnapshot};
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

final class ValueSerializationScenarios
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

    private static function payload(string $class, array $data): string
    {
        return sprintf('O:%d:"%s":%s', strlen($class), $class, substr(serialize($data), 2));
    }

    private static function rejects(string $class, array $data): void
    {
        self::throws(InvalidArgumentException::class, fn () => unserialize(self::payload($class, $data), ['allowed_classes' => [$class, RateLimitSnapshot::class]]));
    }

    public static function run(): int
    {
        self::$checks = 0;
        $max = 4503599627370495;
        $key = BucketKey::from('scope', 'subject');
        $empty = new RateLimitSnapshot(5, 0, 10);
        $full = new RateLimitSnapshot($max, $max, 0);
        $cases = [
            [$key, ['digest' => $key->digest]],
            [$empty, ['limit' => 5, 'remaining' => 0, 'resetAfterMilliseconds' => 10]],
            [$full, ['limit' => $max, 'remaining' => $max, 'resetAfterMilliseconds' => 0]],
            [new RateLimitSnapshot($max, 0, $max), ['limit' => $max, 'remaining' => 0, 'resetAfterMilliseconds' => $max]],
            [new RateLimitResult(true, $empty, 0), ['accepted' => true, 'snapshot' => $empty, 'retryAfterMilliseconds' => 0]],
            [new RateLimitResult(false, $empty, 10), ['accepted' => false, 'snapshot' => $empty, 'retryAfterMilliseconds' => 10]],
        ];
        foreach ($cases as [$value, $fields]) {
            $class = $value::class;
            $encoded = serialize($value);
            self::same($encoded, self::payload($class, $fields));
            foreach ([$encoded, self::payload($class, array_reverse($fields, true))] as $input) {
                $restored = unserialize($input, ['allowed_classes' => [$class, RateLimitSnapshot::class]]);
                self::same($restored::class, $class);
                self::same(serialize($restored), $encoded);
            }
            foreach (array_keys($fields) as $name) {
                $missing = $fields;
                unset($missing[$name]);
                self::rejects($class, $missing);
                self::rejects($class, $missing + ['unexpected' => 1]);
            }
            self::rejects($class, $fields + ['unexpected' => 1]);
        }
        foreach (['', str_repeat('a', 63), str_repeat('a', 65), str_repeat('G', 64), str_repeat('A', 64), str_repeat('a', 64) . "\n", 123, null, []] as $invalid) {
            self::rejects(BucketKey::class, ['digest' => $invalid]);
        }
        $snapshot = ['limit' => 5, 'remaining' => 1, 'resetAfterMilliseconds' => 10];
        foreach ([
            'limit' => [0, -1, $max + 1, '5', 5.0, null],
            'remaining' => [-1, 6, 5, '1', 1.0, null],
            'resetAfterMilliseconds' => [-1, 0, $max + 1, '10', 10.0, null],
        ] as $name => $invalidValues) {
            foreach ($invalidValues as $invalid) {
                self::rejects(RateLimitSnapshot::class, array_replace($snapshot, [$name => $invalid]));
            }
        }
        self::rejects(RateLimitSnapshot::class, ['limit' => 5, 'remaining' => 5, 'resetAfterMilliseconds' => 1]);
        $decision = ['accepted' => false, 'snapshot' => $empty, 'retryAfterMilliseconds' => 5];
        foreach ([
            'accepted' => [true, 0, 'false', null],
            'snapshot' => [$key, $full, [], null],
            'retryAfterMilliseconds' => [-1, 0, 11, '5', 5.0, null],
        ] as $name => $invalidValues) {
            foreach ($invalidValues as $invalid) {
                self::rejects(RateLimitResult::class, array_replace($decision, [$name => $invalid]));
            }
        }
        self::rejects(RateLimitResult::class, ['accepted' => true, 'snapshot' => $full, 'retryAfterMilliseconds' => 0]);

        $backend = new InMemoryBackend(new TestClock(), 1, 1);
        $limiter = new RateLimiter('scope', new FixedWindowPolicy(1, 10), $backend);
        self::same($limiter->consume('x')->accepted, true);
        self::throws(LogicException::class, fn () => serialize($backend));
        self::throws(LogicException::class, fn () => serialize($limiter));
        self::throws(LogicException::class, fn () => unserialize(self::payload(InMemoryBackend::class, []), ['allowed_classes' => [InMemoryBackend::class]]));
        self::same($limiter->inspect('x')->remaining, 0);
        self::same($limiter->consume('x')->accepted, false);
        return self::$checks;
    }
}
