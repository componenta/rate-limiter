<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\RetryBoundaryScenarios;

it('reports the earliest possible retry and full recovery across exhaustive short traces', static fn () => RetryBoundaryScenarios::run());
