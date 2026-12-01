<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ValueSerializationScenarios;

it('validates restored public values and rejects serialization of live memory state', static fn () => ValueSerializationScenarios::run());
