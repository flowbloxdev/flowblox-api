<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('FLOWBLOX_RUN_DB_TESTS') !== '1') {
    exit("Enable FLOWBLOX_RUN_DB_TESTS=1 and select an isolated loopback database.\n");
}
require_once __DIR__ . '/support/TestRunner.php';
require_once __DIR__ . '/support/ApiSecurityFixture.php';
require_once __DIR__ . '/../api/helpers/project_revision.php';
require_once __DIR__ . '/cases/project-revisions.php';
$runner = new TestRunner();
foreach (['testProjectRevisionPrecisionMigration', 'testProjectWorkingRevisionMigration', 'testProjectRevisionResponses', 'testProjectRevisionConflicts',
    'testProjectRevisionLockRecheck', 'testProjectContentRevisionCommit'] as $case) {
    $runner->run($case, static function () use ($case): void {
        $fixture = new ApiSecurityFixture();
        try { $fixture->setUp(); $case($fixture); }
        finally { $fixture->tearDown(); }
    });
}
$runner->finish();
