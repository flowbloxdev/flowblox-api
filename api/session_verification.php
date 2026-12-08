<?php
require_once 'db_connect.php';

header('Content-Type: application/json');

function requireLogin() {
    global $conn;

    // Prüfen, ob der Authorization-Header gesetzt ist
    if (!isset($_SERVER['HTTP_AUTHORIZATION'])) {
        http_response_code(401); // Unauthorized
        echo json_encode(['error' => 'No session token provided']);
        exit;
    }

    // Extrahiere den Bearer-Token aus dem Authorization-Header
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
    if (preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        $token = $matches[1];
    } else {
        http_response_code(401); // Unauthorized
        echo json_encode(['error' => 'Invalid session token format']);
        exit;
    }

    // Überprüfen, ob das Token gültig ist und eine Sitzung in der Datenbank existiert
    $stmt = $conn->prepare("SELECT s.user_id FROM Sessions s JOIN FbUsers u ON u.UserID=s.user_id WHERE s.session_id = ? AND s.expires_at > NOW() AND u.Status='Confirmed'");
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $result = $stmt->get_result();
    $session = $result->fetch_assoc();

    if (!$session) {
        http_response_code(401); // Unauthorized
        echo json_encode(['error' => 'Invalid or expired session token']);
        exit;
    }

    // Gültige Sitzung gefunden, fortfahren...
    return $session['user_id'];
}

function getLoggedInUserId(bool $mandatory = true)
{
    global $conn;

    // Authorization header missing
    if (!isset($_SERVER['HTTP_AUTHORIZATION'])) {
        if ($mandatory) {
            http_response_code(401);
            echo json_encode(['error' => 'No session token provided']);
            exit;
        }
        return null;
    }

    // Extract bearer token
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
    if (!preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        if ($mandatory) {
            http_response_code(401);
            echo json_encode(['error' => 'Invalid session token format']);
            exit;
        }
        return null;
    }

    $token = $matches[1];

    // Validate session token
    $stmt = $conn->prepare("
        SELECT s.user_id
        FROM Sessions s JOIN FbUsers u ON u.UserID=s.user_id
        WHERE s.session_id = ? AND s.expires_at > NOW() AND u.Status='Confirmed'
    ");
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $result = $stmt->get_result();
    $session = $result->fetch_assoc();

    if (!$session) {
        if ($mandatory) {
            http_response_code(401);
            echo json_encode(['error' => 'Invalid or expired session token']);
            exit;
        }
        return null;
    }

    return (int)$session['user_id'];
}

?>
