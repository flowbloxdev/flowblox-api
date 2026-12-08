<?php
declare(strict_types=1);

function testAnonymousAndForeignMutationsLeaveDataUnchanged(ApiSecurityFixture $fixture): void
{
    // Explicit anonymous/foreign-account mutation matrix; no scan service is used.
    $snapshot = [];
    foreach (['FbProject', 'FbProjectVersion', 'Extension', 'ExtensionVersion', 'ExtensionVersionDependency'] as $table) {
        $snapshot[$table] = $fixture->db->query("SELECT * FROM $table")->fetch_all(MYSQLI_ASSOC);
    }
    $matrix = [
        ['api/project.php', 'PUT', ['ProjectGuid'=>$fixture->privateGuid, 'Name'=>'tampered', 'ContentBase64'=>base64_encode($fixture->projectArchive)]],
        ['api/project.php', 'DELETE', ['ProjectGuid'=>$fixture->privateGuid]],
        ['api/project_version.php', 'POST', ['ProjectGuid'=>$fixture->privateGuid]],
        ['api/project_version.php', 'PUT', ['ProjectGuid'=>$fixture->privateGuid, 'VersionNumber'=>1, 'Comment'=>'tampered']],
        ['api/extension.php', 'PUT', ['ExtensionGuid'=>str_repeat('6',32), 'Description'=>'tampered']],
        ['api/extension.php', 'DELETE', ['ExtensionGuid'=>str_repeat('6',32)]],
        ['api/version.php', 'POST', ['ExtensionGuid'=>str_repeat('6',32), 'Version'=>'unauthorized', 'Content'=>base64_encode('PK')]],
        ['api/version.php', 'PUT', ['ExtensionGuid'=>str_repeat('6',32), 'Version'=>'1', 'Content'=>base64_encode('PK')]],
        ['api/version.php', 'DELETE', ['ExtensionGuid'=>str_repeat('6',32), 'VersionNumber'=>'1']],
    ];
    @unlink($fixture->testRoot . '/rate/' . hash('sha256','ip:127.0.0.1') . '.json');
    foreach ($matrix as [$path, $method, $body]) {
        TestRunner::assertTrue($fixture->request($path,$method,null,$body)['status'] === 401, 'Anonymous mutation denied: ' . $path . ' ' . $method);
        TestRunner::assertTrue($fixture->request($path,$method,$fixture->otherToken,$body)['status'] === 403, 'Foreign account mutation denied before upload/scan: ' . $path . ' ' . $method);
    }
    foreach ($snapshot as $table=>$rows) {
        TestRunner::assertTrue($fixture->db->query("SELECT * FROM $table")->fetch_all(MYSQLI_ASSOC) === $rows, 'Rejected requests leave stored metadata/content/dependencies unchanged: ' . $table);
    }
    TestRunner::assertTrue($fixture->request('api/project_content.php?guid='.$fixture->privateGuid,'PUT',$fixture->ownerToken,['Content'=>'tampered'])['status']===405,
        'Project download endpoint cannot mutate content');
    TestRunner::assertTrue($fixture->request('api/version_content.php?guid='.str_repeat('6',32).'&version=1','POST',$fixture->ownerToken,['content'=>'tampered'])['status']===405,
        'Extension download endpoint cannot mutate content');
    TestRunner::assertTrue($fixture->request('api/project.php','PUT',$fixture->ownerToken,['ProjectGuid'=>['invalid'],'Name'=>'tampered'])['status']===400,
        'Array identifiers rejected before SQL');
    TestRunner::assertTrue($fixture->request('api/project.php','PUT',$fixture->ownerToken,['ProjectGuid'=>$fixture->privateGuid,'ContentBase64'=>'not-base64!'])['status']===400,
        'Malformed base64 cannot replace current content');
    TestRunner::assertTrue($fixture->request('api/login.php','GET',null,['Username'=>'owner','Password'=>'fixture'])['status']===405,
        'Login requires POST');
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('FbProducts','FbUserProducts','FbLicenseToken','FbKeyStore')")===0,
        'Standalone installation creates no commercial tables');
    @unlink($fixture->testRoot . '/rate/' . hash('sha256','ip:127.0.0.1') . '.json');

}

