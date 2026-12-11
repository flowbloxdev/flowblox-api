<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'session_verification.php';
require_once 'api_helper.php';
require_once 'constants/project_visibility.php';
require_once 'helpers/project_search_helper.php';
require_once 'helpers/project_usage.php';
require_once 'helpers/project_dependencies.php';
require_once 'helpers/project_revision.php';
require_once 'helpers/virus_scan_helper.php';

header('Content-Type: application/json');

function validateVisibility($value) {
    if ($value === null) return null;
    $v = (int)$value;
    if ($v !== FBPROJECT_VIS_PRIVATE && $v !== FBPROJECT_VIS_PUBLIC && $v !== FBPROJECT_VIS_DEDICATED) {
        return null;
    }
    return $v;
}

function decodeBase64OrFail($contentBase64) {
    if ($contentBase64 === null || $contentBase64 === '') {
        http_response_code(400);
        echo json_encode(['error' => 'ContentBase64 cannot be empty']);
        exit;
    }

    $decoded = base64_decode($contentBase64, true);
    if ($decoded === false) {
        http_response_code(400);
        echo json_encode(['error' => 'ContentBase64 is not valid base64']);
        exit;
    }

    return $decoded;
}

function sendBlobInChunks($stmt, $paramIndex, $binaryContent) {
    $chunkSize = 65536; // 64 KB
    $offset = 0;
    $totalLength = strlen($binaryContent);

    while ($offset < $totalLength) {
        $stmt->send_long_data($paramIndex, substr($binaryContent, $offset, $chunkSize));
        $offset += $chunkSize;
    }
}

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {

    // ---------------------------------------------------------------------
    // GET: Single project by guid or name (metadata + versions; no content)
    // ---------------------------------------------------------------------
    case 'GET': {
        $params = [];

        if (isset($_GET['includeNotice']) && !in_array($_GET['includeNotice'], ['0', '1'], true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid includeNotice']);
            exit;
        }

        if (!empty($_GET['name'])) $params['name'] = $_GET['name'];
        if (!empty($_GET['guid'])) $params['guid'] = $_GET['guid'];

        if (empty($params)) {
            http_response_code(400);
            echo json_encode(['error' => 'Either name or GUID is required']);
            exit;
        }
		
        $projects = searchProjects($conn, $params);

        if (isset($projects['error'])) {
            http_response_code(404);
            echo json_encode(['error' => $projects['error']]);
            exit;
        }

        if (!empty($projects)) {
            if (isset($_GET['version'])) {
                $version = filter_var($_GET['version'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($version === false) {
                    http_response_code(400); echo json_encode(['error' => 'Invalid project version']); exit;
                }
                $references = fb_projectVersionSubFlows($conn, $projects[0]['Guid'], $version);
                if ($references === null) {
                    http_response_code(404); echo json_encode(['error' => 'Project version not found']); exit;
                }
                $projects[0]['SubFlowGuids'] = $references;
            }
            if (($_GET['includeNotice'] ?? '') === '1') {
                require_once __DIR__ . '/helpers/project_notice.php';
                $projects[0]['Notice'] = fb_projectNotice($conn, $projects[0]['Guid']);
            }
            echo json_encode($projects[0]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Project not found', 'errorCode' => 'PROJECT_NOT_FOUND']);
        }
        break;
    }

    // ------------------------------------------------------------
    // POST: Create project (owner only)
    // Body: { Name, Description, Visibility, ContentBase64 }
    // ------------------------------------------------------------
    case 'POST': {
		requireLogin();
		$userId = (int)getLoggedInUserId();

		$data = fb_readJsonBody();

        $classification = fb_projectClassification($data['Classification'] ?? 'Solution');
        if ($classification === null) {
            http_response_code(400); echo json_encode(['error' => 'Invalid classification']); exit;
        }
		$name = $data['Name'] ?? '';
		$description = $data['Description'] ?? '';
		$visibility = validateVisibility($data['Visibility'] ?? FBPROJECT_VIS_PRIVATE);
		$hasContent = array_key_exists('ContentBase64', $data) && $data['ContentBase64'] !== null && $data['ContentBase64'] !== '';
			
		$decodedContent = null;

		if ($name === '') {
			http_response_code(400);
			echo json_encode(['error' => 'Name is required']);
			exit;
		}

		if ($description === '') {
			http_response_code(400);
			echo json_encode(['error' => 'Description is required']);
			exit;
		}

		if ($visibility === null) {
			http_response_code(400);
			echo json_encode(['error' => 'Visibility is invalid']);
			exit;
		}

		if ($hasContent) {
			// Decode only if provided
			$decodedContent = base64_decode($data['ContentBase64'], true);
			if ($decodedContent === false) {
				http_response_code(400);
				echo json_encode(['error' => 'ContentBase64 is not valid base64']);
				exit;
			}

            $usageTargets = fb_projectReferencesOrFail($decodedContent);
			fb_validateAndScanZipOrFail($decodedContent, 'project.zip');
		}

		$guid = bin2hex(random_bytes(16));
		$now = $conn->query("SELECT DATE_FORMAT(CURRENT_TIMESTAMP(6), '%Y-%m-%d %H:%i:%s.%f')")->fetch_row()[0];

		$conn->begin_transaction();
		try {

			if ($hasContent) {
				// Insert with streamed content
				$null = null;

				$stmt = $conn->prepare("
					INSERT INTO FbProject (Content, Guid, Name, Description, Visibility, CreatedBy, CreatedAt, UpdatedAt)
					VALUES (?, ?, ?, ?, ?, ?, ?, ?)
				");
				$stmt->bind_param('bssssiss', $null, $guid, $name, $description, $visibility, $userId, $now, $now);

				sendBlobInChunks($stmt, 0, $decodedContent);

				if (!$stmt->execute()) {
					$conn->rollback();
					http_response_code(500);
					echo json_encode(['error' => 'Failed to create project']);
					exit;
				}
			} else {
				// Insert metadata only, Content stays NULL
				$stmt = $conn->prepare("
					INSERT INTO FbProject (Guid, Name, Description, Visibility, CreatedBy, CreatedAt, UpdatedAt)
					VALUES (?, ?, ?, ?, ?, ?, ?)
				");
				$stmt->bind_param('sssisss', $guid, $name, $description, $visibility, $userId, $now, $now);

				if (!$stmt->execute()) {
					$conn->rollback();
					http_response_code(500);
					echo json_encode(['error' => 'Failed to create project']);
					exit;
				}
			}

            $projectId = (int)$conn->insert_id;
            $stmt = $conn->prepare('UPDATE FbProject SET Classification = ? WHERE ProjectID = ?');
            $stmt->bind_param('si', $classification, $projectId);
            $stmt->execute();
            if ($hasContent) fb_syncProjectDependencies($conn, $projectId, $usageTargets);
            $resolve = $conn->prepare('UPDATE FbProjectUsage SET TargetProjectID = ? WHERE TargetProjectGuid = ? AND TargetProjectID IS NULL');
            $resolve->bind_param('is', $projectId, $guid);
            $resolve->execute();
			fb_validateProjectDependencies($conn, $projectId, $userId);
			$conn->commit();
			echo json_encode(['projectGuid' => $guid, 'UpdatedAt' => $now, 'Revision' => 1]);

		} catch (Exception $e) {
			$conn->rollback();
            fb_projectDependencyError($e);
			http_response_code(500);
			error_log('FlowBlox API operation failed: ' . $e->getMessage());
    echo json_encode(['error' => 'Internal server error']);
		}

		break;
	}

    case 'PUT': {
		requireLogin();
		$userId = (int)getLoggedInUserId();

		$data = fb_readJsonBody();

		$projectGuid = $data['ProjectGuid'] ?? '';
		if ($projectGuid === '') {
			http_response_code(400);
			echo json_encode(['error' => 'Project GUID is required']);
			exit;
		}

        $classification = array_key_exists('Classification', $data) ? fb_projectClassification($data['Classification']) : null;
        if (array_key_exists('Classification', $data) && $classification === null) {
            http_response_code(400); echo json_encode(['error' => 'Invalid classification']); exit;
        }
		$formattedGuid = convertGuid($projectGuid);

		// Distinguish a missing project from a project owned by another user.
		$stmt = $conn->prepare("SELECT ProjectID, Name, CreatedBy FROM FbProject WHERE Guid = ?");
		$stmt->bind_param('s', $formattedGuid);
		$stmt->execute();
		$project = $stmt->get_result()->fetch_assoc();

		if (!$project) {
			http_response_code(404);
			echo json_encode(['error' => 'Project not found', 'errorCode' => 'PROJECT_NOT_FOUND']);
			exit;
		}
		if ((int)$project['CreatedBy'] !== $userId) {
			http_response_code(403);
			echo json_encode(['error' => 'Unauthorized', 'errorCode' => 'PROJECT_ACCESS_DENIED']);
			exit;
		}

        $expectedRevision = null;
        if (array_key_exists('ExpectedRevision', $data)) {
            $expectedRevision = $data['ExpectedRevision'];
            if (!is_int($expectedRevision) || $expectedRevision < 1) {
                http_response_code(400);
                echo json_encode(['error' => 'ExpectedRevision must be a positive JSON integer',
                    'errorCode' => 'INVALID_EXPECTED_REVISION']);
                exit;
            }
        }

        $projectId = (int)$project['ProjectID'];

		// Only treat fields as "requested for update" if they have a meaningful value
		$nameProvided = array_key_exists('Name', $data) && $data['Name'] !== null && trim((string)$data['Name']) !== '';
		$descProvided = array_key_exists('Description', $data) && $data['Description'] !== null && trim((string)$data['Description']) !== '';
		$visProvided  = array_key_exists('Visibility', $data) && $data['Visibility'] !== null;

		$newName = $nameProvided ? trim((string)$data['Name']) : null;
		$newDescription = $descProvided ? (string)$data['Description'] : null;

		$newVisibility = null;
		if ($visProvided) {
			$newVisibility = validateVisibility($data['Visibility']);
			if ($newVisibility === null) {
				http_response_code(400);
				echo json_encode(['error' => 'Visibility is invalid']);
				exit;
			}
		}

		// Content: update only if non-empty was provided
		$hasContent = array_key_exists('ContentBase64', $data) && $data['ContentBase64'] !== null && $data['ContentBase64'] !== '';

        $conn->begin_transaction();
        try {
            // Recheck identity, ownership and revision under the same lock as every write.
            $lockedProject = fb_lockProjectRevision($conn, $formattedGuid);
            if (!$lockedProject || (int)$lockedProject['CreatedBy'] !== $userId) {
                $conn->rollback();
                http_response_code($lockedProject ? 403 : 404);
                echo json_encode(['error' => $lockedProject ? 'Unauthorized' : 'Project not found',
                    'errorCode' => $lockedProject ? 'PROJECT_ACCESS_DENIED' : 'PROJECT_NOT_FOUND']);
                exit;
            }
            if ($expectedRevision !== null && $expectedRevision !== (int)$lockedProject['Revision']) {
                $conn->rollback();
                http_response_code(409);
                echo json_encode(['error' => 'Project was modified since the supplied revision',
                    'errorCode' => 'PROJECT_REVISION_CONFLICT', 'Revision' => (int)$lockedProject['Revision'],
                    'UpdatedAt' => $lockedProject['UpdatedAt']]);
                exit;
            }
            $updatedAt = $conn->query("SELECT DATE_FORMAT(CURRENT_TIMESTAMP(6), '%Y-%m-%d %H:%i:%s.%f')")->fetch_row()[0];
            $revision = fb_nextProjectRevision((int)$lockedProject['Revision']);
            $didUpdateAnything = false;

			// 1) Metadata update (only fields that are truly present + valid)
			$set = [];
			$types = "";
			$vals = [];

			if ($newName !== null) {
				$set[] = "Name = ?";
				$types .= "s";
				$vals[] = $newName;
			}

			if ($newDescription !== null) {
				$set[] = "Description = ?";
				$types .= "s";
				$vals[] = $newDescription;
			}

			if ($newVisibility !== null) {
				$set[] = "Visibility = ?";
				$types .= "i";
				$vals[] = $newVisibility;
			}

			if (!empty($set)) {
				$set[] = "UpdatedAt = ?";
				$types .= "s";
				$vals[] = $updatedAt;

				$types .= "i";
				$vals[] = $projectId;

				$sql = "UPDATE FbProject SET " . implode(", ", $set) . " WHERE ProjectID = ?";
				$stmt = $conn->prepare($sql);
				$stmt->bind_param($types, ...$vals);

				if (!$stmt->execute()) {
					throw new Exception('Failed to update project metadata');
				}

				$didUpdateAnything = true;
			}

			// 2) Content update (only if non-empty content was provided)
			if ($hasContent) {
				$decodedContent = base64_decode($data['ContentBase64'], true);
				if ($decodedContent === false) {
					$conn->rollback();
					http_response_code(400);
					echo json_encode(['error' => 'ContentBase64 is not valid base64']);
					exit;
				}

	            $usageTargets = fb_projectReferencesOrFail($decodedContent);
			fb_validateAndScanZipOrFail($decodedContent, 'project.zip');

				$null = null;
				$stmt = $conn->prepare("UPDATE FbProject SET Content = ?, UpdatedAt = ? WHERE ProjectID = ?");
				$stmt->bind_param('bsi', $null, $updatedAt, $projectId);

				sendBlobInChunks($stmt, 0, $decodedContent);

				if (!$stmt->execute()) {
					throw new Exception('Failed to update project content');
				}

                fb_syncProjectDependencies($conn, $projectId, $usageTargets);
				$didUpdateAnything = true;
			}

            if ($classification !== null) {
                $stmt = $conn->prepare('UPDATE FbProject SET Classification = ?, UpdatedAt = ? WHERE ProjectID = ?');
                $stmt->bind_param('ssi', $classification, $updatedAt, $projectId);
                $stmt->execute();
                $didUpdateAnything = true;
            }
			if (!$didUpdateAnything) {
				$conn->rollback();
				http_response_code(400);
				echo json_encode(['error' => 'No fields to update']);
				exit;
			}

            fb_validateProjectDependencies($conn, $projectId, $userId);
            // Exactly one revision per accepted request, even when both metadata and content changed.
            $revisionUpdate = $conn->prepare('UPDATE FbProject SET Revision = ? WHERE ProjectID = ?');
            $revisionUpdate->bind_param('ii', $revision, $projectId);
            $revisionUpdate->execute();
            $conn->commit();
            echo json_encode(['success' => true, 'UpdatedAt' => $updatedAt, 'Revision' => $revision]);

		} catch (Exception $e) {
			$conn->rollback();
            fb_projectDependencyError($e);
			http_response_code(500);
			error_log('FlowBlox API operation failed: ' . $e->getMessage());
    echo json_encode(['error' => 'Internal server error']);
		}

		break;
	}


    // ------------------------------------------------------------
    // DELETE: Delete project (owner only)
    // Body: { ProjectGuid }
    // ------------------------------------------------------------
    case 'DELETE': {
        requireLogin();
        $userId = (int)getLoggedInUserId();

        $data = fb_readJsonBody();
        $projectGuid = $data['ProjectGuid'] ?? '';

        if ($projectGuid === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Project GUID is required']);
            exit;
        }

        $formattedGuid = convertGuid($projectGuid);

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("SELECT ProjectID FROM FbProject WHERE Guid = ? AND CreatedBy = ? FOR UPDATE");
            $stmt->bind_param('si', $formattedGuid, $userId);
            $stmt->execute();
            $project = $stmt->get_result()->fetch_assoc();

            if (!$project) {
                $conn->rollback();
                http_response_code(403);
                echo json_encode(['error' => 'Unauthorized or project not found']);
                exit;
            }

            $projectId = (int)$project['ProjectID'];

            // Locking reads serialize deletion with stable-version creation through the parent FK.
            $stmt = $conn->prepare("SELECT ProjectVersionID FROM FbProjectVersion WHERE ProjectID = ? LIMIT 1 FOR UPDATE");
            $stmt->bind_param('i', $projectId);
            $stmt->execute();
            if ($stmt->get_result()->fetch_assoc()) {
                $conn->rollback();
                http_response_code(409);
                echo json_encode([
                    'error' => 'Projects with stable versions cannot be deleted',
                    'errorCode' => 'PROJECT_HAS_STABLE_VERSIONS'
                ]);
                exit;
            }

            // If you add FbProjectAccess with ON DELETE CASCADE, no manual cleanup needed.
            // Otherwise, you can delete access entries here before deleting the project.

            $stmt = $conn->prepare("DELETE FROM FbProject WHERE ProjectID = ?");
            $stmt->bind_param('i', $projectId);

            if (!$stmt->execute()) {
                throw new Exception('Failed to delete project');
            }

            $conn->commit();
            echo json_encode(['success' => true]);

        } catch (Exception $e) {
            $conn->rollback();
            http_response_code(500);
            error_log('FlowBlox API operation failed: ' . $e->getMessage());
    echo json_encode(['error' => 'Internal server error']);
        }

        break;
    }

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method Not Allowed']);
        break;
}

$conn->close();
?>
