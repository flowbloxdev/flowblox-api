<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('FLOWBLOX_RUN_DB_TESTS') !== '1') {
    http_response_code(404);
    exit("Enable FLOWBLOX_RUN_DB_TESTS=1 and select an isolated loopback database.\n");
}
require_once __DIR__ . '/support/TestRunner.php';
require_once __DIR__ . '/support/ApiSecurityFixture.php';
require_once __DIR__ . '/cases/api-schema.php';
require_once __DIR__ . '/cases/api-access.php';
require_once __DIR__ . '/cases/api-password-reset.php';
require_once __DIR__ . '/cases/api-profiles.php';
require_once __DIR__ . '/cases/api-downloads.php';
require_once __DIR__ . '/cases/api-administration.php';

$runner = new TestRunner();
$cases = [
    'testCounterMigrationsAreRetrySafe',
    'testClassificationMigrationPreservesContent',
    'testReferenceBackfillAndSynchronization',
    'testAnonymousAndForeignMutationsLeaveDataUnchanged',
    'testPasswordResetLocksAfterFiveFailures',
    'testPasswordResetRejectsExpiredCodes',
    'testPasswordResetIsSingleUseAndRevokesSessions',
    'testProfilesEnforcePrivacyAndSessionValidation',
    'testProjectVersionsRespectVisibility',
    'testClassificationFiltersRespectVisibleReferrers',
    'testProjectDownloadAccounting',
    'testProjectRelevanceIsAppliedBeforePagination',
    'testExtensionDownloadAccountingAndVisibility',
    'testFailedDownloadAccountingRollsBack',
    'testConcurrentDownloadsKeepAllIncrements',
    'testAdministrationRequiresSeparateHttpsPermission',
    'testAccountErasureRollsBackAndPreservesOtherOwners',
    'testRetentionHonorsLocksAndDailyGate',
    'testOrdinaryRequestsTriggerOnlyDueMaintenance',
];
foreach ($cases as $case) {
    $runner->run($case, static function () use ($case): void {
        $fixture = new ApiSecurityFixture();
        try {
            $fixture->setUp();
            $case($fixture);
        } finally {
            $fixture->tearDown();
        }
    });
}
$runner->finish();
