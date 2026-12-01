<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\CanonicalIdentityScenarios;

it('matches canonical key and policy identities across storage implementations', static fn () => CanonicalIdentityScenarios::run());
