<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

/** @internal Indexed minimum heap: exactly one deadline per retained bucket. */
final class ExpiryIndex
{
    /** @var array<int, string> */
    private array $keys = [];
    /** @var array<int, int> */
    private array $deadlines = [];
    /** @var array<string, int> */
    private array $positions = [];
    private int $peakSize = 0;

    public function set(string $key, int $deadline): void
    {
        $position = $this->positions[$key] ?? null;
        if ($position === null) {
            $position = count($this->keys);
            if ($position >= $this->peakSize) {
                $this->peakSize = $position + 1;
            }
            $this->positions[$key] = $position;
            $this->keys[] = $key;
            $this->deadlines[] = $deadline;
            $this->up($position, $key, $deadline);
            return;
        }
        $old = $this->deadlines[$position];
        if ($deadline === $old) {
            return;
        }
        $this->deadlines[$position] = $deadline;
        if ($deadline < $old) {
            $this->up($position, $key, $deadline);
        } else {
            $this->down($position, $key, $deadline);
        }
    }

    public function remove(string $key): void
    {
        $position = $this->positions[$key] ?? null;
        if ($position === null) {
            return;
        }
        $last = count($this->keys) - 1;
        if ($last === 0) {
            // PHP arrays retain their allocated capacity after unset/array_pop.
            // Release the backing tables once the index has become empty.
            $this->keys = [];
            $this->deadlines = [];
            $this->positions = [];
            $this->peakSize = 0;
            return;
        }
        $old = $this->deadlines[$position];
        unset($this->positions[$key]);
        if ($position === $last) {
            array_pop($this->keys);
            array_pop($this->deadlines);
            return;
        }
        $moved = $this->keys[$last];
        $deadline = $this->deadlines[$last];
        $this->keys[$position] = $moved;
        $this->deadlines[$position] = $deadline;
        $this->positions[$moved] = $position;
        array_pop($this->keys);
        array_pop($this->deadlines);
        if ($deadline < $old) {
            $this->up($position, $moved, $deadline);
        } elseif ($deadline > $old) {
            $this->down($position, $moved, $deadline);
        }
    }

    /** Compact sparsely populated tables during explicit backend maintenance. */
    public function compactIfSparse(): void
    {
        $size = count($this->keys);
        if ($this->peakSize < 1024 || $size > intdiv($this->peakSize, 4)) {
            return;
        }
        // Rebuild all three tables without changing heap positions or keys.
        // Retain original numeric and string keys, including numeric strings.
        $this->keys = array_slice($this->keys, 0, null, true);
        $this->deadlines = array_slice($this->deadlines, 0, null, true);
        $this->positions = array_slice($this->positions, 0, null, true);
        $this->peakSize = $size;
    }

    public function expiredKey(int $now): ?string
    {
        return isset($this->deadlines[0]) && $this->deadlines[0] <= $now ? $this->keys[0] : null;
    }

    private function up(int $position, string $key, int $deadline): void
    {
        // Carry the affected entry through the heap and fill the hole once.
        // This updates each displaced entry only once rather than swapping.
        $start = $position;
        while ($position > 0) {
            $parent = intdiv($position - 1, 2);
            if ($this->deadlines[$parent] <= $deadline) {
                break;
            }
            $moved = $this->keys[$parent];
            $this->keys[$position] = $moved;
            $this->deadlines[$position] = $this->deadlines[$parent];
            $this->positions[$moved] = $position;
            $position = $parent;
        }
        if ($position !== $start) {
            $this->keys[$position] = $key;
            $this->deadlines[$position] = $deadline;
            $this->positions[$key] = $position;
        }
    }

    private function down(int $position, string $key, int $deadline): void
    {
        $start = $position;
        $size = count($this->keys);
        while (($left = 2 * $position + 1) < $size) {
            $right = $left + 1;
            $child = $right < $size && $this->deadlines[$right] < $this->deadlines[$left] ? $right : $left;
            if ($deadline <= $this->deadlines[$child]) {
                break;
            }
            $moved = $this->keys[$child];
            $this->keys[$position] = $moved;
            $this->deadlines[$position] = $this->deadlines[$child];
            $this->positions[$moved] = $position;
            $position = $child;
        }
        if ($position !== $start) {
            $this->keys[$position] = $key;
            $this->deadlines[$position] = $deadline;
            $this->positions[$key] = $position;
        }
    }
}
