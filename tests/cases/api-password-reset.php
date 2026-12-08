<?php
declare(strict_types=1);

function testPasswordResetLocksAfterFiveFailures(ApiSecurityFixture $fixture): void
{
    // Reset tokens expire, lock after five failures, are single-use, and revoke prior sessions.
    $fixture->db->query("INSERT INTO FbUsers (UserID,UserName,EMail,Password,Status,CreatedAt,UpdatedAt)
        VALUES (6,'reset-test','reset@example.invalid','untouched','Confirmed',NOW(),NOW())");
    $fixture->db->query("UPDATE FbUsers SET PasswordResetCode=SHA2('123456',256), PasswordResetExpiresAt=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE UserID=6");
    for ($i=0;$i<5;$i++) TestRunner::assertTrue($fixture->request('api/changePassword.php','POST',null,
        ['EmailOrUsername'=>'reset-test','ResetCode'=>'000000','NewPassword'=>'new-test-password'])['status']===400,'Wrong reset code rejected');
    TestRunner::assertTrue($fixture->request('api/changePassword.php','POST',null,['EmailOrUsername'=>'reset-test','ResetCode'=>'123456','NewPassword'=>'new-test-password'])['status']===400,
        'Correct code cannot bypass exhausted attempt budget');
    TestRunner::assertTrue($fixture->db->query('SELECT Password FROM FbUsers WHERE UserID=6')->fetch_row()[0]==='untouched', 'Failed guesses cannot change password');
}

function testPasswordResetRejectsExpiredCodes(ApiSecurityFixture $fixture): void
{
    // Reset tokens expire, lock after five failures, are single-use, and revoke prior sessions.
    $fixture->db->query("INSERT INTO FbUsers (UserID,UserName,EMail,Password,Status,CreatedAt,UpdatedAt)
        VALUES (6,'reset-test','reset@example.invalid','untouched','Confirmed',NOW(),NOW())");
    $fixture->db->query("UPDATE FbUsers SET PasswordResetCode=SHA2('123456',256), PasswordResetExpiresAt=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE UserID=6");
    $fixture->db->query("UPDATE FbUsers SET PasswordResetAttempts=0, PasswordResetExpiresAt=DATE_SUB(NOW(),INTERVAL 1 MINUTE) WHERE UserID=6");
    TestRunner::assertTrue($fixture->request('api/changePassword.php','POST',null,['EmailOrUsername'=>'reset-test','ResetCode'=>'123456','NewPassword'=>'new-test-password'])['status']===400,
        'Expired reset code rejected');
}

function testPasswordResetIsSingleUseAndRevokesSessions(ApiSecurityFixture $fixture): void
{
    // Reset tokens expire, lock after five failures, are single-use, and revoke prior sessions.
    $fixture->db->query("INSERT INTO FbUsers (UserID,UserName,EMail,Password,Status,CreatedAt,UpdatedAt)
        VALUES (6,'reset-test','reset@example.invalid','untouched','Confirmed',NOW(),NOW())");
    $fixture->db->query("UPDATE FbUsers SET PasswordResetCode=SHA2('123456',256), PasswordResetExpiresAt=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE UserID=6");
    $fixture->db->query("INSERT INTO Sessions (session_id,user_id,expires_at) VALUES ('reset-session',6,DATE_ADD(NOW(),INTERVAL 1 DAY))");
    TestRunner::assertTrue($fixture->request('api/changePassword.php','POST',null,['EmailOrUsername'=>'reset-test','ResetCode'=>'123456','NewPassword'=>'new-test-password'])['status']===200,
        'Fresh reset code updates its account');
    TestRunner::assertTrue(password_verify('new-test-password',$fixture->db->query('SELECT Password FROM FbUsers WHERE UserID=6')->fetch_row()[0]), 'Reset stores the new password securely');
    TestRunner::assertTrue($fixture->scalar('SELECT COUNT(*) FROM Sessions WHERE user_id=6')===0, 'Password reset revokes existing sessions');
    TestRunner::assertTrue($fixture->request('api/changePassword.php','POST',null,['EmailOrUsername'=>'reset-test','ResetCode'=>'123456','NewPassword'=>'different-password'])['status']===400,
        'Reset code cannot be replayed');
    $fixture->db->query('DELETE FROM FbUsers WHERE UserID=6');
    @unlink($fixture->testRoot . '/rate/' . hash('sha256','ip:127.0.0.1') . '.json');

}

