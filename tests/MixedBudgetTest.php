<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\MixedBudgetScenarios;

it('matches a mixed-policy oracle under concurrent resource bounds and bounded expiry maintenance', fn () => MixedBudgetScenarios::run());
