<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

use SplQueue;

/** @internal Mutable queue exclusively owned by the in-memory backend. */
final class WindowLog
{
    /** @var SplQueue<array{int, int}> */
    private SplQueue $entries;
    private int $used = 0;

    public function __construct()
    {
        $this->entries = new SplQueue();
    }

    public function expire(int $cutoff): void
    {
        while (!$this->entries->isEmpty() && $this->entries->bottom()[0] <= $cutoff) {
            $this->used -= $this->entries->dequeue()[1];
        }
    }

    public function used(): int
    {
        return $this->used;
    }

    public function append(int $now, int $cost): void
    {
        if (!$this->entries->isEmpty() && $this->entries->top()[0] === $now) {
            $this->entries->offsetSet($this->entries->count() - 1, [$now, $this->entries->top()[1] + $cost]);
        } else {
            $this->entries->enqueue([$now, $cost]);
        }
        $this->used += $cost;
    }

    public function retryAfter(int $deficit, int $now, int $window): int
    {
        foreach ($this->entries as [$timestamp, $cost]) {
            $deficit -= $cost;
            if ($deficit <= 0) {
                return $timestamp + $window - $now;
            }
        }
        throw new \LogicException('Unreachable sliding-window deficit.');
    }
}
