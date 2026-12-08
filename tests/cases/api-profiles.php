<?php
declare(strict_types=1);

function testProfilesEnforcePrivacyAndSessionValidation(ApiSecurityFixture $fixture): void
{
    // userinfo keeps the private legacy profile and exposes only an allowlist
    // for ID lookups, whether authenticated or anonymous.
    $profile = $fixture->request('api/userinfo.php?token=' . $fixture->ownerToken);
    TestRunner::assertTrue($profile['status'] === 200 && $profile['body'] === [
        'FirstName' => null, 'LastName' => null, 'UserName' => 'owner',
        'EMail' => 'owner@example.invalid', 'Products' => []
    ], 'Token-only userinfo preserves the exact legacy profile with an empty compatibility Products array');
    $fixture->db->query("UPDATE FbUsers SET FirstName='Private first', LastName='Private last' WHERE UserID=1");
    $publicProfile = ['FirstName' => '', 'LastName' => '', 'UserName' => 'owner', 'EMail' => '', 'Products' => []];
    foreach (['id=1', 'token=' . $fixture->ownerToken . '&id=1', 'token=' . $fixture->otherToken . '&id=1'] as $query) {
        $response = $fixture->request('api/userinfo.php?' . $query);
        TestRunner::assertTrue($response['status'] === 200 && $response['body'] === $publicProfile,
            'ID lookup uses the shared format with only UserName filled and no extra fields: ' . $query);
    }
    TestRunner::assertTrue(array_keys($response['body']) === array_keys($profile['body']),
        'Public and private profiles have identical property names');
    $response = $fixture->request('api/userinfo.php?token=' . $fixture->ownerToken . '&id=2');
    TestRunner::assertTrue($response['status'] === 200 && $response['body'] === array_replace($publicProfile, ['UserName' => 'other']),
        'ID selects the requested user rather than the token owner');
    foreach (['id=999999', 'token=' . $fixture->ownerToken . '&id=999999'] as $query) {
        $response = $fixture->request('api/userinfo.php?' . $query);
        TestRunner::assertTrue($response['status'] === 404 && $response['body'] === ['error' => 'User not found'],
            'Unknown user returns a JSON 404');
    }
    foreach (['abc', '0', '-1', '', '1.5', '1e0', '1 OR 1=1', '999999999999999999999999'] as $id) {
        foreach (['', 'token=' . $fixture->ownerToken . '&'] as $prefix) {
            $response = $fixture->request('api/userinfo.php?' . $prefix . 'id=' . rawurlencode($id));
            TestRunner::assertTrue($response['status'] === 400 && $response['body'] === ['error' => 'Invalid user id'],
                'Invalid ID returns a JSON 400: ' . $id);
        }
    }
    TestRunner::assertTrue($fixture->request('api/userinfo.php?id[]=1')['status'] === 400, 'Array ID is rejected without a server error');
    foreach (['invalid', 'expired-recent', '', '0'] as $token) {
        foreach (['', '&id=1'] as $suffix) {
            $response = $fixture->request('api/userinfo.php?token=' . $token . $suffix);
            TestRunner::assertTrue($response['status'] === 401 && $response['body'] === ['error' => 'Invalid or expired token'],
                'Invalid, empty or expired token returns JSON 401 even for public ID lookups');
        }
    }
    TestRunner::assertTrue($fixture->request('api/userinfo.php?token[]=invalid&id=1')['status'] === 401, 'Array token is rejected without a server error');
    TestRunner::assertTrue($fixture->request('api/userinfo.php?token=invalid&id=abc')['status'] === 401,
        'Token authentication takes precedence over ID validation');
    $response = $fixture->request('api/userinfo.php');
    TestRunner::assertTrue($response['status'] === 400 && $response['body'] === ['error' => 'Token or id is required'],
        'Missing token and ID returns a JSON 400');
    // Simulate a legacy orphaned session; the current FK normally prevents this.
    $fixture->db->query('SET FOREIGN_KEY_CHECKS=0');
    try {
        $fixture->db->query("INSERT INTO Sessions (session_id,user_id,expires_at) VALUES ('missing-user',999999,DATE_ADD(NOW(),INTERVAL 1 DAY))");
    } finally {
        $fixture->db->query('SET FOREIGN_KEY_CHECKS=1');
    }
    $response = $fixture->request('api/userinfo.php?token=missing-user');
    TestRunner::assertTrue($response['status'] === 404 && $response['body'] === ['error' => 'User not found'],
        'Valid session with a missing user returns JSON 404');
    $response = $fixture->request('api/userinfo.php?token=missing-user&id=1');
    TestRunner::assertTrue($response['status'] === 200 && $response['body'] === $publicProfile,
        'Valid session can still resolve a public ID when its own user is missing');
    TestRunner::assertTrue($fixture->request('api/userinfo.php', 'PUT', 'missing-user', ['UserName' => 'owner'])['status'] === 401,
        'PUT still rejects a session whose user is missing');
    $response = $fixture->request('api/userinfo.php', 'PUT', $fixture->ownerToken,
        ['FirstName' => 'Updated', 'LastName' => 'Owner', 'UserName' => 'owner']);
    TestRunner::assertTrue($response['status'] === 200 && $response['body']['FirstName'] === 'Updated'
        && $response['body']['EMail'] === 'owner@example.invalid'
        && $response['body']['Products'] === $profile['body']['Products']
        && !array_key_exists('UserID', $response['body']), 'PUT retains Bearer authentication and private profile format');
    $fixture->db->query("DELETE FROM Sessions WHERE session_id='missing-user'");
    $fixture->db->query('UPDATE FbUsers SET FirstName=NULL, LastName=NULL WHERE UserID=1');
}

