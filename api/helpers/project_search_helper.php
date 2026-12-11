<?php
// helpers/project_search_helper.php
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../session_verification.php';
require_once __DIR__ . '/../api_helper.php';
require_once __DIR__ . '/../constants/project_visibility.php';
require_once __DIR__ . '/download_statistics.php';
require_once __DIR__ . '/project_dependencies.php';

function searchProjects($conn, $params, &$total = null) {
    $limit = isset($params['limit']) ? intval($params['limit']) : 100;
    $offset = isset($params['offset']) ? max(0, intval($params['offset'])) : 0;
    $mine = isset($params['mine']) ? (bool)$params['mine'] : false;

    // Optional login (public list should work without auth)
    $userId = getLoggedInUserId(false);

    $where = [];
    $types = "";
    $bind = [];

    $hasGuid = isset($params['guid']) && !empty($params['guid']);
    $hasName = isset($params['name']) && !empty($params['name']);
    $hasSearchForName = isset($params['searchForName']); // may be empty string -> show all public
    $isSingleLookup = ($hasGuid || $hasName);

    // Mode 1: Mine
    if ($mine) {
        if ($userId === null) {
            return ['error' => 'Not authenticated'];
        }

        $where[] = "p2.CreatedBy = ?";
        $types .= "i";
        $bind[] = (int)$userId;
    } else {
        // Mode 2: Public list OR single lookup
        if ($isSingleLookup && $userId !== null) {
            $where[] = "(p2.Visibility = ? OR p2.CreatedBy = ?)";
            $types .= "ii";
            $bind[] = FBPROJECT_VIS_PUBLIC;
            $bind[] = (int)$userId;
        } else {
            $where[] = "p2.Visibility = ?";
            $types .= "i";
            $bind[] = FBPROJECT_VIS_PUBLIC;
        }
    }

    // Filters
    if ($hasName) {
        $where[] = "p2.Name = ?";
        $types .= "s";
        $bind[] = (string)$params['name'];
    }

    if ($hasGuid) {
        $formattedGuid = convertGuid($params['guid']);
        $where[] = "p2.Guid = ?";
        $types .= "s";
        $bind[] = (string)$formattedGuid;
    }

    if ($hasSearchForName) {
        $where[] = "p2.Name LIKE CONCAT('%', ?, '%')";
        $types .= "s";
        $bind[] = (string)$params['searchForName'];
    }

    if (isset($params['classification'])) {
        $where[] = 'p2.Classification = ?';
        $types .= 's';
        $bind[] = $params['classification'];
    }
    if (empty($where)) {
        return ['error' => 'No valid search parameter provided'];
    }

    if (!empty($params['includeTotal'])) {
        $countStmt = $conn->prepare('SELECT COUNT(*) FROM FbProject p2 WHERE ' . implode(' AND ', $where));
        $countStmt->bind_param($types, ...$bind);
        $countStmt->execute();
        $total = (int)$countStmt->get_result()->fetch_row()[0];
        $countStmt->close();
    }

    $pageRelevance = fb_downloadRelevanceSql('p2');
    $relevance = fb_downloadRelevanceSql('p');

    // 1) Select ProjectIDs (limited)
    $projectSelectSql = "
        SELECT p2.ProjectID
        FROM FbProject p2
        WHERE " . implode(" AND ", $where) . "
        ORDER BY $pageRelevance DESC, p2.UpdatedAt DESC, p2.Name ASC, p2.ProjectID ASC
        LIMIT ? OFFSET ?
    ";

    // 2) Join back to projects and versions (stable + MySQL-friendly)
    $sql = "
        SELECT
            p.ProjectID,
            p.Classification,
            (SELECT COUNT(DISTINCT u.SourceProjectID) FROM FbProjectUsage u
             JOIN FbProject caller ON caller.ProjectID = u.SourceProjectID
             WHERE u.TargetProjectID = p.ProjectID AND (caller.Visibility = 1 OR caller.CreatedBy = ?)) AS UsedByCount,
            p.DownloadCount,
            $relevance AS Relevance,
            p.Guid,
            p.Name,
            p.Description,
            p.Visibility,
            p.CreatedBy,
            p.CreatedAt,
            p.UpdatedAt,
            p.Revision,

            v.VersionNumber,
            v.DownloadCount AS VersionDownloadCount,
            v.Comment AS VersionComment,
            v.CreatedAt AS VersionCreatedAt
        FROM ($projectSelectSql) pid
        JOIN FbProject p
            ON p.ProjectID = pid.ProjectID
        LEFT JOIN FbProjectVersion v
            ON v.ProjectID = p.ProjectID
        ORDER BY $relevance DESC, p.UpdatedAt DESC, p.Name ASC, p.ProjectID ASC, v.VersionNumber DESC
    ";

    $typesFinal = "i" . $types . "ii";
    $bindFinal = array_merge([(int)($userId ?? 0)], $bind);
    $bindFinal[] = (int)$limit;
    $bindFinal[] = $offset;

    if (strlen($typesFinal) !== count($bindFinal)) {
        return ['error' => 'Internal error: parameter mismatch'];
    }

    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        // Return a safe error (details are in server logs)
        // If you want: error_log("Prepare failed: " . $conn->error);
        return ['error' => 'Internal error: failed to prepare SQL statement'];
    }

    $stmt->bind_param($typesFinal, ...$bindFinal);

    if (!$stmt->execute()) {
        // If you want: error_log("Execute failed: " . $stmt->error);
        return ['error' => 'Internal error: failed to execute SQL statement'];
    }

    $result = $stmt->get_result();

    // Aggregate rows into project DTOs (with Versions array)
    $projectsByGuid = [];

    while ($row = $result->fetch_assoc()) {
        $guid = $row['Guid'];

        if (!isset($projectsByGuid[$guid])) {
            $projectsByGuid[$guid] = [
                'Guid' => $row['Guid'],
                'Classification' => $row['Classification'],
                'UsedByCount' => (int)$row['UsedByCount'],
                'DownloadCount' => (int)$row['DownloadCount'],
                'Relevance' => (float)$row['Relevance'],
                'Name' => $row['Name'],
                'Description' => $row['Description'],
                'Visibility' => (int)$row['Visibility'],
                'CreatedAt' => $row['CreatedAt'],
                'UpdatedAt' => $row['UpdatedAt'],
                'Revision' => (int)$row['Revision'],
                'CreatedBy' => (int)$row['CreatedBy'],
                'Versions' => []
            ];
        }

        if ($row['VersionNumber'] !== null) {
            $projectsByGuid[$guid]['Versions'][] = [
                'VersionNumber' => (int)$row['VersionNumber'],
                'DownloadCount' => (int)$row['VersionDownloadCount'],
                'Comment' => $row['VersionComment'],
                'CreatedAt' => $row['VersionCreatedAt']
            ];
        }
    }

    $stmt->close();
    fb_attachSubFlows($conn, $projectsByGuid);
    return array_values($projectsByGuid);
}
?>
