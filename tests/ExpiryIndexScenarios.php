<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Internal\ExpiryIndex;
use PHPUnit\Framework\Assert;
use RuntimeException;

final class ExpiryIndexScenarios
{
    private static function same(mixed $actual, mixed $expected): void
    {
        if (class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual);
        } elseif ($actual !== $expected) {
            throw new RuntimeException(sprintf('Expected %s, got %s', var_export($expected, true), var_export($actual, true)));
        }
    }

    public static function run(): int
    {
        $index = new ExpiryIndex();
        $oracle = [];
        $count = 0;
        mt_srand(123903);
        for ($i = 0; $i < 25_000; ++$i) {
            $key = 'k' . mt_rand(0, 149);
            if (mt_rand(0, 2) === 0) {
                $index->remove($key);
                unset($oracle[$key]);
            } else {
                $deadline = mt_rand(1, 200);
                $index->set($key, $deadline);
                $oracle[$key] = $deadline;
            }
            $min = $oracle === [] ? null : min($oracle);
            $now = mt_rand(0, 205);
            $expired = $index->expiredKey($now);
            self::same($expired === null, $min === null || $min > $now);
            ++$count;
            if ($min !== null) {
                self::same($index->expiredKey($min - 1), null);
                $first = $index->expiredKey($min);
                self::same($first === null ? null : ($oracle[$first] ?? null), $min);
                $count += 2;
                if ($expired !== null) {
                    self::same($oracle[$expired] ?? null, $min);
                    ++$count;
                }
            }
        }
        while ($oracle !== []) {
            $min = min($oracle);
            $key = $index->expiredKey($min);
            self::same($key === null ? null : ($oracle[$key] ?? null), $min);
            if ($key === null) {
                throw new RuntimeException('Missing expiry key.');
            }
            $index->remove($key);
            unset($oracle[$key]);
            ++$count;
        }
        self::same($index->expiredKey(PHP_INT_MAX), null);
        return $count + 1;
    }
}
