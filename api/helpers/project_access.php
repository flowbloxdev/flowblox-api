<?php
declare(strict_types=1);
require_once __DIR__ . '/../constants/project_visibility.php';
require_once __DIR__ . '/../session_verification.php';

/** Return the viewer ID only after checking public visibility or ownership. */
function fb_requireProjectReadAccess(mysqli $connection, string $guid): int
{
    $viewer = (int) (getLoggedInUserId(false) ?? 0);
    $public = FBPROJECT_VIS_PUBLIC;
    $statement = $connection->prepare('SELECT ProjectID FROM FbProject WHERE Guid = ? AND (Visibility = ? OR CreatedBy = ?) LIMIT 1');
    $statement->bind_param('sii', $guid, $public, $viewer);
    $statement->execute();
    if (!$statement->get_result()->fetch_assoc()) {
        // Do not disclose private project existence or its version history.
        http_response_code(404);
        echo json_encode(['error' => 'Project not found']);
        exit;
    }
    return $viewer;
}
