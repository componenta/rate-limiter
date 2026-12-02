<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\IndexIntegrityScenarios;

it('fails closed on inconsistent expiry indexes and payloads without deleting live quota or partially debiting a batch', fn () => IndexIntegrityScenarios::run());
