<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\Scenarios;

it('enforces weighted fixed windows', static fn () => Scenarios::fixed());
it('refills fractional token buckets exactly', static fn () => Scenarios::token());
it('enforces exact weighted rolling windows', static fn () => Scenarios::sliding());
it('isolates identities, rejects invalid operations and bounds storage', static fn () => Scenarios::boundaries());
it('handles extreme arithmetic, overlap and invalid result states', static fn () => Scenarios::advanced());
it('matches independent deterministic models', static fn () => Scenarios::models());
