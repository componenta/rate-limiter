<?php

declare(strict_types=1);

namespace Componenta\RateLimiter\Exception;

final class UnsupportedPolicyException extends \RuntimeException implements RateLimiterExceptionInterface
{
}
