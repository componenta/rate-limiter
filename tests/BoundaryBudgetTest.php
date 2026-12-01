<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\BoundaryBudgetScenarios;

it('separates logical quota from resource admission and reclaims foreign logs at the time bound', fn () => BoundaryBudgetScenarios::run());
