<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('FLOWBLOX_RUN_DB_TESTS') !== '1') {
    http_response_code(404);
    exit("Enable FLOWBLOX_RUN_DB_TESTS=1 and select an isolated loopback database.\n");
}
require_once __DIR__ . '/support/TestRunner.php';
require_once __DIR__ . '/support/SubflowFixture.php';
require_once __DIR__ . '/cases/subflow-dependencies.php';

$runner = new TestRunner();
$cases = [
    'testPrivateChildBlocksPublication',
    'testForeignPrivateChildIsInaccessible',
    'testPublicReferenceProtectsChildVisibility',
    'testStableReferenceProtectsChildAfterCurrentRemoval',
    'testUnknownStableVersionIsDistinctFromEmptyGraph',
    'testCurrentMetadataExcludesHistoricalReferences',
    'testCurrentMetadataExposesOnlyChildGuids',
    'testLocalProjectFilesAreNotPortable',
    'testDynamicProjectFilesRemainPortable',
    'testLiteralStableVersionPinsAreRetained',
    'testReferenceBackfillIsIdempotent',
];
foreach ($cases as $case) {
    $runner->run($case, static function () use ($case): void {
        $fixture = new SubflowFixture();
        try {
            $fixture->setUp();
            $case($fixture);
        } finally {
            $fixture->tearDown();
        }
    });
}
$runner->finish();
