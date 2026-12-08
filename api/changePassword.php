<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['error' => 'Method Not Allowed']));
}
$data = fb_readJsonBody();
$identity = $data['EmailOrUsername'] ?? '';
$code = $data['ResetCode'] ?? '';
$password = $data['NewPassword'] ?? '';
if (!is_string($identity) || !is_string($code) || !is_string($password)
    || $identity === '' || $code === '' || $password === '') {
    http_response_code(400);
    exit(json_encode(['error' => 'Missing or invalid required fields']));
}
$conn->begin_transaction();
try {
    $stmt = $conn->prepare("SELECT UserID, PasswordResetCode, PasswordResetAttempts,
        PasswordResetExpiresAt > NOW() AS CurrentCode FROM FbUsers
        WHERE UserName=? OR EMail=? LIMIT 1 FOR UPDATE");
    $stmt->bind_param('ss', $identity, $identity);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $valid = $user && (int)$user['CurrentCode'] === 1 && (int)$user['PasswordResetAttempts'] < 5
        && is_string($user['PasswordResetCode']) && $user['PasswordResetCode'] !== '';
    if (!$valid || !hash_equals($user['PasswordResetCode'], hash('sha256', $code))) {
        if ($valid) {
            $attempt = $conn->prepare('UPDATE FbUsers SET PasswordResetAttempts=PasswordResetAttempts+1 WHERE UserID=?');
            $attempt->bind_param('i', $user['UserID']);
            $attempt->execute();
        }
        $conn->commit();
        http_response_code(400);
        exit(json_encode(['error' => 'Invalid or expired reset code']));
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $update = $conn->prepare('UPDATE FbUsers SET Password=?, PasswordResetCode=NULL,
        PasswordResetExpiresAt=NULL, PasswordResetAttempts=0 WHERE UserID=?');
    $update->bind_param('si', $hash, $user['UserID']);
    $update->execute();
    $sessions = $conn->prepare('DELETE FROM Sessions WHERE user_id=?');
    $sessions->bind_param('i', $user['UserID']);
    $sessions->execute();
    $conn->commit();
    echo json_encode(['message' => 'Password updated successfully']);
} catch (Throwable $error) {
    $conn->rollback();
    error_log('FlowBlox password reset failed.');
    http_response_code(500);
    echo json_encode(['error' => 'Password could not be updated']);
}
