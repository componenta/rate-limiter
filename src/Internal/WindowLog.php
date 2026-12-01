<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

/** @internal Indexed queue exclusively owned by the in-memory backend. */
final class WindowLog
{
    /** @var array<int, array{int, int}> timestamp and cumulative credit modulo 2^52 */
    private array $entries = [];
    private int $head = 0;
    private int $tail = 0;
    private int $base = 0;
    private int $used = 0;

    public function expire(int $cutoff): void
    {
        while ($this->head < $this->tail && $this->entries[$this->head][0] <= $cutoff) {
            $prefix = $this->entries[$this->head][1];
            $this->used -= ($prefix - $this->base) & Limits::MAX;
            $this->base = $prefix;
            unset($this->entries[$this->head++]);
        }
        if ($this->head === $this->tail) {
            $this->entries = [];
            $this->head = $this->tail = $this->base = 0;
        } elseif ($this->head >= $this->tail - $this->head) {
            // Bound index and array fragmentation; amortized linear in removed entries.
            $this->entries = array_values($this->entries);
            $this->tail -= $this->head;
            $this->head = 0;
        }
    }

    public function used(): int
    {
        return $this->used;
    }

    public function entryCount(): int
    {
        return $this->tail - $this->head;
    }

    public function needsEntry(int $now): bool
    {
        return $this->head === $this->tail || $this->entries[$this->tail - 1][0] !== $now;
    }

    public function append(int $now, int $cost): void
    {
        // Active credit never exceeds 2^52-1. Modular distance from base is
        // therefore the exact, strictly increasing active prefix sum.
        $this->used += $cost;
        $prefix = ($this->base + $this->used) & Limits::MAX;
        $last = $this->tail - 1;
        if ($last >= $this->head && $this->entries[$last][0] === $now) {
            $this->entries[$last][1] = $prefix;
        } else {
            $this->entries[$this->tail++] = [$now, $prefix];
        }
    }

    public function retryAfter(int $deficit, int $now, int $window): int
    {
        if ($deficit < 1 || $deficit > $this->used) {
            throw new \LogicException('Unreachable sliding-window deficit.');
        }
        $low = $this->head;
        $high = $this->tail - 1;
        while ($low < $high) {
            $mid = $low + intdiv($high - $low, 2);
            $prefix = ($this->entries[$mid][1] - $this->base) & Limits::MAX;
            if ($prefix < $deficit) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        return $this->entries[$low][0] + $window - $now;
    }
}
