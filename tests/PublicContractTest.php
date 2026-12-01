<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\PublicContractScenarios;

it('validates all public value boundaries and preserves external backend outcomes', static fn () => PublicContractScenarios::run());
