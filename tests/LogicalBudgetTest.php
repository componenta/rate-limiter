<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\LogicalBudgetScenarios;

it('admits requests according to logical resource usage regardless of cleanup order and policy horizons', fn () => LogicalBudgetScenarios::run());
