<?php
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../session_verification.php';
require_once __DIR__ . '/../api_helper.php';
require_once __DIR__ . '/download_statistics.php';

function searchExtensions($conn, $params) {
    $limit = max(1, min(100, (int)($params['limit'] ?? 100)));
    $viewerId = (int)(getLoggedInUserId(false) ?? 0);
    $where = ['(e.Active = 1 OR e.CreatedBy = ?)'];
    $types = 'i';
    $values = [$viewerId];
    if (!empty($params['searchForUsername'])) {
        $user = $conn->prepare('SELECT UserID FROM FbUsers WHERE UserName = ? OR EMail = ?');
        $user->bind_param('ss', $params['searchForUsername'], $params['searchForUsername']);
        $user->execute();
        $row = $user->get_result()->fetch_assoc();
        if (!$row) {
            return ['error' => 'User not found'];
        }
        $where[] = 'e.CreatedBy = ?';
        $types .= 'i';
        $values[] = (int)$row['UserID'];
    } elseif (!empty($params['name'])) {
        $where[] = 'e.Name = ?';
        $types .= 's';
        $values[] = $params['name'];
    } elseif (!empty($params['guid'])) {
        $where[] = 'e.Guid = ?';
        $types .= 's';
        $values[] = convertGuid($params['guid']);
    } elseif (isset($params['searchForName'])) {
        $where[] = "e.Name LIKE CONCAT('%', ?, '%')";
        $types .= 's';
        $values[] = $params['searchForName'];
    } else {
        return ['error' => 'No valid search parameter provided'];
    }
    $relevance = fb_downloadRelevanceSql('e');
    // Page extensions before joining versions so versions never consume result slots.
    $parents = 'SELECT e.ExtensionID FROM Extension e WHERE ' . implode(' AND ', $where)
        . " ORDER BY $relevance DESC, e.Name ASC, e.ExtensionID ASC LIMIT ?";
    $stmt = $conn->prepare("SELECT e.ExtensionID, e.Name, e.Guid, e.Description,
        e.Active AS ExtensionActive, e.CreatedBy, e.CreatedAt, e.UpdatedAt,
        e.DownloadCount, $relevance AS Relevance,
        v.VersionID, v.Version, v.RuntimeVersion, v.Changes, v.CreatedAt AS VersionCreatedAt,
        v.Active AS VersionActive, v.Released, v.IsBackwardCompatible, v.DownloadCount AS VersionDownloadCount
        FROM ($parents) chosen JOIN Extension e ON e.ExtensionID = chosen.ExtensionID
        LEFT JOIN ExtensionVersion v ON e.ExtensionID = v.ExtensionID
            AND (e.CreatedBy = ? OR (v.Active = 1 AND v.Released = 1))
        ORDER BY $relevance DESC, e.Name ASC, e.ExtensionID ASC, v.CreatedAt DESC, v.VersionID DESC");
    $types .= 'ii';
    $values[] = $limit;
    $values[] = $viewerId;
    $stmt->bind_param($types, ...$values);
    $stmt->execute();
    $extensions = [];
    foreach ($stmt->get_result() as $row) {
        $key = $row['Guid'];
        if (!isset($extensions[$key])) {
            $extensions[$key] = [
                'Name' => $row['Name'], 'Description' => $row['Description'], 'Guid' => $key,
                'Active' => (bool)$row['ExtensionActive'], 'CreatedBy' => (int)$row['CreatedBy'],
                'CreatedAt' => $row['CreatedAt'], 'UpdatedAt' => $row['UpdatedAt'],
                'DownloadCount' => (int)$row['DownloadCount'], 'Relevance' => (float)$row['Relevance'],
                'Versions' => [],
            ];
        }
        if ($row['VersionID'] === null) {
            continue;
        }
        $dependencies = $conn->prepare('SELECT d.DependentVersion, e.Name AS ExtensionName, e.Guid AS ExtensionGuid
            FROM ExtensionVersionDependency d JOIN Extension e ON d.DependentExtensionID = e.ExtensionID
            WHERE d.ExtensionVersionID = ?');
        $versionId = (int)$row['VersionID'];
        $dependencies->bind_param('i', $versionId);
        $dependencies->execute();
        $items = [];
        foreach ($dependencies->get_result() as $dependency) {
            $items[] = ['ExtensionName' => $dependency['ExtensionName'], 'ExtensionGuid' => $dependency['ExtensionGuid'], 'Version' => $dependency['DependentVersion']];
        }
        $dependencies->close();
        $extensions[$key]['Versions'][] = [
            'Version' => $row['Version'], 'RuntimeVersion' => $row['RuntimeVersion'],
            'Changes' => $row['Changes'], 'CreatedAt' => $row['VersionCreatedAt'],
            'Active' => (bool)$row['VersionActive'], 'Released' => (bool)$row['Released'],
            'BackwardsCompatible' => (bool)$row['IsBackwardCompatible'],
            'DownloadCount' => (int)$row['VersionDownloadCount'], 'Dependencies' => $items,
        ];
    }
    $stmt->close();
    return array_values($extensions);
}
