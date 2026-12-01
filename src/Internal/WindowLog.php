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
        if ($this->head === $this->tail || $this->entries[$this->head][0] > $cutoff) {
            return;
        }
        // Scan short prefixes cheaply; binary search large expiry batches.
        $next = $this->head + 1;
        $probe = $this->head + 63;
        if ($probe < $this->tail && $this->entries[$probe][0] <= $cutoff) {
            $next = $probe + 1;
            $high = $this->tail;
            while ($next < $high) {
                $mid = $next + intdiv($high - $next, 2);
                if ($this->entries[$mid][0] <= $cutoff) {
                    $next = $mid + 1;
                } else {
                    $high = $mid;
                }
            }
        } else {
            while ($next < $this->tail && $this->entries[$next][0] <= $cutoff) {
                ++$next;
            }
        }
        // The modular prefix distance releases the entire expired weight exactly.
        $prefix = $this->entries[$next - 1][1];
        $this->used -= ($prefix - $this->base) & Limits::MAX;
        $this->base = $prefix;
        if ($next === $this->tail) {
            $this->entries = [];
            $this->head = $this->tail = $this->base = 0;
        } elseif ($next >= $this->tail - $next) {
            // Compact the surviving suffix in native code; offset is relative to
            // the first retained entry, because earlier indexes were unset.
            $this->entries = array_slice($this->entries, $next - $this->head);
            $this->tail -= $next;
            $this->head = 0;
        } else {
            while ($this->head < $next) {
                unset($this->entries[$this->head++]);
            }
        }
    }

    public function used(): int
    {
        return $this->used;
    }

    /** The caller must own a non-empty log. */
    public function firstTimestamp(): int
    {
        return $this->entries[$this->head][0];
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
