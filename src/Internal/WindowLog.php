<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

use Componenta\RateLimiter\Exception\InvalidStoredStateException;

/** @internal Indexed queue exclusively owned by the in-memory backend. */
final class WindowLog
{
    /** @var array<int, int> */
    private array $timestamps = [];
    /** @var array<int, int> Cumulative credit modulo 2^52. */
    private array $prefixes = [];
    private int $head = 0;
    private int $tail = 0;
    private int $base = 0;
    private int $used = 0;

    public function expire(int $cutoff): void
    {
        if ($this->head === $this->tail || $this->timestamps[$this->head] > $cutoff) {
            return;
        }
        // Scan short prefixes cheaply; binary search large expiry batches.
        $next = $this->head + 1;
        $probe = $this->head + 63;
        if ($probe < $this->tail && $this->timestamps[$probe] <= $cutoff) {
            $next = $probe + 1;
            $high = $this->tail;
            while ($next < $high) {
                $mid = $next + intdiv($high - $next, 2);
                if ($this->timestamps[$mid] <= $cutoff) {
                    $next = $mid + 1;
                } else {
                    $high = $mid;
                }
            }
        } else {
            while ($next < $this->tail && $this->timestamps[$next] <= $cutoff) {
                ++$next;
            }
        }
        // The modular prefix distance releases the entire expired weight exactly.
        $prefix = $this->prefixes[$next - 1];
        $this->used -= ($prefix - $this->base) & Limits::MAX;
        $this->base = $prefix;
        if ($next === $this->tail) {
            $this->timestamps = [];
            $this->prefixes = [];
            $this->head = $this->tail = $this->base = 0;
        } elseif ($next >= $this->tail - $next) {
            // Compact the surviving suffix in native code; offset is relative to
            // the first retained entry, because earlier indexes were unset.
            $this->timestamps = array_slice($this->timestamps, $next - $this->head);
            $this->prefixes = array_slice($this->prefixes, $next - $this->head);
            $this->tail -= $next;
            $this->head = 0;
        } else {
            while ($this->head < $next) {
                unset($this->timestamps[$this->head], $this->prefixes[$this->head]);
                ++$this->head;
            }
        }
    }

    /** Check the bounded journal metadata before pruning and return its oldest timestamp. */
    public function validatedFirstTimestamp(int $observedAt, int $window, int $capacity): int
    {
        $count = $this->tail - $this->head;
        if ($count < 1 || $count > $window || $this->used < $count || $this->used > Limits::MAX
            || $this->used > $capacity || $this->timestamps[$this->tail - 1] !== $observedAt) {
            throw new InvalidStoredStateException('Active sliding-window record has inconsistent quota or deadline.');
        }
        $first = $this->timestamps[$this->head];
        if ($first < 0 || $first > $observedAt || $first <= $observedAt - $window) {
            throw new InvalidStoredStateException('Invalid oldest sliding-window observation.');
        }
        return $first;
    }

    public function used(): int
    {
        return $this->used;
    }

    /** The caller must own a non-empty log. */
    public function firstTimestamp(): int
    {
        return $this->timestamps[$this->head];
    }

    public function entryCount(): int
    {
        return $this->tail - $this->head;
    }

    public function needsEntry(int $now): bool
    {
        return $this->head === $this->tail || $this->timestamps[$this->tail - 1] !== $now;
    }

    public function append(int $now, int $cost): void
    {
        // Active credit never exceeds 2^52-1. Modular distance from base is
        // therefore the exact, strictly increasing active prefix sum.
        $this->used += $cost;
        $prefix = ($this->base + $this->used) & Limits::MAX;
        $last = $this->tail - 1;
        if ($last >= $this->head && $this->timestamps[$last] === $now) {
            $this->prefixes[$last] = $prefix;
        } else {
            $this->timestamps[$this->tail] = $now;
            $this->prefixes[$this->tail++] = $prefix;
        }
    }

    public function retryAfter(int $deficit, int $now, int $window): int
    {
        if ($deficit < 1 || $deficit > $this->used) {
            throw new \LogicException('Unreachable sliding-window deficit.');
        }
        // The smallest and largest possible deficits recover at the first
        // and last live entry respectively; no binary search is necessary.
        if ($deficit === 1) {
            return $this->timestamps[$this->head] + $window - $now;
        }
        if ($deficit === $this->used) {
            return $this->timestamps[$this->tail - 1] + $window - $now;
        }
        $low = $this->head;
        $high = $this->tail - 1;
        while ($low < $high) {
            $mid = $low + intdiv($high - $low, 2);
            $prefix = ($this->prefixes[$mid] - $this->base) & Limits::MAX;
            if ($prefix < $deficit) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        return $this->timestamps[$low] + $window - $now;
    }
}
