<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/support/TestRunner.php';
require_once __DIR__ . '/support/RateLimitFixture.php';
require_once __DIR__ . '/cases/rate-limit.php';
require_once __DIR__ . '/../api/helpers/virus_total_rate_limiter.php';

$cases = [
    'testFourRequestsAreAllowed',
    'testFifthRequestWaitsForRemainingWindow',
    'testNextRequestUsesNextExpiringSlot',
    'testFailedRequestsConsumeBudget',
    'testApiKeysHaveIndependentBudgets',
    'testWaitingRequestsRecheckCompetingWorkers',
    'testEightProcessesShareFourSlots',
    'testUnavailableRateStorageBlocksDispatch',
];
$runner = new TestRunner();
foreach ($cases as $case) {
    $runner->run($case, static function () use ($case): void {
        $fixture = new RateLimitFixture();
        $fixture->setUp();
        try {
            $case($fixture);
        } finally {
            $fixture->tearDown();
        }
    });
}
$corruptStates = [
    'invalid-json' => 'broken',
    'object-instead-of-array' => '{}',
    'non-numeric-timestamp' => '["invalid"]',
    'negative-timestamp' => '[-1]',
    'too-many-timestamps' => '[1,2,3,4,5]',
];
foreach ($corruptStates as $name => $state) {
    $runner->run('rate-storage/rejects-' . $name, static function () use ($state): void {
        $fixture = new RateLimitFixture();
        $fixture->setUp();
        try {
            testCorruptRateStateBlocksDispatch($fixture, $state);
        } finally {
            $fixture->tearDown();
        }
    });
}
$runner->finish();
