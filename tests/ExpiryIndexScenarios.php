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
        return $count + 1 + self::structuralOracle() + self::sparseCompaction() + self::physicalCompaction();
    }

    /** Exercise actual compaction and regrowth, preserving ties and key identity. */
    public static function sparseCompaction(): int
    {
        $index = new ExpiryIndex();
        $random = new Randomizer(new Mt19937(631208));
        $properties = array_map(static fn (string $name): \ReflectionProperty => new \ReflectionProperty(ExpiryIndex::class, $name),
            ['keys', 'deadlines', 'positions']);
        $count = 0;
        $keys = [];
        for ($i = 0; $i < 4096; ++$i) {
            $keys[] = match ($i % 3) {
                0 => (string) $i,
                1 => '0' . $i,
                default => 'key-' . $i,
            };
        }

        for ($cycle = 0; $cycle < 2; ++$cycle) {
            $oracle = [];
            foreach ($keys as $key) {
                $deadline = $random->getInt(1, 200);
                $index->set($key, $deadline);
                $oracle[$key] = $deadline;
            }
            $order = $random->shuffleArray($keys);
            foreach (array_slice($order, 0, 3072) as $key) {
                $index->remove($key);
                unset($oracle[$key]);
            }
            $before = array_map(static fn (\ReflectionProperty $p): mixed => $p->getValue($index), $properties);
            $index->compactIfSparse();
            $after = array_map(static fn (\ReflectionProperty $p): mixed => $p->getValue($index), $properties);
            self::same($after, $before);
            ++$count;
            unset($before, $after);

            // Update arbitrary survivors after the backing tables have
            // moved, then drain by deadline, not by their insertion order.
            foreach (array_slice($order, 3072, 1024) as $key) {
                $deadline = $random->getInt(0, 200);
                $index->set($key, $deadline);
                $oracle[$key] = $deadline;
            }
            while ($oracle !== []) {
                $minimum = min($oracle);
                self::same($index->expiredKey($minimum - 1), null);
                $key = $index->expiredKey($minimum);
                self::same($key === null ? null : ($oracle[$key] ?? null), $minimum);
                $count += 2;
                if ($key === null) {
                    throw new RuntimeException('Missing compacted expiry key.');
                }
                $index->remove($key);
                unset($oracle[$key]);
                if (count($oracle) === 256) {
                    $index->compactIfSparse();
                }
            }
            $index->compactIfSparse();
            self::same($index->expiredKey(PHP_INT_MAX), null);
            ++$count;
        }
        return $count;
    }

    /**
     * Verify the physical resource contract, not just the equal contents of
     * the arrays. Rebuilding two of the three tables is insufficient.
     * Warm the measured path separately; keep no copies of its arrays and
     * perform assertions only outside the memory measurement.
     */
    public static function physicalCompaction(): int
    {
        $measure = static function (): array {
            $index = new ExpiryIndex();
            $baseline = memory_get_usage(false);
            for ($i = 0; $i < 16_384; ++$i) {
                $index->set('physical-' . $i, $i);
            }
            $full = memory_get_usage(false) - $baseline;
            for ($i = 0; $i < 16_256; ++$i) {
                $index->remove('physical-' . $i);
            }
            $index->compactIfSparse();
            $retained = memory_get_usage(false) - $baseline;

            // Check that memory was not reclaimed by accidentally deleting
            // the live suffix. Its entire expiry order must still be exact.
            $valid = true;
            for ($i = 16_256; $i < 16_384; ++$i) {
                $valid = $valid && $index->expiredKey($i) === 'physical-' . $i;
                $index->remove('physical-' . $i);
            }
            return [$full, $retained, $valid && $index->expiredKey(PHP_INT_MAX) === null];
        };
        $measure();
        [$full, $retained, $valid] = $measure();
        self::same($valid, true);
        self::same($full > 0, true);
        // Relative tolerance (with a floor for small runtime allocations)
        // allows allocator variation, but not a full-size surviving array.
        self::same($retained <= max(64 * 1024, intdiv($full, 10)), true);
        return 3;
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
