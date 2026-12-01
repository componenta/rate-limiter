<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ExtremeTimeScenarios;

it('preserves exact quota arithmetic and rejects out-of-range clock operations', static fn () => ExtremeTimeScenarios::run());
