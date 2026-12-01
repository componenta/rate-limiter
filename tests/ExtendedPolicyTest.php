<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ExtendedPolicyScenarios;

it('honors the arithmetic and temporal boundaries of both extended policies', fn () => ExtendedPolicyScenarios::boundaries());
it('matches independent large rational vectors for the extended policies', fn () => ExtendedPolicyScenarios::largeRationalVectors());
it('does not allocate quota records during inspection or prolong their lifetime', fn () => ExtendedPolicyScenarios::inspectionOwnership());
it('matches the independent sliding-window counter event model', fn () => ExtendedPolicyScenarios::counterModel());
it('matches token-bucket decisions under equivalent GCRA parameters', fn () => ExtendedPolicyScenarios::gcraModel());
