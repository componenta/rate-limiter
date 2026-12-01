<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\PolicySerializationScenarios;

it('reconstructs policy identities from validated parameters rather than serialized digests', static fn () => PolicySerializationScenarios::run());
