<?php
// project_version_content.php
// Note: Comments are intentionally written in English.

require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'session_verification.php';
require_once 'api_helper.php';
require_once __DIR__ . '/helpers/download_statistics.php';
require_once __DIR__ . '/helpers/project_access.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'];

function requireGuidOrFail($guid) {
    if ($guid === null || trim((string)$guid) === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Project GUID is required']);
        exit;
    }
}

function requireVersionOrFail($version) {
    if ($version === null || trim((string)$version) === '' || !is_numeric($version) || (int)$version <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'VersionNumber must be a positive integer']);
        exit;
    }
}

switch ($method) {

    case 'GET': {

        $guid = $_GET['guid'] ?? '';
        $version = $_GET['version'] ?? '';
        $mode = $_GET['mode'] ?? '';

        requireGuidOrFail($guid);
        requireVersionOrFail($version);

        $formattedGuid = convertGuid($guid);
        $viewerId = fb_requireProjectReadAccess($conn, $formattedGuid);
        $versionNumber = (int)$version;

        if ($mode === 'hasContent') {
            $stmt = $conn->prepare("
                SELECT (v.Content IS NOT NULL) AS HasContent
                FROM FbProjectVersion v
                JOIN FbProject p ON p.ProjectID = v.ProjectID
                WHERE p.Guid = ? AND v.VersionNumber = ? AND (p.Visibility = 1 OR p.CreatedBy = ?)
                LIMIT 1
            ");
            $stmt->bind_param('sii', $formattedGuid, $versionNumber, $viewerId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();

            echo json_encode(['hasContent' => ($row && (int)$row['HasContent'] === 1)]);
            break;
        }

        $stmt = $conn->prepare("
            SELECT v.ProjectVersionID, v.ProjectID, v.Content
            FROM FbProjectVersion v
            JOIN FbProject p ON p.ProjectID = v.ProjectID
            WHERE p.Guid = ? AND v.VersionNumber = ? AND (p.Visibility = 1 OR p.CreatedBy = ?)
            LIMIT 1
        ");
        $stmt->bind_param('sii', $formattedGuid, $versionNumber, $viewerId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['error' => 'Project version not found']);
            exit;
        }

        if (!is_string($row['Content']) || $row['Content'] === '') {
            http_response_code(404);
            echo json_encode(['error' => 'Project version content not found']);
            exit;
        }
        $base64 = base64_encode($row['Content']);
        fb_recordDownload($conn, 'project', (int)$row['ProjectID'], (int)$row['ProjectVersionID']);
        echo json_encode(['content' => $base64]);
        break;
    }

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method Not Allowed']);
        break;
}

$conn->close();
?>
