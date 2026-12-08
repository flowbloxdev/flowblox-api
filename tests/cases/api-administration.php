<?php
declare(strict_types=1);

function testAdministrationRequiresSeparateHttpsPermission(ApiSecurityFixture $fixture): void
{
    TestRunner::assertTrue($fixture->request('api/admin/account.php','DELETE',null,['AccountId'=>1])['status'] === 403, 'Missing admin key denied');
    TestRunner::assertTrue($fixture->request('api/admin/account.php','DELETE',$fixture->ownerToken,['AccountId'=>1])['status'] === 403, 'Normal login token is not an admin permission');
    TestRunner::assertTrue($fixture->request('api/admin/account.php?key=' . $fixture->adminKey,'DELETE',null,['AccountId'=>1])['status'] === 403, 'Query-string keys are not accepted');
    TestRunner::assertTrue($fixture->request('api/admin/account.php','POST',$fixture->adminKey,['AccountId'=>1])['status'] === 405, 'Deletion requires DELETE');
    TestRunner::assertTrue($fixture->request('api/admin/account.php','DELETE',$fixture->adminKey,['AccountId'=>'1 OR 1=1'])['status'] === 400, 'Invalid account ID rejected');
    TestRunner::assertTrue($fixture->request('api/admin/cleanup.php','GET',$fixture->adminKey)['status'] === 405, 'Cleanup cannot be triggered with GET');
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM FbUsers WHERE UserID=1') === 1, 'Rejected requests changed no account');
    file_put_contents($fixture->testRoot . '/security.php', "<?php return ['admin_key_sha256' => ''];");
    TestRunner::assertTrue($fixture->request('api/admin/cleanup.php','POST',$fixture->adminKey)['status'] === 503, 'Unconfigured admin key fails closed');
    file_put_contents($fixture->testRoot . '/security.php', '<?php return ' . var_export(['admin_key_sha256' => hash('sha256',$fixture->adminKey)],true) . ';');
    $fixture->startTestServer(false, false);
    TestRunner::assertTrue($fixture->request('api/admin/cleanup.php','POST',$fixture->adminKey)['status'] === 403, 'Administrative key is not accepted over insecure HTTP by default');
    $fixture->startTestServer(false);


}

function testAccountErasureRollsBackAndPreservesOtherOwners(ApiSecurityFixture $fixture): void
{
    // A foreign key deliberately blocks the last deletion to prove rollback of
    // all earlier project/extension/session deletes in the same transaction.
    $fixture->db->query('CREATE TABLE EraseGuard (UserID INT NOT NULL, FOREIGN KEY (UserID) REFERENCES FbUsers(UserID))');
    $fixture->db->query('INSERT INTO EraseGuard VALUES (1)');
    $response = $fixture->request('api/admin/account.php','DELETE',$fixture->adminKey,['AccountId'=>1]);
    TestRunner::assertTrue($response['status'] === 500, 'Deletion failure reported');
    TestRunner::assertTrue(strpos($response['raw'], 'Trace') === false && strpos($response['raw'], 'SQLSTATE') === false, 'Deletion errors do not disclose SQL/debug details');
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM FbProject WHERE CreatedBy=1') === 3
        && $fixture->scalar('SELECT COUNT(*) FROM Extension WHERE CreatedBy=1') === 1
        && $fixture->scalar('SELECT COUNT(*) FROM Sessions WHERE user_id=1') === 1, 'Failed deletion rolls back all earlier changes');
    $fixture->db->query('DROP TABLE EraseGuard');
    $response = $fixture->request('api/admin/account.php','DELETE',$fixture->adminKey,['AccountId'=>1]);
    TestRunner::assertTrue($response['status'] === 200 && $response['body']['deleted'] === true, 'Account deletion succeeds');
    foreach (['SELECT COUNT(*) FROM FbUsers WHERE UserID=1',
              'SELECT COUNT(*) FROM FbProject WHERE CreatedBy=1',
              'SELECT COUNT(*) FROM FbProjectVersion WHERE CreatedBy=1',
              'SELECT COUNT(*) FROM Extension WHERE CreatedBy=1',
              'SELECT COUNT(*) FROM ExtensionVersion WHERE ExtensionID=1',
              'SELECT COUNT(*) FROM Sessions WHERE user_id=1'] as $sql) {
        TestRunner::assertTrue($fixture->scalar($sql) === 0, 'All account-owned data removed: ' . $sql);
    }
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM ExtensionVersionDependency') === 1, 'Incoming/outgoing dependency references removed; unrelated link preserved');
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM FbUsers WHERE UserID=2') === 1
        && $fixture->scalar('SELECT COUNT(*) FROM FbProject WHERE CreatedBy=2') === 1
        && $fixture->scalar('SELECT COUNT(*) FROM ExtensionVersion WHERE ExtensionID=2') === 1, 'Other account and its content remain');
    TestRunner::assertTrue($fixture->request('api/admin/account.php','DELETE',$fixture->adminKey,['AccountId'=>1])['status'] === 404, 'Repeated deletion is safe');

}

