<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['error' => 'Method Not Allowed']));
}

$data = fb_readJsonBody();

if (!$data) {
    http_response_code(400); // Bad Request
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

// Extrahiere Benutzername oder E-Mail und Passwort
$usernameOrEmail = $data['Username'] ?? '';
$password = $data['Password'] ?? '';

// Überprüfe Benutzername oder E-Mail und das Passwort gegen die Datenbank
try {
    // Prepare-Statement mit ? Platzhaltern für mysqli
    $stmt = $conn->prepare("SELECT UserID, Password FROM FbUsers WHERE (UserName = ? OR EMail = ?) AND Status = 'Confirmed'");
    
    // Binden der Parameter: s steht für "string"
    $stmt->bind_param('ss', $usernameOrEmail, $usernameOrEmail);
    
    // Ausführen der vorbereiteten Anweisung
    $stmt->execute();
    
    // Ergebnis abrufen
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();

    if ($user && password_verify($password, $user['Password'])) {
        // Passwort ist korrekt
        $token = bin2hex(random_bytes(32)); // Generiere einen sicheren Token
        $expires_at = date('Y-m-d H:i:s', strtotime('+1 day')); // Gültigkeit des Tokens für 1 Tag

        // Session in der Datenbank speichern
        $stmt = $conn->prepare("INSERT INTO Sessions (session_id, user_id, expires_at) VALUES (?, ?, ?)");
        $stmt->bind_param('sis', $token, $user['UserID'], $expires_at);
        $stmt->execute();

        echo json_encode(['token' => $token]);
    } else {
        // Ungültige Anmeldeinformationen
        http_response_code(401); // Unauthorized
        echo json_encode(['error' => 'Invalid credentials']);
    }
} catch (mysqli_sql_exception $e) {
    http_response_code(500); // Internal Server Error
    error_log('FlowBlox API operation failed: ' . $e->getMessage());
    echo json_encode(['error' => 'Internal server error']);
}
?>
