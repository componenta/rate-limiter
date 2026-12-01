<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\CompositeBudgetScenarios;

it('matches an independent logical quota and capacity oracle across mixed single and batch operations', fn () => CompositeBudgetScenarios::run());
