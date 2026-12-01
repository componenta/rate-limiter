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

    public function set(string $key, int $deadline): void
    {
        $position = $this->positions[$key] ?? null;
        if ($position === null) {
            $position = count($this->keys);
            $this->positions[$key] = $position;
            $this->keys[] = $key;
            $this->deadlines[] = $deadline;
            $this->up($position);
            return;
        }
        $old = $this->deadlines[$position];
        if ($deadline === $old) {
            return;
        }
        $this->deadlines[$position] = $deadline;
        if ($deadline < $old) {
            $this->up($position);
        } else {
            $this->down($position);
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
            $this->up($position);
        } elseif ($deadline > $old) {
            $this->down($position);
        }
    }

    public function expiredKey(int $now): ?string
    {
        return isset($this->deadlines[0]) && $this->deadlines[0] <= $now ? $this->keys[0] : null;
    }

    private function up(int $position): void
    {
        while ($position > 0) {
            $parent = intdiv($position - 1, 2);
            if ($this->deadlines[$parent] <= $this->deadlines[$position]) {
                return;
            }
            $this->swap($position, $parent);
            $position = $parent;
        }
    }

    private function down(int $position): void
    {
        $size = count($this->keys);
        while (($left = 2 * $position + 1) < $size) {
            $right = $left + 1;
            $child = $right < $size && $this->deadlines[$right] < $this->deadlines[$left] ? $right : $left;
            if ($this->deadlines[$position] <= $this->deadlines[$child]) {
                return;
            }
            $this->swap($position, $child);
            $position = $child;
        }
    }

    private function swap(int $a, int $b): void
    {
        $keyA = $this->keys[$a];
        $keyB = $this->keys[$b];
        [$this->keys[$a], $this->keys[$b]] = [$keyB, $keyA];
        [$this->deadlines[$a], $this->deadlines[$b]] = [$this->deadlines[$b], $this->deadlines[$a]];
        $this->positions[$keyA] = $b;
        $this->positions[$keyB] = $a;
    }
}
