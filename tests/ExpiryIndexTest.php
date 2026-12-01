<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ExpiryIndexScenarios;

it('keeps exact bounded expiry ordering under insert, update and removal', static fn () => ExpiryIndexScenarios::run());
