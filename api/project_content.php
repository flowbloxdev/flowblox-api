<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'session_verification.php';
require_once 'constants/project_visibility.php';
require_once 'api_helper.php';
require_once __DIR__ . '/helpers/download_statistics.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {

    // ------------------------------------------------------------
    // GET: Project content by guid (ContentBase64 only)
    // Access: owner (CreatedBy) OR public project
    // ------------------------------------------------------------
    case 'GET': {

        $guid = $_GET['guid'] ?? '';
        if (!$guid) {
            http_response_code(400);
            echo json_encode(['error' => 'Project GUID is required']);
            exit;
        }
		
		$formattedGuid = convertGuid($guid);

        // If not logged in, we still allow access to PUBLIC projects.
        // Therefore: only require login if we later need to validate owner access.
        $userId = (int)getLoggedInUserId(false);

        // Fetch minimal access info + content
        $stmt = $conn->prepare(
            "SELECT p.ProjectID, p.Guid, p.CreatedBy, p.Visibility, p.Content, p.Revision, p.UpdatedAt
             FROM FbProject p
             WHERE p.Guid = ?
             LIMIT 1"
        );
        $stmt->bind_param('s', $formattedGuid);
        $stmt->execute();
        $res = $stmt->get_result();
        $project = $res->fetch_assoc();

        if (!$project) {
            http_response_code(404);
            echo json_encode(['error' => 'Project not found']);
            exit;
        }

        $visibility = (int)$project['Visibility'];
        $createdBy = (int)$project['CreatedBy'];

        $isPublic = ($visibility === FBPROJECT_VIS_PUBLIC);

        // If not public, user must be logged in and owner
        if (!$isPublic) {
            requireLogin();
            $userId = (int)getLoggedInUserId();

            if ($createdBy !== $userId) {
                http_response_code(403);
                echo json_encode(['error' => 'Access denied']);
                exit;
            }
        }
		
		// Project content must exist in DB
		if (!isset($project['Content']) || $project['Content'] === null || strlen($project['Content']) === 0) {
			http_response_code(404);
			echo json_encode(['error' => 'Project content not found']);
			exit;
		}

		// Encode binary content as Base64
		$contentBase64 = base64_encode($project['Content']);

		if ($contentBase64 === false || $contentBase64 === '') {
			http_response_code(500);
			echo json_encode(['error' => 'Failed to encode project content']);
			exit;
		}

        fb_recordDownload($conn, 'project', (int)$project['ProjectID']);
        echo json_encode(['Content' => $contentBase64, 'Revision' => (int)$project['Revision'],
            'UpdatedAt' => $project['UpdatedAt']]);
        break;
    }

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method Not Allowed']);
        break;
}

$conn->close();
?>
