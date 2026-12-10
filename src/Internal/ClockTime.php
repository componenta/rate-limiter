<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

use Componenta\RateLimiter\Exception\{BackendFailureException, ClockRegressionException};
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Throwable;

/** @internal Shared exact clock conversion and per-instance monotonicity check. */
final class ClockTime
{
    public static function observe(ClockInterface $clock, int $horizon, int $highWater): int
    {
        try {
            $date = $clock->now();
            if ($date::class !== DateTimeImmutable::class) {
                $date = DateTimeImmutable::createFromInterface($date);
            }
            $seconds = $date->getTimestamp();
            $milliseconds = (int) $date->format('v');
        } catch (Throwable $e) {
            throw new BackendFailureException('Clock observation failed.', 0, $e);
        }
        if ($seconds < 0 || $seconds > intdiv(Limits::MAX, 1000)) {
            throw new BackendFailureException('Clock is outside the supported time range.');
        }
        $now = $seconds * 1000 + $milliseconds;
        if ($now > Limits::MAX - $horizon) {
            throw new BackendFailureException('Clock plus recovery horizon exceeds the supported range.');
        }
        if ($now < $highWater) {
            throw new ClockRegressionException('Clock moved backwards.');
        }
        return $now;
    }
}
