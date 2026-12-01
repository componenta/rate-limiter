<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\BackendFailureScenarios;

it('preserves active quota across backend failures and enforces ownership and exception contracts', static fn () => BackendFailureScenarios::run());