function testProjectVersionsRespectVisibility(ApiSecurityFixture $fixture): void
{
    foreach ([$fixture->privateGuid, $fixture->dedicatedGuid] as $guid) {
        foreach (['api/project_version.php?guid=' . $guid,
                  'api/project_version.php?guid=' . $guid . '&version=1',
                  'api/project_version_content.php?guid=' . $guid . '&version=1',
                  'api/project_version_content.php?guid=' . $guid . '&version=1&mode=hasContent'] as $path) {
            TestRunner::assertTrue($fixture->request($path)['status'] === 404, 'Anonymous access to non-public versions denied');
            TestRunner::assertTrue($fixture->request($path, 'GET', $fixture->otherToken)['status'] === 404, 'Other account cannot access non-public versions');
            $response = $fixture->request($path, 'GET', $fixture->ownerToken);
            TestRunner::assertTrue($response['status'] === 200 && is_array($response['body']), 'Owner reads non-public versions: ' . $path);
        }
    }
    foreach (['api/project_version.php?guid=' . $fixture->publicGuid,
              'api/project_version.php?guid=' . $fixture->publicGuid . '&version=1',
              'api/project_version_content.php?guid=' . $fixture->publicGuid . '&version=1',
              'api/project_version_content.php?guid=' . $fixture->publicGuid . '&version=1&mode=hasContent'] as $path) {
        TestRunner::assertTrue($fixture->request($path)['status'] === 200, 'Public versions remain anonymously readable');
    }
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM FbSchemaMigration WHERE MigrationName IN ('001_maintenance_state.sql','002_retention_indexes.sql')") === 2, 'Additive schema migrations applied');
}

function testClassificationFiltersRespectVisibleReferrers(ApiSecurityFixture $fixture): void
{
    $fixture->db->query('UPDATE FbProject SET Visibility=1 WHERE ProjectID=3');
    $functions = $fixture->request('api/projects.php?classification=Function')['body'];
    TestRunner::assertTrue(count($functions) === 1 && $functions[0]['Guid'] === $fixture->publicGuid && $functions[0]['UsedByCount'] === 1,
        'Function search and public usage counts exclude private referrers');
    TestRunner::assertTrue($fixture->request('api/project.php?guid=' . $fixture->publicGuid, 'GET', $fixture->ownerToken)['body']['UsedByCount'] === 2,
        'Owners can additionally see reuse from their own private flows');
    TestRunner::assertTrue($fixture->request('api/projects.php?classification=invalid')['status'] === 400, 'Invalid classifications are rejected');
    TestRunner::assertTrue($fixture->request('api/projects.php?classification[]=Function')['status'] === 400, 'Array classification filters are rejected');
    $solutions = $fixture->request('api/projects.php?classification=Solution')['body'];
    TestRunner::assertTrue(count($solutions) === 1 && $solutions[0]['Classification'] === 'Solution', 'Solution is a separate searchable classification');
    TestRunner::assertTrue($fixture->request('api/projects.php?classification=Standard')['body'] === $solutions,
        'Legacy Standard search maps to canonical Solution metadata');
    $fixture->request('api/project.php', 'PUT', $fixture->ownerToken, ['ProjectGuid'=>$fixture->privateGuid, 'Classification'=>'Standard']);
    TestRunner::assertTrue($fixture->request('api/project.php?guid=' . $fixture->privateGuid, 'GET', $fixture->ownerToken)['body']['Classification'] === 'Solution',
        'Legacy classification updates store and return Solution');
    $fixture->request('api/project.php', 'PUT', $fixture->ownerToken, ['ProjectGuid'=>$fixture->publicGuid, 'Description'=>'updated fixture']);
    TestRunner::assertTrue($fixture->request('api/project.php?guid=' . $fixture->publicGuid)['body']['Classification'] === 'Function'
        && $fixture->scalar('SELECT COUNT(*) FROM FbProjectUsage WHERE SourceProjectID=1') === 1,
        'Legacy metadata-only clients preserve classification and references');
    $fixture->db->query('UPDATE FbProject SET Visibility=2 WHERE ProjectID=3');
}

