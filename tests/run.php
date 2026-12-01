<?php

declare(strict_types=1);

error_reporting(E_ALL);
$firstDiagnostic = null;
set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$firstDiagnostic): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    $error = new ErrorException($message, 0, $severity, $file, $line);
    // Keep the failure visible even if code under test catches the exception.
    $firstDiagnostic ??= $error;
    throw $error;
});

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/TestClock.php';
require __DIR__ . '/Scenarios.php';
require __DIR__ . '/WeightedLogScenarios.php';
require __DIR__ . '/ExpiryScenarios.php';
require __DIR__ . '/ExpiryIndexScenarios.php';
require __DIR__ . '/ClockScenarios.php';
require __DIR__ . '/RetryBoundaryScenarios.php';
require __DIR__ . '/PublicContractScenarios.php';
require __DIR__ . '/ExtremeTimeScenarios.php';
require __DIR__ . '/PolicyIdentityScenarios.php';
require __DIR__ . '/BackendFailureScenarios.php';
require __DIR__ . '/CanonicalIdentityScenarios.php';
require __DIR__ . '/PolicySerializationScenarios.php';
require __DIR__ . '/ValueSerializationScenarios.php';
require __DIR__ . '/ResourceBudgetScenarios.php';
require __DIR__ . '/WindowLogScenarios.php';
require __DIR__ . '/BackendConformance.php';
require __DIR__ . '/MixedBudgetScenarios.php';
require __DIR__ . '/ForeignExpiryScenarios.php';
require __DIR__ . '/ExtendedPolicyScenarios.php';
require __DIR__ . '/CompositeScenarios.php';
require __DIR__ . '/LogicalBudgetScenarios.php';
require __DIR__ . '/CompositeBudgetScenarios.php';
require __DIR__ . '/BoundaryBudgetScenarios.php';
require __DIR__ . '/StoreDrainScenarios.php';
require __DIR__ . '/IndexIntegrityScenarios.php';

$count = \Componenta\RateLimiter\Tests\Scenarios::run() + \Componenta\RateLimiter\Tests\WeightedLogScenarios::run()
    + \Componenta\RateLimiter\Tests\ExpiryScenarios::run()
    + \Componenta\RateLimiter\Tests\ExpiryIndexScenarios::run()
    + \Componenta\RateLimiter\Tests\ClockScenarios::run()
    + \Componenta\RateLimiter\Tests\RetryBoundaryScenarios::run()
    + \Componenta\RateLimiter\Tests\PublicContractScenarios::run()
    + \Componenta\RateLimiter\Tests\ExtremeTimeScenarios::run()
    + \Componenta\RateLimiter\Tests\PolicyIdentityScenarios::run()
    + \Componenta\RateLimiter\Tests\BackendFailureScenarios::run()
    + \Componenta\RateLimiter\Tests\CanonicalIdentityScenarios::run()
    + \Componenta\RateLimiter\Tests\PolicySerializationScenarios::run()
    + \Componenta\RateLimiter\Tests\ValueSerializationScenarios::run()
    + \Componenta\RateLimiter\Tests\ResourceBudgetScenarios::run()
    + \Componenta\RateLimiter\Tests\WindowLogScenarios::run()
    + \Componenta\RateLimiter\Tests\BackendConformance::memory()
    + \Componenta\RateLimiter\Tests\BackendConformance::memoryAtomic()
    + \Componenta\RateLimiter\Tests\MixedBudgetScenarios::run()
    + \Componenta\RateLimiter\Tests\ForeignExpiryScenarios::run()
    + \Componenta\RateLimiter\Tests\ExtendedPolicyScenarios::run()
    + \Componenta\RateLimiter\Tests\CompositeScenarios::run()
    + \Componenta\RateLimiter\Tests\LogicalBudgetScenarios::run()
    + \Componenta\RateLimiter\Tests\CompositeBudgetScenarios::run()
    + \Componenta\RateLimiter\Tests\BoundaryBudgetScenarios::run()
    + \Componenta\RateLimiter\Tests\StoreDrainScenarios::run()
    + \Componenta\RateLimiter\Tests\IndexIntegrityScenarios::run();
if ($firstDiagnostic !== null) {
    throw $firstDiagnostic;
}
echo "OK: {$count} assertions\n";