function testRetentionHonorsLocksAndDailyGate(ApiSecurityFixture $fixture): void
{
    $contender = new mysqli('127.0.0.1','root','',$fixture->schema,$fixture->port);
    $lockName = 'flowblox_cleanup_' . sha1($fixture->schema);
    $contender->query("SELECT GET_LOCK('" . $lockName . "',0)");
    $busy = $fixture->request('api/admin/cleanup.php','POST',$fixture->adminKey);
    TestRunner::assertTrue($busy['body']['ran'] === false && $busy['body']['reason'] === 'already_running', 'Concurrent maintenance is excluded by shared DB lock');
    $contender->query("SELECT RELEASE_LOCK('" . $lockName . "')");
    $contender->close();
    $response = $fixture->request('api/admin/cleanup.php','POST',$fixture->adminKey);
    TestRunner::assertTrue($response['status'] === 200 && $response['body']['ran'] && $response['body']['complete'], 'Maintenance succeeds');
    $apiLogs = glob($fixture->testRoot . '/api-logs/*.txt');
    TestRunner::assertTrue(count($apiLogs) === 1 && strpos(file_get_contents($apiLogs[0]), 'captchas') !== false
        && strpos(file_get_contents($apiLogs[0]), 'sessions') !== false, 'API daily text log records cleanup counts');
    $beforeSkippedLog = file_get_contents($apiLogs[0]);
    $ping = $fixture->request('api/execute_jobs.php');
    TestRunner::assertTrue($ping['status'] === 200 && $ping['body'] === ['status'=>'ok'], 'Public API job hook returns only 200 acknowledgement');
    TestRunner::assertTrue(file_get_contents($apiLogs[0]) === $beforeSkippedLog, 'Public hook respects the same 24-hour gate');

    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM Sessions WHERE session_id='expired-old'") === 0
        && $fixture->scalar("SELECT COUNT(*) FROM Sessions WHERE session_id='expired-recent'") === 1, 'Sessions kept seven days after expiry, active/recent retained');
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM Captchas WHERE captcha_id='old'") === 0
        && $fixture->scalar("SELECT COUNT(*) FROM Captchas WHERE captcha_id IN ('recent','active')") === 2, 'CAPTCHA retention boundary respected');
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM FbUsers WHERE UserID=3') === 0
        && $fixture->scalar('SELECT COUNT(*) FROM FbProject WHERE CreatedBy=3') === 0, 'Unconfirmed account and its content removed after 30 days');
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM FbUsers WHERE UserID IN (4,5)') === 2, 'Recent unconfirmed and old confirmed accounts retained');
    TestRunner::assertTrue(!is_file($fixture->oldRateFile) && is_file($fixture->testRoot . '/rate/do-not-delete.txt'), 'Only stale rate-limit state removed');
    $second = $fixture->request('api/admin/cleanup.php','POST',$fixture->adminKey);
    TestRunner::assertTrue($second['body']['ran'] === false && $second['body']['reason'] === 'not_due', 'No second cleanup within 24 hours');
    TestRunner::assertTrue(fb_eraseAccount($fixture->db,5,true) === null && $fixture->scalar('SELECT COUNT(*) FROM FbUsers WHERE UserID=5') === 1, 'Stale-unconfirmed recheck prevents erasing confirmed accounts');

}

function testOrdinaryRequestsTriggerOnlyDueMaintenance(ApiSecurityFixture $fixture): void
{
    $fixture->db->query("UPDATE FbMaintenanceState SET LastSuccessAt=DATE_SUB(NOW(),INTERVAL 25 HOUR),LastAttemptAt=DATE_SUB(NOW(),INTERVAL 25 HOUR)");
    $fixture->db->query("INSERT INTO Captchas VALUES ('automatic-old','abc',DATE_SUB(NOW(),INTERVAL 9 DAY))");
    $fixture->startTestServer(true);
    TestRunner::assertTrue($fixture->request('api/project_version.php?guid=' . $fixture->foreignGuid,'GET',$fixture->otherToken)['status'] === 200, 'Normal API request still succeeds with daily maintenance');
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM Captchas WHERE captcha_id='automatic-old'") === 0, 'Normal API call triggers due maintenance');
    $fixture->db->query("INSERT INTO Captchas VALUES ('next-run-only','abc',DATE_SUB(NOW(),INTERVAL 9 DAY))");
    $fixture->request('api/project_version.php?guid=' . $fixture->foreignGuid,'GET',$fixture->otherToken);
    TestRunner::assertTrue($fixture->scalar("SELECT COUNT(*) FROM Captchas WHERE captcha_id='next-run-only'") === 1, 'Further API calls do not rerun cleanup before 24 hours');
}

