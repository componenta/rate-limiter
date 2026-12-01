<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ClockScenarios;

it('uses authoritative immutable instants and rejects overlapping operations', fn () => ClockScenarios::run());
