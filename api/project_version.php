<?php
// project_version.php

require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'session_verification.php';
require_once 'api_helper.php';
require_once __DIR__ . '/helpers/project_access.php';
require_once __DIR__ . '/helpers/project_dependencies.php';

header('Content-Type: application/json');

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

    // ------------------------------------------------------------
    // GET:
    //  - ?guid=...                 => list versions (metadata only)
    //  - ?guid=...&version=...      => single version metadata
    // ------------------------------------------------------------
    case 'GET': {

        $guid = $_GET['guid'] ?? '';
        $version = $_GET['version'] ?? null;

        requireGuidOrFail($guid);
        $formattedGuid = convertGuid($guid);
        $viewerId = fb_requireProjectReadAccess($conn, $formattedGuid);

        // If version is provided => single item
        if ($version !== null && $version !== '') {
            requireVersionOrFail($version);
            $versionNumber = (int)$version;

            $stmt = $conn->prepare("
                SELECT
                    p.Guid AS ProjectGuid,
                    v.VersionNumber,
                    v.DownloadCount,
                    v.Comment,
                    v.CreatedAt
                FROM FbProjectVersion v
                JOIN FbProject p ON p.ProjectID = v.ProjectID
                WHERE p.Guid = ? AND v.VersionNumber = ? AND (p.Visibility = 1 OR p.CreatedBy = ?)
                LIMIT 1
            ");
            $stmt->bind_param('sii', $formattedGuid, $versionNumber, $viewerId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();

            if (!$row) {
                http_response_code(404);
                echo json_encode(['error' => 'Project version not found']);
                exit;
            }

            echo json_encode($row);
            break;
        }

        // Otherwise => list
        $stmt = $conn->prepare("
            SELECT
                p.Guid AS ProjectGuid,
                v.VersionNumber,
                    v.DownloadCount,
                v.Comment,
                v.CreatedAt
            FROM FbProjectVersion v
            JOIN FbProject p ON p.ProjectID = v.ProjectID
            WHERE p.Guid = ? AND (p.Visibility = 1 OR p.CreatedBy = ?)
            ORDER BY v.VersionNumber DESC
        ");
        $stmt->bind_param('si', $formattedGuid, $viewerId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        echo json_encode($rows);
        break;
    }

    // ------------------------------------------------------------
    // POST: Create new immutable project version
    // Body: { ProjectGuid, Comment? }
    // Server computes next version number and copies FbProject.Content
    // ------------------------------------------------------------
    case 'POST': {
        requireLogin();
        $userId = (int)getLoggedInUserId();

        $data = fb_readJsonBody();

        $projectGuid = $data['ProjectGuid'] ?? '';
        $comment = $data['Comment'] ?? null;

        requireGuidOrFail($projectGuid);
        $formattedGuid = convertGuid($projectGuid);

        // Ownership + get ProjectID + ensure Content exists
        $stmt = $conn->prepare("SELECT ProjectID, Content IS NOT NULL AS HasContent FROM FbProject WHERE Guid = ? AND CreatedBy = ?");
        $stmt->bind_param('si', $formattedGuid, $userId);
        $stmt->execute();
        $project = $stmt->get_result()->fetch_assoc();

        if (!$project) {
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized or project not found']);
            exit;
        }

        if ((int)$project['HasContent'] !== 1) {
            http_response_code(400);
            echo json_encode(['error' => 'Cannot create a version without project content. Save/upload project content first.']);
            exit;
        }

        $projectId = (int)$project['ProjectID'];
        $now = date('Y-m-d H:i:s');

        $conn->begin_transaction();
        try {
            $contentQuery = $conn->prepare('SELECT Content FROM FbProject WHERE ProjectID=? FOR UPDATE');
            $contentQuery->bind_param('i', $projectId); $contentQuery->execute();
            $references = fb_projectReferencesOrFail($contentQuery->get_result()->fetch_row()[0]);
            fb_validateProjectDependencies($conn, $projectId, $userId);
            // Determine next version number
            $stmt = $conn->prepare("SELECT COALESCE(MAX(VersionNumber), 0) AS MaxVer FROM FbProjectVersion WHERE ProjectID = ?");
            $stmt->bind_param('i', $projectId);
            $stmt->execute();
            $maxRow = $stmt->get_result()->fetch_assoc();
            $nextVersion = ((int)$maxRow['MaxVer']) + 1;

            // Insert snapshot using INSERT...SELECT to avoid loading blob into PHP memory
            $stmt = $conn->prepare("
                INSERT INTO FbProjectVersion (ProjectID, VersionNumber, Comment, Content, CreatedBy, CreatedAt)
                SELECT
                    p.ProjectID,
                    ? AS VersionNumber,
                    ? AS Comment,
                    p.Content,
                    ? AS CreatedBy,
                    ? AS CreatedAt
                FROM FbProject p
                WHERE p.ProjectID = ?
                LIMIT 1
            ");
            $stmt->bind_param('isisi', $nextVersion, $comment, $userId, $now, $projectId);

            if (!$stmt->execute()) {
                throw new Exception('Failed to create project version');
            }

            fb_syncProjectDependencies($conn, $projectId, $references, $nextVersion);
            $conn->commit();

            echo json_encode([
                'success' => true,
                'projectGuid' => $projectGuid,
                'versionNumber' => $nextVersion
            ]);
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
    // PUT: Update version metadata (comment only)
    // Body: { ProjectGuid, VersionNumber, Comment }
    // Content remains immutable.
    // ------------------------------------------------------------
    case 'PUT': {
        requireLogin();
        $userId = (int)getLoggedInUserId();

        $data = fb_readJsonBody();

        $projectGuid = $data['ProjectGuid'] ?? '';
        $versionNumber = $data['VersionNumber'] ?? null;
        $commentProvided = array_key_exists('Comment', $data);

        requireGuidOrFail($projectGuid);
        requireVersionOrFail($versionNumber);

        if (!$commentProvided) {
            http_response_code(400);
            echo json_encode(['error' => 'Comment is required']);
            exit;
        }

        $formattedGuid = convertGuid($projectGuid);
        $versionNumber = (int)$versionNumber;
        $comment = $data['Comment'];

        // Ownership check via project + existence check for version
        $stmt = $conn->prepare("
            SELECT p.ProjectID
            FROM FbProject p
            WHERE p.Guid = ? AND p.CreatedBy = ?
            LIMIT 1
        ");
        $stmt->bind_param('si', $formattedGuid, $userId);
        $stmt->execute();
        $project = $stmt->get_result()->fetch_assoc();

        if (!$project) {
            http_response_code(403);
            echo json_encode(['error' => 'Unauthorized or project not found']);
            exit;
        }

        $projectId = (int)$project['ProjectID'];

        $stmt = $conn->prepare("
            UPDATE FbProjectVersion
            SET Comment = ?
            WHERE ProjectID = ? AND VersionNumber = ?
        ");
        $stmt->bind_param('sii', $comment, $projectId, $versionNumber);

        if (!$stmt->execute()) {
            http_response_code(500);
            echo json_encode(['error' => 'Failed to update project version metadata']);
            exit;
        }

        if ($stmt->affected_rows <= 0) {
            http_response_code(404);
            echo json_encode(['error' => 'Project version not found']);
            exit;
        }

        echo json_encode(['success' => true]);
        break;
    }

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method Not Allowed']);
        break;
}

$conn->close();
?>
