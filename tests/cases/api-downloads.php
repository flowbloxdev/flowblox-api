<?php
declare(strict_types=1);

function testProjectDownloadAccounting(ApiSecurityFixture $fixture): void
{
    $parentBefore = $fixture->scalar('SELECT DownloadCount FROM FbProject WHERE ProjectID=2');
    $versionBefore = $fixture->scalar('SELECT DownloadCount FROM FbProjectVersion WHERE ProjectID=2 AND VersionNumber=1');
    $fixture->request('api/project_version_content.php?guid=' . $fixture->publicGuid . '&version=1&mode=hasContent');
    TestRunner::assertTrue($fixture->scalar('SELECT DownloadCount FROM FbProject WHERE ProjectID=2') === $parentBefore, 'hasContent does not count downloads');
    TestRunner::assertTrue($fixture->request('api/project_content.php?guid=' . $fixture->publicGuid)['status'] === 200, 'Current project content downloads');
    TestRunner::assertTrue($fixture->scalar('SELECT DownloadCount FROM FbProject WHERE ProjectID=2') === $parentBefore + 1
        && $fixture->scalar('SELECT DownloadCount FROM FbProjectVersion WHERE ProjectID=2 AND VersionNumber=1') === $versionBefore,
        'Current-content request increments only the project total');
    $fixture->request('api/project_version_content.php?guid=' . $fixture->publicGuid . '&version=1');
    TestRunner::assertTrue($fixture->scalar('SELECT DownloadCount FROM FbProject WHERE ProjectID=2') === $parentBefore + 2
        && $fixture->scalar('SELECT DownloadCount FROM FbProjectVersion WHERE ProjectID=2 AND VersionNumber=1') === $versionBefore + 1,
        'Version content increments the version and its project once');
    $fixture->request('api/project_version_content.php?guid=' . $fixture->publicGuid . '&version=999');
    $fixture->request('api/project_content.php?guid=' . $fixture->privateGuid);
    TestRunner::assertTrue($fixture->scalar('SELECT DownloadCount FROM FbProject WHERE ProjectID=2') === $parentBefore + 2,
        'Missing content and unauthorized requests do not count');
    $metadata = $fixture->request('api/project.php?guid=' . $fixture->publicGuid)['body'];
    TestRunner::assertTrue($metadata['DownloadCount'] === $parentBefore + 2 && $metadata['Versions'][0]['DownloadCount'] === $versionBefore + 1,
        'Project metadata exposes parent and version downloads');
}

function testProjectRelevanceIsAppliedBeforePagination(ApiSecurityFixture $fixture): void
{
    $fixture->db->query('UPDATE FbProject SET Visibility=1, DownloadCount=10000 WHERE ProjectID=4');
    $popular = $fixture->request('api/projects.php?searchForName=&limit=1')['body'];
    TestRunner::assertTrue(count($popular) === 1 && $popular[0]['Guid'] === $fixture->foreignGuid && $popular[0]['Relevance'] == 10000,
        'Relevance is applied before project pagination');
    $fixture->db->query('UPDATE FbProject SET Visibility=0, DownloadCount=0 WHERE ProjectID=4');
}

