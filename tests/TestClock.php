<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Tests;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use RuntimeException;

final class TestClock implements ClockInterface
{
    public int $ms = 0;
    public int $calls = 0;
    public bool $fail = false;

    public function now(): DateTimeImmutable
    {
        ++$this->calls;
        if ($this->fail) {
            throw new RuntimeException('clock failure');
        }
        $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($this->ms, 1000), ($this->ms % 1000) * 1000));
        if ($date === false) {
            throw new RuntimeException('test clock conversion failed');
        }
        return $date;
    }
}
