<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ResourceBudgetScenarios;

it('bounds all retained rolling-log entries without debiting failed admissions', fn () => ResourceBudgetScenarios::budget());
it('reclaims expired log entries under mixed key and entry pressure', fn () => ResourceBudgetScenarios::reclamation());
it('performs bounded cleanup with authoritative time and preserves active quota', fn () => ResourceBudgetScenarios::cleanup());

it('compacts sparse tables only during maintenance at exact independent occupancy thresholds', fn () => ResourceBudgetScenarios::sparseMaintenance());
