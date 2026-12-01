<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ExtendedPolicyScenarios;

it('validates extended policy decisions against independent and equivalent models', fn () => ExtendedPolicyScenarios::run());

it('does not allocate quota records during inspection or prolong their lifetime', fn () => ExtendedPolicyScenarios::inspectionOwnership());
