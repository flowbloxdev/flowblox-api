<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'session_verification.php';
require_once 'api_helper.php';
require_once 'helpers/extension_search_helper.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
	
	case 'GET':
		$params = [];

		if (!empty($_GET['name'])) {
			$params['name'] = $_GET['name'];
		}

		if (!empty($_GET['guid'])) {
			$params['guid'] = $_GET['guid'];
		}

		if (empty($params)) {
			http_response_code(400);
			echo json_encode(['error' => 'Either name or GUID is required']);
			exit;
		}

		$extensions = searchExtensions($conn, $params);

		if (isset($extensions['error'])) {
			http_response_code(404);
			echo json_encode(['error' => $extensions['error']]);
		} else {
			if (!empty($extensions)) {
				echo json_encode($extensions[0]);
			} else {
				http_response_code(404);
				echo json_encode(['error' => 'Extension not found']);
			}
		}
		break;

    case 'POST':
        requireLogin();
        
        // Benutzer-ID abrufen
        $userId = getLoggedInUserId();
        
        // Anlegen einer neuen Extension
        $data = fb_readJsonBody();
        $name = $data['Name'] ?? '';
        $description = $data['Description'] ?? '';

        if (empty($name)) {
            http_response_code(400);
            echo json_encode(['error' => 'Name is required']);
            exit;
        }
        
        if (empty($description)) {
            http_response_code(400);
            echo json_encode(['error' => 'Description is required']);
            exit;
        }

        // Überprüfen, ob der Name bereits existiert
        $stmt = $conn->prepare("SELECT ExtensionID FROM Extension WHERE Name = ?");
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $existingExtension = $stmt->get_result()->fetch_assoc();

        if ($existingExtension) {
            http_response_code(409);
            echo json_encode(['error' => 'Extension name already exists']);
            exit;
        }

        // Neue Extension anlegen
        $guid = bin2hex(random_bytes(16)); // GUID generieren
        $createdAt = date('Y-m-d H:i:s');

        $stmt = $conn->prepare("INSERT INTO Extension (Guid, Name, Description, CreatedBy, CreatedAt, UpdatedAt) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('ssssss', $guid, $name, $description, $userId, $createdAt, $createdAt);

        if (!$stmt->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to create extension']);
            exit;
        }

        echo json_encode(['extensionGuid' => $guid]);
        break;

    case 'PUT':
        requireLogin();
        
        // Daten vom Client abrufen
        $data = fb_readJsonBody();
        $extensionGuid = $data['ExtensionGuid'] ?? '';
        $description = $data['Description'] ?? '';
        $active = $data['Active'] ?? null; // Kann true, false oder null sein

        if (empty($extensionGuid)) {
            http_response_code(400);
            echo json_encode(['error' => 'Extension GUID is required']);
            exit;
        }

        if ($description === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Description is required']);
            exit;
        }

        $formattedGuid = convertGuid($extensionGuid);
        $userId = getLoggedInUserId();

        // Prüfen, ob der Benutzer die Berechtigung hat, die Extension zu aktualisieren
        $stmt = $conn->prepare("SELECT ExtensionID FROM Extension WHERE Guid = ? AND CreatedBy = ?");
        $stmt->bind_param('si', $formattedGuid, $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $extension = $result->fetch_assoc();

        if (!$extension) {
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized or extension not found']);
            exit;
        }

        // Extension aktualisieren
        $updatedAt = date('Y-m-d H:i:s');
        $stmt = $conn->prepare("UPDATE Extension SET Description = ?, Active = ?, UpdatedAt = ? WHERE ExtensionID = ?");
        $stmt->bind_param('sisi', $description, $active, $updatedAt, $extension['ExtensionID']);
		
        if (!$stmt->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to update extension']);
            exit;
        }

        echo json_encode(['success' => true]);
        break;

    case 'DELETE':
		requireLogin();
		$data = fb_readJsonBody();
		$extensionGuid = $data['ExtensionGuid'] ?? '';

		if (empty($extensionGuid)) {
			http_response_code(400);
			echo json_encode(['error' => 'Extension GUID is required']);
			exit;
		}

		$formattedGuid = convertGuid($extensionGuid);
		$userId = getLoggedInUserId();

		// Beginne eine Transaktion
		$conn->begin_transaction();

		try {
			// Überprüfe, ob der Benutzer die Berechtigung hat, die Extension zu löschen
			$stmt = $conn->prepare("SELECT ExtensionID FROM Extension WHERE Guid = ? AND CreatedBy = ?");
			$stmt->bind_param('si', $formattedGuid, $userId);
			$stmt->execute();
			$result = $stmt->get_result();
			$extension = $result->fetch_assoc();

			if (!$extension) {
				$conn->rollback();
				http_response_code(403);
				echo json_encode(['error' => 'Unauthorized or extension not found']);
				exit;
			}

			$extensionID = $extension['ExtensionID'];

			// Sicherheitsüberprüfung: Überprüfen, ob es veröffentlichte Versionen gibt
			$stmt = $conn->prepare("SELECT COUNT(*) AS ReleasedCount FROM ExtensionVersion WHERE ExtensionID = ? AND Released = 1");
			$stmt->bind_param('i', $extensionID);
			$stmt->execute();
			$result = $stmt->get_result();
			$releasedVersion = $result->fetch_assoc();

			if ($releasedVersion['ReleasedCount'] > 0) {
				$conn->rollback();
				http_response_code(400);
				echo json_encode(['error' => 'Cannot delete extension with released versions']);
				exit;
			}

			// Lösche die ExtensionVersionDependencies
			$stmt = $conn->prepare("DELETE FROM ExtensionVersionDependency WHERE ExtensionVersionID IN (SELECT VersionID FROM ExtensionVersion WHERE ExtensionID = ?)");
			$stmt->bind_param('i', $extensionID);
			if (!$stmt->execute()) {
				$conn->rollback();
				http_response_code(500);
				echo json_encode(['error' => 'Failed to delete extension version dependencies']);
				exit;
			}

			// Lösche die ExtensionVersions
			$stmt = $conn->prepare("DELETE FROM ExtensionVersion WHERE ExtensionID = ?");
			$stmt->bind_param('i', $extensionID);
			if (!$stmt->execute()) {
				$conn->rollback();
				http_response_code(500);
				echo json_encode(['error' => 'Failed to delete extension versions']);
				exit;
			}

			// Lösche die Extension
			$stmt = $conn->prepare("DELETE FROM Extension WHERE ExtensionID = ?");
			$stmt->bind_param('i', $extensionID);
			if (!$stmt->execute()) {
				$conn->rollback();
				http_response_code(500);
				echo json_encode(['error' => 'Failed to delete extension']);
				exit;
			}

			// Commit der Transaktion
			$conn->commit();
			echo json_encode(['success' => true]);

		} catch (Exception $e) {
			$conn->rollback();
			http_response_code(500);
			error_log('FlowBlox API operation failed: ' . $e->getMessage());
    echo json_encode(['error' => 'Internal server error']);
		}    
		break;
        
    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method Not Allowed']);
        break;
}

$conn->close();
?>
