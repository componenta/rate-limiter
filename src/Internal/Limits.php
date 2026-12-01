<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Internal;

use InvalidArgumentException;

/** @internal */
final class Limits
{
    public const int MAX = 4503599627370495;

    public static function positive(int $value, string $name): void
    {
        if ($value < 1 || $value > self::MAX) {
            throw new InvalidArgumentException($name . ' must be in 1..' . self::MAX . '.');
        }
    }

    public static function identifier(string $value, string $name): void
    {
        if ($value === '' || strlen($value) > 1024) {
            throw new InvalidArgumentException($name . ' must contain 1..1024 bytes.');
        }
    }

    public static function cost(int $cost, int $capacity): void
    {
        if ($cost < 1 || $cost > $capacity) {
            throw new InvalidArgumentException('Cost must be in 1..capacity.');
        }
    }

    public static function ceilDiv(int $numerator, int $denominator): int
    {
        return intdiv($numerator, $denominator) + ($numerator % $denominator === 0 ? 0 : 1);
    }
}
