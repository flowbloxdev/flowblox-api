<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';

/**
 * Reads Bearer token from Authorization header.
 */
function get_bearer_token(): string
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

    if (!$auth) {
        // Some servers expose it differently
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        if (!empty($headers['Authorization'])) {
            $auth = $headers['Authorization'];
        } elseif (!empty($headers['authorization'])) {
            $auth = $headers['authorization'];
        }
    }

    if (preg_match('/Bearer\s+(.*)$/i', $auth, $m)) {
        return trim($m[1]);
    }

    return '';
}

/**
 * Loads user by session token. Null means an invalid session; a null UserID
 * means the session is valid but its user no longer exists.
 */
function load_user_by_token(mysqli $conn, string $token): ?array
{
    $stmt = $conn->prepare(
        "SELECT u.UserID, u.FirstName, u.LastName, u.UserName, u.EMail
         FROM Sessions s
         LEFT JOIN FbUsers u ON s.user_id = u.UserID
         WHERE s.session_id = ? AND s.expires_at > NOW()"
    );
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    return $user ?: null;
}

/**
 * Outputs the shared profile format, leaving private fields empty for ID lookups.
 */
function output_user_payload(mysqli $conn, array $user, bool $publicProfile = false): void
{
    $payload = [
        'FirstName' => $publicProfile ? '' : $user['FirstName'],
        'LastName' => $publicProfile ? '' : $user['LastName'],
        'UserName' => $user['UserName'],
        'EMail' => $publicProfile ? '' : $user['EMail'],
        'Products' => [], // Retained for client compatibility; no product/licensing subsystem.
    ];

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {

    $hasId = array_key_exists('id', $_GET);
    $hasToken = array_key_exists('token', $_GET);
    if (!$hasId && !$hasToken) {
        http_response_code(400);
        echo json_encode(['error' => 'Token or id is required']);
        exit;
    }

    // A supplied token must be valid, including on public ID lookups.
    if ($hasToken) {
        $token = $_GET['token'];
        $user = is_string($token) && $token !== '' ? load_user_by_token($conn, $token) : null;
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'Invalid or expired token']);
            exit;
        }
    }

    if ($hasId) {
        $id = $_GET['id'];
        $userId = is_string($id) && preg_match('/^[0-9]+$/D', $id)
            ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($userId === false) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid user id']);
            exit;
        }

        // Select and expose only public fields, never the private profile.
        $stmt = $conn->prepare('SELECT UserName FROM FbUsers WHERE UserID = ? LIMIT 1');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $publicUser = $stmt->get_result()->fetch_assoc();
        if (!$publicUser) {
            http_response_code(404);
            echo json_encode(['error' => 'User not found']);
            exit;
        }

        output_user_payload($conn, $publicUser, true);
        exit;
    }

    if ($user['UserID'] === null) {
        http_response_code(404);
        echo json_encode(['error' => 'User not found']);
        exit;
    }

    output_user_payload($conn, $user);
    exit;
}

if ($method === 'PUT') {

    // Token via Authorization: Bearer <token>
    $token = get_bearer_token();
    if (!$token) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $user = load_user_by_token($conn, $token);
    if (!$user || $user['UserID'] === null) {
        http_response_code(401);
        echo json_encode(['error' => 'Invalid or expired token']);
        exit;
    }

    $raw = file_get_contents('php://input');
    $payload = json_decode($raw, true);

    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON payload']);
        exit;
    }

    $firstName = isset($payload['FirstName']) ? trim((string)$payload['FirstName']) : null;
    $lastName  = isset($payload['LastName'])  ? trim((string)$payload['LastName'])  : null;
    $userName  = isset($payload['UserName'])  ? trim((string)$payload['UserName'])  : null;

    // Minimal validation
    if ($userName === null || $userName === '') {
        http_response_code(400);
        echo json_encode(['error' => 'UserName is required']);
        exit;
    }

    // Username uniqueness check (recommended)
    $userId = (int)$user['UserID'];
    $checkStmt = $conn->prepare("SELECT UserID FROM FbUsers WHERE UserName = ? AND UserID <> ? LIMIT 1");
    $checkStmt->bind_param('si', $userName, $userId);
    $checkStmt->execute();
    $checkRes = $checkStmt->get_result();
    if ($checkRes && $checkRes->fetch_assoc()) {
        http_response_code(409);
        echo json_encode(['error' => 'UserName is already taken']);
        exit;
    }

    // Update
    $upd = $conn->prepare("UPDATE FbUsers SET FirstName = ?, LastName = ?, UserName = ? WHERE UserID = ?");
    $upd->bind_param('sssi', $firstName, $lastName, $userName, $userId);
    $upd->execute();

    // Reload updated user and return same shape as GET
    $reloadStmt = $conn->prepare("SELECT UserID, FirstName, LastName, UserName, u.EMail FROM FbUsers u WHERE u.UserID = ? LIMIT 1");
    $reloadStmt->bind_param('i', $userId);
    $reloadStmt->execute();
    $reloadRes = $reloadStmt->get_result();
    $updatedUser = $reloadRes->fetch_assoc();

    if (!$updatedUser) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to reload updated user']);
        exit;
    }

    output_user_payload($conn, $updatedUser);
    exit;
}

// Method not allowed
http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
