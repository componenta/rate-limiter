<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Exception;

final class InvalidStoredStateException extends \RuntimeException implements RateLimiterExceptionInterface
{
}
