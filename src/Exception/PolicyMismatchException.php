<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Exception;

final class PolicyMismatchException extends \RuntimeException implements RateLimiterExceptionInterface
{
}
