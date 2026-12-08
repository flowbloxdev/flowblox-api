<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'session_verification.php';
require_once 'api_helper.php';
require_once 'helpers/virus_scan_helper.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'POST':
        // Überprüfen, ob der Benutzer eingeloggt ist
        requireLogin();

        // Benutzer-ID abrufen
        $userId = getLoggedInUserId();

        // JSON-Daten lesen
        $data = fb_readJsonBody();
        $extensionGuid = $data['ExtensionGuid'] ?? '';
        $version = $data['Version'] ?? '';
        $runtimeVersion = $data['RuntimeVersion'] ?? '';
        $changes = $data['Changes'] ?? '';
        $content = $data['Content'] ?? null;

        if (empty($extensionGuid) || empty($version)) {
            http_response_code(400);
            echo json_encode(['error' => 'Extension GUID and Version are required']);
            exit;
        }

        // GUID formatieren
        $formattedGuid = convertGuid($extensionGuid);

        // Überprüfen, ob die Erweiterung existiert und ob der Benutzer der Ersteller ist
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
		
		// Überprüfung, ob die Version bereits existiert
        $stmt = $conn->prepare("SELECT 1 FROM ExtensionVersion WHERE ExtensionID = ? AND Version = ? LIMIT 1");
        $stmt->bind_param('is', $extension['ExtensionID'], $version);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();

        if ($existing) {
            http_response_code(409);
            echo json_encode(['error' => 'Version already exists for this extension']);
            exit;
        }

        // Version erstellen
        $createdAt = date('Y-m-d H:i:s');
        $decodedContent = null;
        if ($content !== null && $content !== '') {
            $decodedContent = base64_decode($content, true);
            if ($decodedContent === false) {
                http_response_code(400);
                echo json_encode(['error' => 'Content is not valid base64']);
                exit;
            }

            fb_validateAndScanZipOrFail($decodedContent, 'extension.zip');
        }

        $stmt = $conn->prepare("INSERT INTO ExtensionVersion (ExtensionID, Version, RuntimeVersion, Changes, Content, CreatedAt) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('isssss', $extension['ExtensionID'], $version, $runtimeVersion, $changes, $decodedContent, $createdAt);

        if (!$stmt->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to create version']);
            exit;
        }

        echo json_encode(['success' => true]);
        break;

    case 'PUT':
        // Überprüfen, ob der Benutzer eingeloggt ist
        requireLogin();

        // Benutzer-ID abrufen
        $userId = getLoggedInUserId();

        // JSON-Daten lesen
        $data = fb_readJsonBody();
        $extensionGuid = $data['ExtensionGuid'] ?? '';
        $version = $data['Version'] ?? '';
        $changes = $data['Changes'] ?? '';
        $content = $data['Content'] ?? null;
        $runtimeVersion = $data['RuntimeVersion'] ?? '';
        $released = $data['Released'] ?? false;
        $active = $data['Active'] ?? true;
		$backwardsCompatible = $data['BackwardsCompatible'] ?? true;
        $dependencies = $data['Dependencies'] ?? []; // Neu: Dependencies aus den JSON-Daten extrahieren

        if (empty($extensionGuid) || empty($version)) {
            http_response_code(400);
            echo json_encode(['error' => 'Extension GUID and Version are required']);
            exit;
        }

        // GUID formatieren
        $formattedGuid = convertGuid($extensionGuid);

        // Überprüfen, ob die Erweiterung existiert und ob der Benutzer der Ersteller ist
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

        $extensionId = $extension['ExtensionID'];

        // Überprüfen, ob die Version existiert
        $stmt = $conn->prepare("SELECT VersionID, Released, Content FROM ExtensionVersion WHERE ExtensionID = ? AND Version = ?");
        $stmt->bind_param('is', $extensionId, $version);
        $stmt->execute();
        $result = $stmt->get_result();
        $existingVersion = $result->fetch_assoc();

        if (!$existingVersion) {
            http_response_code(404);
            echo json_encode(['error' => 'Version not found']);
            exit;
        }

        if ($released && is_null($existingVersion['Content']) && is_null($content)) {
            http_response_code(500);
            echo json_encode(['error' => 'Cannot release a version without content.']);
            exit;
        }
		
		if ($existingVersion['Released'] && !is_null($existingVersion['Content']) && !is_null($content)) {
            http_response_code(500);
            echo json_encode(['error' => 'Cannot change the contents of a published version.']);
            exit;
        }

        // Transaktion starten
		$conn->begin_transaction();

		try {
			// Metadaten aktualisieren (ohne Content)
			$stmt = $conn->prepare("UPDATE ExtensionVersion SET Changes = ?, RuntimeVersion = ?, Active = ?, IsBackwardCompatible = ? WHERE ExtensionID = ? AND Version = ?");
			$stmt->bind_param('ssiiis', $changes, $runtimeVersion, $active, $backwardsCompatible, $extensionId, $version);

			if (!$stmt->execute()) {
				throw new Exception('Failed to update version metadata');
			}
			
			// Freigabestatus aktualisieren (ohne Content)
			if ($released && !$existingVersion['Released']) {
				
				$releaseDate = $released ? date('Y-m-d H:i:s') : null;
				
				$stmt = $conn->prepare("UPDATE ExtensionVersion SET Released = ?, ReleaseDate = ? WHERE ExtensionID = ? AND Version = ?");
				$stmt->bind_param('isis', $released, $releaseDate, $extensionId, $version);
				
				if (!$stmt->execute()) {
					throw new Exception('Failed to update released status');
				}
			}
			
			// Nur Content aktualisieren, wenn er übergeben wurde
			if ($content !== null) {
				// Base64-kodierten Content in einen String mit binären Daten umwandeln
				$decodedContent = base64_decode($content, true);
                if ($decodedContent === false) {
                    throw new Exception('Content is not valid base64');
                }

                fb_validateAndScanZipOrFail($decodedContent, 'extension.zip');
				$uploadDate = date('Y-m-d H:i:s');

				// SQL-Anweisung vorbereiten
				$null = null;
				$stmt = $conn->prepare("UPDATE ExtensionVersion SET Content = ?, UploadDate = ? WHERE ExtensionID = ? AND Version = ?");
				$stmt->bind_param('bsis', $null, $uploadDate, $extensionId, $version);

				$chunkSize = 65536; // 64 KB
				$offset = 0;
				$totalLength = strlen($decodedContent);

				while ($offset < $totalLength) {
					$stmt->send_long_data(0, substr($decodedContent, $offset, $chunkSize)); // Senden Sie Teile des binären Strings
					$offset += $chunkSize;
				}
				
				if (!$stmt->execute()) {
					throw new Exception('Failed to update content');
				}
			}

			// Zuerst alle bestehenden Abhängigkeiten löschen
			$stmt = $conn->prepare("DELETE FROM ExtensionVersionDependency WHERE ExtensionVersionID = ?");
			$stmt->bind_param('i', $existingVersion['VersionID']);
			if (!$stmt->execute()) {
				throw new Exception('Failed to delete old dependencies');
			}

			// Neue Abhängigkeiten einfügen
			foreach ($dependencies as $dependency) {
				$depExtensionGuid = convertGuid($dependency['ExtensionGuid']);
				$depVersion = $dependency['Version'];

				// Hole die ExtensionID der Abhängigkeit
				$stmt = $conn->prepare("SELECT ExtensionID FROM Extension WHERE Guid = ?");
				$stmt->bind_param('s', $depExtensionGuid);
				$stmt->execute();
				$depResult = $stmt->get_result();
				$depExtension = $depResult->fetch_assoc();

				if (!$depExtension) {
					throw new Exception('Dependency extension not found');
				}

				$depExtensionId = $depExtension['ExtensionID'];

				// Abhängigkeit einfügen
				$stmt = $conn->prepare("INSERT INTO ExtensionVersionDependency (ExtensionVersionID, DependentExtensionID, DependentVersion) VALUES (?, ?, ?)");
				$stmt->bind_param('iis', $existingVersion['VersionID'], $depExtensionId, $depVersion);
				if (!$stmt->execute()) {
					throw new Exception('Failed to insert dependency');
				}
			}

			// Transaktion abschließen
			$conn->commit();
			echo json_encode(['success' => true]);
		} catch (Exception $e) {
			$conn->rollback();
			http_response_code(500);
			error_log('FlowBlox API operation failed: ' . $e->getMessage());
    echo json_encode(['error' => 'Internal server error']);
		}

        break;

    case 'DELETE':
		requireLogin();
		$data = fb_readJsonBody();
		$extensionGuid = $data['ExtensionGuid'] ?? '';
		$versionNumber = $data['VersionNumber'] ?? '';

		if (empty($extensionGuid) || empty($versionNumber)) {
			http_response_code(400);
			echo json_encode(['error' => 'Extension GUID and Version Number are required']);
			exit;
		}

		$formattedGuid = convertGuid($extensionGuid);
		$userId = getLoggedInUserId();

		// Beginne eine Transaktion
		$conn->begin_transaction();

		try {
			// Überprüfe, ob der Benutzer die Berechtigung hat, die Version zu löschen und ob die Version existiert
			$stmt = $conn->prepare("SELECT v.VersionID, v.Released FROM ExtensionVersion v 
									JOIN Extension e ON v.ExtensionID = e.ExtensionID 
									WHERE e.Guid = ? AND v.Version = ? AND e.CreatedBy = ?");
			$stmt->bind_param('ssi', $formattedGuid, $versionNumber, $userId);
			$stmt->execute();
			$result = $stmt->get_result();
			$version = $result->fetch_assoc();

			if (!$version) {
				$conn->rollback();
				http_response_code(403);
				echo json_encode(['error' => 'Unauthorized or version not found']);
				exit;
			}

			// Sicherheitsüberprüfung: Überprüfen, ob die Version veröffentlicht wurde
			if ($version['Released'] == 1) {
				$conn->rollback();
				http_response_code(400);
				echo json_encode(['error' => 'Cannot delete a released version']);
				exit;
			}

			// Lösche die Dependencies der Version
			$stmt = $conn->prepare("DELETE FROM ExtensionVersionDependency WHERE ExtensionVersionID = ?");
			$stmt->bind_param('i', $version['VersionID']);
			if (!$stmt->execute()) {
				$conn->rollback();
				http_response_code(500);
				echo json_encode(['error' => 'Failed to delete version dependencies']);
				exit;
			}

			// Lösche die Version selbst
			$stmt = $conn->prepare("DELETE FROM ExtensionVersion WHERE VersionID = ?");
			$stmt->bind_param('i', $version['VersionID']);
			if (!$stmt->execute()) {
				$conn->rollback();
				http_response_code(500);
				echo json_encode(['error' => 'Failed to delete version']);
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

