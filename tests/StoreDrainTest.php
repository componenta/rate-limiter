<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\StoreDrainScenarios;

it('drains and refills indexes and bucket storage without losing live quota or the clock watermark', fn () => StoreDrainScenarios::run());
