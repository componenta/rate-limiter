<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use Componenta\RateLimiter\Internal\ExpiryIndex;
use PHPUnit\Framework\Assert;
use Random\Engine\Mt19937;
use Random\Randomizer;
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
        $random = new Randomizer(new Mt19937(123903));
        for ($i = 0; $i < 25_000; ++$i) {
            $key = 'k' . $random->getInt(0, 149);
            if ($random->getInt(0, 2) === 0) {
                $index->remove($key);
                unset($oracle[$key]);
            } else {
                $deadline = $random->getInt(1, 200);
                $index->set($key, $deadline);
                $oracle[$key] = $deadline;
            }
            $min = $oracle === [] ? null : min($oracle);
            $now = $random->getInt(0, 205);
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
        return $count + 1 + self::structuralOracle();
    }

    /**
     * Check the complete heap and reverse position index, not just the root.
     * Dense ties exercise no-move, upward and downward repairs after removing
     * an arbitrary entry, including moving the last item into its slot.
     */
    public static function structuralOracle(): int
    {
        $random = new Randomizer(new Mt19937(190013));
        $keysProperty = new \ReflectionProperty(ExpiryIndex::class, 'keys');
        $deadlinesProperty = new \ReflectionProperty(ExpiryIndex::class, 'deadlines');
        $positionsProperty = new \ReflectionProperty(ExpiryIndex::class, 'positions');
        $checks = 0;
        foreach ([1, 2, 3, 7, 32, 63] as $size) {
            $index = new ExpiryIndex();
            $oracle = [];
            for ($step = 0; $step < 600; ++$step) {
                $key = 'k' . $random->getInt(1, $size);
                if ($random->getInt(0, 4) < 2) {
                    $index->remove($key);
                    unset($oracle[$key]);
                } else {
                    $deadline = $random->getInt(0, 7);
                    $index->set($key, $deadline);
                    $oracle[$key] = $deadline;
                }

                $keys = $keysProperty->getValue($index);
                $deadlines = $deadlinesProperty->getValue($index);
                $positions = $positionsProperty->getValue($index);
                self::same(array_is_list($keys) && array_is_list($deadlines), true);
                self::same(count($keys), count($oracle));
                self::same(count($deadlines), count($oracle));
                self::same(count($positions), count($oracle));
                $checks += 4;

                $actual = [];
                $valid = true;
                foreach ($keys as $position => $storedKey) {
                    $valid = $valid
                        && ($positions[$storedKey] ?? null) === $position
                        && ($position === 0 || $deadlines[intdiv($position - 1, 2)] <= $deadlines[$position]);
                    $actual[$storedKey] = $deadlines[$position];
                }
                ksort($actual);
                ksort($oracle);
                self::same($valid, true);
                self::same($actual, $oracle);
                $checks += 2;
            }
        }
        return $checks;
    }
}