function testExtensionDownloadAccountingAndVisibility(ApiSecurityFixture $fixture): void
{
    $extensionGuid = str_repeat('6', 32);
    $extensionPath = 'api/version_content.php?guid=' . $extensionGuid . '&version=1';
    TestRunner::assertTrue($fixture->request($extensionPath . '&mode=hasContent')['body']['hasContent'] === true
        && $fixture->scalar('SELECT DownloadCount FROM Extension WHERE ExtensionID=1') === 0,
        'Extension existence checks do not increment downloads');
    TestRunner::assertTrue($fixture->request($extensionPath)['status'] === 200
        && $fixture->scalar('SELECT DownloadCount FROM Extension WHERE ExtensionID=1') === 1
        && $fixture->scalar('SELECT DownloadCount FROM ExtensionVersion WHERE VersionID=1') === 1,
        'Extension content increments its version and parent once');
    $fixture->db->query('UPDATE Extension SET Active=0 WHERE ExtensionID=1');
    TestRunner::assertTrue($fixture->request($extensionPath)['status'] === 404
        && $fixture->request($extensionPath . '&mode=hasContent')['body']['hasContent'] === false
        && $fixture->scalar('SELECT DownloadCount FROM Extension WHERE ExtensionID=1') === 1,
        'Unauthorized extension content remains unavailable and uncounted');
    TestRunner::assertTrue($fixture->request($extensionPath, 'GET', $fixture->ownerToken)['status'] === 200
        && $fixture->scalar('SELECT DownloadCount FROM Extension WHERE ExtensionID=1') === 2,
        'The owner can still download an inactive extension');
    $fixture->db->query('UPDATE Extension SET Active=1 WHERE ExtensionID=1');
    $fixture->db->query('UPDATE Extension SET DownloadCount=10000 WHERE ExtensionID=2');
    $popularExtension = $fixture->request('api/extensions.php?searchForName=')['body'];
    TestRunner::assertTrue($popularExtension[0]['Guid'] === str_repeat('7', 32)
        && $popularExtension[0]['DownloadCount'] === 10000
        && $popularExtension[0]['Versions'][0]['DownloadCount'] === 0,
        'Extension discovery sorts by relevance and exposes version download totals');
}

function testFailedDownloadAccountingRollsBack(ApiSecurityFixture $fixture): void
{
    require_once $fixture->root . '/api/helpers/download_statistics.php';
    $totalBefore = $fixture->scalar('SELECT DownloadCount FROM FbProject WHERE ProjectID=2');
    try {
        fb_recordDownload($fixture->db, 'project', 2, 2147483647);
        throw new RuntimeException('Missing download version was accepted');
    } catch (RuntimeException $error) {
        TestRunner::assertTrue($fixture->scalar('SELECT DownloadCount FROM FbProject WHERE ProjectID=2') === $totalBefore,
            'A failed version increment rolls back its parent increment');
    }
}

function testConcurrentDownloadsKeepAllIncrements(ApiSecurityFixture $fixture): void
{
    require_once $fixture->root . '/api/helpers/download_statistics.php';
    $extensionTotal = $fixture->scalar('SELECT DownloadCount FROM Extension WHERE ExtensionID=2');
    $extensionVersionTotal = $fixture->scalar('SELECT DownloadCount FROM ExtensionVersion WHERE VersionID=2');
    $workerCode = 'mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);'
        . '$db = new mysqli("127.0.0.1", "root", "", ' . var_export($fixture->schema, true) . ', ' . $fixture->port . ');'
        . 'require ' . var_export($fixture->root . '/api/helpers/download_statistics.php', true) . ';'
        . 'for ($i=0;$i<25;$i++) fb_recordDownload($db,"extension",2,2);';
    $workers = [];
    try {
        for ($i = 0; $i < 2; $i++) {
            $workers[] = proc_open([PHP_BINARY, '-r', $workerCode], [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                1 => ['file', $fixture->testRoot . '/counter-workers.log', 'a'], 2 => ['file', $fixture->testRoot . '/counter-workers.log', 'a']], $pipes);
        }
        foreach ($workers as $worker) {
            TestRunner::assertTrue(is_resource($worker) && proc_close($worker) === 0, 'Parallel counter worker completes');
        }
    } finally {
        foreach ($workers as $worker) {
            if (is_resource($worker)) { proc_terminate($worker); proc_close($worker); }
        }
    }
    TestRunner::assertTrue($fixture->scalar('SELECT DownloadCount FROM Extension WHERE ExtensionID=2') === $extensionTotal + 50
        && $fixture->scalar('SELECT DownloadCount FROM ExtensionVersion WHERE VersionID=2') === $extensionVersionTotal + 50,
        'Parallel downloads do not lose increments in either total');
}

