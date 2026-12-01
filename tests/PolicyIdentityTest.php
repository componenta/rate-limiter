<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\PolicyIdentityScenarios;

it('isolates active policy configurations and permits policy replacement after expiry or reset', static fn () => PolicyIdentityScenarios::run());
