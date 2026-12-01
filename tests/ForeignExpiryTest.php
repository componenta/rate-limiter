<?php

declare(strict_types=1);

use Componenta\RateLimiter\Tests\ForeignExpiryScenarios;

it('reclaims foreign expired log entries without clearing active quota or scanning keys', fn () => ForeignExpiryScenarios::run());
