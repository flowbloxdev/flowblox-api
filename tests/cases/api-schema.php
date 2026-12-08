<?php
declare(strict_types=1);

function testCounterMigrationsAreRetrySafe(ApiSecurityFixture $fixture): void
{
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM FbSchemaMigration WHERE MigrationName = 'flowblox_db_migration_script_0.sql'") === 1,
        'Fresh schema also applies and records migrations');
    foreach (['FbProject', 'ExtensionVersion'] as $table) {
        $fixture->db->query("ALTER TABLE `$table` DROP COLUMN DownloadCount");
    }
    $fixture->db->query("DELETE FROM FbSchemaMigration WHERE MigrationName = 'flowblox_db_migration_script_0.sql'");
    fb_runPendingMigrations($fixture->db);
    fb_runPendingMigrations($fixture->db);
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'DownloadCount'") === 4,
        'Existing schema upgrades all four download counters and repeated startup is idempotent');
}

function testClassificationMigrationPreservesContent(ApiSecurityFixture $fixture): void
{
    // Emulate an upgraded database containing legacy and canonical values.
    $fixture->db->query("ALTER TABLE FbProject ALTER COLUMN Classification SET DEFAULT 'Standard'");
    $fixture->db->query("UPDATE FbProject SET Classification=CASE WHEN ProjectID=2 THEN 'Function' WHEN ProjectID=3 THEN 'Solution' ELSE 'Standard' END");
    $fixture->db->query("DELETE FROM FbSchemaMigration WHERE MigrationName='flowblox_db_migration_script_4.sql'");
    $beforeMigration = $fixture->db->query('SELECT ProjectID,Guid,Content,UpdatedAt FROM FbProject ORDER BY ProjectID')->fetch_all(MYSQLI_ASSOC);
    fb_runPendingMigrations($fixture->db);
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM FbProject WHERE Classification='Standard'") === 0
        && $fixture->scalar("SELECT COUNT(*) FROM FbProject WHERE Classification='Solution'") === 4
        && $fixture->scalar("SELECT COUNT(*) FROM FbProject WHERE Classification='Function'") === 1,
        'Classification migration translates legacy rows while preserving Function and Solution');
    $classificationDefault = $fixture->db->query("SHOW COLUMNS FROM FbProject LIKE 'Classification'")->fetch_assoc();
    TestRunner::assertTrue($classificationDefault['Default'] === 'Solution' && $classificationDefault['Null'] === 'NO',
        'Classification migration changes the required database default to Solution');
    TestRunner::assertTrue($fixture->db->query('SELECT ProjectID,Guid,Content,UpdatedAt FROM FbProject ORDER BY ProjectID')->fetch_all(MYSQLI_ASSOC) === $beforeMigration,
        'Classification migration preserves project identity, content and update timestamps');
    fb_runPendingMigrations($fixture->db);
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM FbSchemaMigration WHERE MigrationName='flowblox_db_migration_script_4.sql'") === 1,
        'Repeated startup records the classification migration once');
    // The SQL is also safe to retry after a partially completed DDL operation.
    fb_execSqlBatch($fixture->db, file_get_contents($fixture->root . '/api/_private/sql/migrations/flowblox_db_migration_script_4.sql'));
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM FbProject WHERE Classification='Solution'") === 4,
        'Classification migration itself is idempotent');
}

function testReferenceBackfillAndSynchronization(ApiSecurityFixture $fixture): void
{
    $fixture->db->query("DELETE FROM FbSchemaMigration WHERE MigrationName = 'flowblox_db_migration_script_2.php'");
    fb_runPendingMigrations($fixture->db);
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM FbProjectUsage WHERE SourceProjectID=1') === 2,
        'Application migration backfills unique real references, excludes self/origin/text/dynamic references, and retains unknown targets');
    foreach (['INSERT', 'UPDATE', 'DELETE'] as $operation) {
        $fixture->db->query("CREATE TRIGGER usage_count_$operation BEFORE $operation ON FbProjectUsage FOR EACH ROW SET @usageWrites = COALESCE(@usageWrites,0)+1");
    }
    $fixture->db->query('SET @usageWrites=0');
    require_once $fixture->root . '/api/helpers/project_usage.php';
    $fixture->db->begin_transaction(); fb_syncProjectUsage($fixture->db, 1, fb_projectUsageTargets($fixture->projectArchive)); $fixture->db->commit();
    TestRunner::assertTrue($fixture->scalar('SELECT @usageWrites') === 0, 'Identical content performs no link writes');
    $fixture->db->begin_transaction(); fb_syncProjectUsage($fixture->db, 1, [$fixture->publicGuid]); $fixture->db->commit();
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM FbProjectUsage WHERE SourceProjectID=1') === 1,
        'Sync removes obsolete references');
    $fixture->db->begin_transaction(); fb_syncProjectUsage($fixture->db, 3, [$fixture->publicGuid]); $fixture->db->commit();
    $fixture->db->query("UPDATE FbProject SET Classification='Function', Visibility=1 WHERE ProjectID=2");
}

