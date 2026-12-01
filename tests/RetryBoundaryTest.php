<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\RetryBoundaryScenarios;

it('honors exact retry and reset boundaries for fixed, log and token policies across exhaustive short traces', fn () => RetryBoundaryScenarios::runPolicies(false));
it('honors exact retry and reset boundaries for counter and GCRA policies across exhaustive short traces', fn () => RetryBoundaryScenarios::runPolicies(true));
