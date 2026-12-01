<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Exception;

final class IndeterminateOperationException extends \RuntimeException implements RateLimiterExceptionInterface
{
}
