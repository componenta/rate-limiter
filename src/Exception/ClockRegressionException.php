<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Exception;

final class ClockRegressionException extends \RuntimeException implements RateLimiterExceptionInterface
{
}
