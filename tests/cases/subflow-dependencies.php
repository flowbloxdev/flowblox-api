<?php
declare(strict_types=1);

function assertDependencyFailure(string $code, callable $action): void
{
    $error = TestRunner::assertThrows(FbProjectDependencyException::class, $action);
    TestRunner::assertSame($code, $error->errorCode, 'Correct dependency error code');
}

function testPrivateChildBlocksPublication(SubflowFixture $fixture): void
{
    $fixture->saveReferences(1, [SubflowFixture::child()]);

    assertDependencyFailure('PUBLIC_PROJECT_PRIVATE_DEPENDENCY', static function () use ($fixture): void {
        $fixture->setVisibility(1, 1);
    });
    TestRunner::assertSame(0, $fixture->scalar('SELECT Visibility FROM FbProject WHERE ProjectID=1'), 'Publication failure rolls back');
}

function testForeignPrivateChildIsInaccessible(SubflowFixture $fixture): void
{
    assertDependencyFailure('PROJECT_DEPENDENCY_NOT_ACCESSIBLE', static function () use ($fixture): void {
        $fixture->saveReferences(1, [['Guid' => str_repeat('4', 32), 'Version' => 0]]);
    });
}

function testPublicReferenceProtectsChildVisibility(SubflowFixture $fixture): void
{
    $fixture->publishParentAndChild();

    assertDependencyFailure('PUBLIC_PROJECT_DEPENDENCY', static function () use ($fixture): void {
        $fixture->setVisibility(2, 0);
    });
}

function testStableReferenceProtectsChildAfterCurrentRemoval(SubflowFixture $fixture): void
{
    $fixture->publishParentAndChild();
    $fixture->snapshotParent();
    $fixture->saveReferences(1, []);

    assertDependencyFailure('PUBLIC_PROJECT_DEPENDENCY', static function () use ($fixture): void {
        $fixture->setVisibility(2, 0);
    });
    TestRunner::assertSame([str_repeat('2', 32)], fb_projectVersionSubFlows($fixture->db, str_repeat('1', 32), 1), 'Stable snapshot retains its dependencies');
}

function testUnknownStableVersionIsDistinctFromEmptyGraph(SubflowFixture $fixture): void
{
    TestRunner::assertSame(null, fb_projectVersionSubFlows($fixture->db, str_repeat('1', 32), 99), 'Unknown version must not look like an empty dependency graph');
}

function testCurrentMetadataExcludesHistoricalReferences(SubflowFixture $fixture): void
{
    $fixture->publishParentAndChild();
    $fixture->snapshotParent();
    $fixture->saveReferences(1, []);
    $projects = [['Guid' => str_repeat('1', 32)]];

    fb_attachSubFlows($fixture->db, $projects);

    TestRunner::assertSame([], $projects[0]['SubFlowGuids'], 'Latest metadata must not inherit historical links');
    TestRunner::assertSame(0, $fixture->scalar('SELECT COUNT(*) FROM FbProjectUsage WHERE SourceProjectID=1'), 'Usage describes current content only');
}

function testCurrentMetadataExposesOnlyChildGuids(SubflowFixture $fixture): void
{
    $fixture->saveReferences(1, [SubflowFixture::child()]);
    $projects = [['Guid' => str_repeat('1', 32)]];

    fb_attachSubFlows($fixture->db, $projects);

    TestRunner::assertSame([str_repeat('2', 32)], $projects[0]['SubFlowGuids'], 'Metadata exposes GUID identifiers');
}

function testLocalProjectFilesAreNotPortable(SubflowFixture $fixture): void
{
    $archive = SubflowFixture::archiveFor([], 'C:/private/child.fbprj');
    assertDependencyFailure('LOCAL_PROJECT_REFERENCE', static function () use ($archive): void {
        fb_projectReferences($archive, true);
    });
}

function testDynamicProjectFilesRemainPortable(SubflowFixture $fixture): void
{
    $archive = SubflowFixture::archiveFor([], '$User::ProjectFile');
    TestRunner::assertSame([], fb_projectReferences($archive, true), 'Dynamic inputs are not literal local file dependencies');
}

function testLiteralStableVersionPinsAreRetained(SubflowFixture $fixture): void
{
    $archive = SubflowFixture::archiveFor([['Guid' => str_repeat('2', 32), 'Version' => 7]]);
    TestRunner::assertSame(7, fb_projectReferences($archive)[0]['Version'], 'Literal stable version pin is retained');
}

function testReferenceBackfillIsIdempotent(SubflowFixture $fixture): void
{
    $fixture->publishParentAndChild();
    $fixture->snapshotParent();
    $fixture->saveReferences(1, []);
    $fixture->db->query("DELETE FROM FbSchemaMigration WHERE MigrationName='flowblox_db_migration_script_6.php'");

    fb_runPendingMigrations($fixture->db);
    fb_runPendingMigrations($fixture->db);

    TestRunner::assertSame([str_repeat('2', 32)], fb_projectVersionSubFlows($fixture->db, str_repeat('1', 32), 1), 'Repeated backfill reconstructs stable references');
}
