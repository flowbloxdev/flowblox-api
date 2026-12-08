<?php
declare(strict_types=1);
require_once __DIR__ . '/project_usage.php';
require_once __DIR__ . '/../constants/project_visibility.php';

final class FbProjectDependencyException extends InvalidArgumentException {
    public function __construct(public string $errorCode, string $message) { parent::__construct($message); }
}

function fb_projectReferencesOrFail(string $archive): array {
    try { return fb_projectReferences($archive, true); }
    catch (InvalidArgumentException | JsonException $error) {
        http_response_code(400);
        echo json_encode(['error' => $error->getMessage(),
            'errorCode' => $error instanceof FbProjectDependencyException ? $error->errorCode : 'INVALID_PROJECT_DEFINITION']);
        exit;
    }
}

/** Index only identifiers and literal version pins. The content transaction belongs to the caller. */
function fb_syncProjectDependencies(mysqli $conn, int $sourceId, array $references, int $version = 0): void {
    if ($version === 0) fb_syncProjectUsage($conn, $sourceId, array_column($references, 'Guid'));
    $delete = $conn->prepare('DELETE FROM FbProjectDependency WHERE SourceProjectID=? AND SourceVersionNumber=?');
    $delete->bind_param('ii', $sourceId, $version); $delete->execute();
    $insert = $conn->prepare('INSERT INTO FbProjectDependency (SourceProjectID,SourceVersionNumber,TargetProjectGuid,TargetVersionNumber) VALUES (?,?,?,?)');
    foreach ($references as $reference) {
        $guid = $reference['Guid']; $targetVersion = $reference['Version'];
        $insert->bind_param('iisi', $sourceId, $version, $guid, $targetVersion); $insert->execute();
    }
}

/** Lock referenced projects so visibility changes cannot race a public dependency save. */
function fb_validateProjectDependencies(mysqli $conn, int $projectId, int $userId): void {
    $source = $conn->prepare('SELECT Guid,Visibility FROM FbProject WHERE ProjectID=? FOR UPDATE');
    $source->bind_param('i', $projectId); $source->execute(); $project = $source->get_result()->fetch_assoc();
    $query = $conn->prepare('SELECT DISTINCT target.Guid,target.Visibility,target.CreatedBy
        FROM FbProjectDependency d JOIN FbProject target ON target.Guid=d.TargetProjectGuid
        WHERE d.SourceProjectID=? AND (d.SourceVersionNumber=0 OR ?=1) ORDER BY target.Guid FOR UPDATE');
    $public = (int)$project['Visibility'] === FBPROJECT_VIS_PUBLIC ? 1 : 0;
    $query->bind_param('ii', $projectId, $public); $query->execute();
    foreach ($query->get_result() as $target) {
        if ($public && (int)$target['Visibility'] !== FBPROJECT_VIS_PUBLIC)
            throw new FbProjectDependencyException('PUBLIC_PROJECT_PRIVATE_DEPENDENCY', 'Public projects can reference public projects only, including published versions.');
        if ((int)$target['Visibility'] !== FBPROJECT_VIS_PUBLIC && (int)$target['CreatedBy'] !== $userId)
            throw new FbProjectDependencyException('PROJECT_DEPENDENCY_NOT_ACCESSIBLE', 'A referenced project is not accessible.');
    }
    if (!$public) {
        $incoming = $conn->prepare('SELECT parent.ProjectID FROM FbProjectDependency d
            JOIN FbProject parent ON parent.ProjectID=d.SourceProjectID
            WHERE d.TargetProjectGuid=? AND parent.Visibility=1 AND parent.ProjectID<>? LIMIT 1 FOR UPDATE');
        $incoming->bind_param('si', $project['Guid'], $projectId); $incoming->execute();
        if ($incoming->get_result()->fetch_row())
            throw new FbProjectDependencyException('PUBLIC_PROJECT_DEPENDENCY', 'This project is referenced by a public project or published version and cannot be made private.');
    }
}

function fb_projectDependencyError(Throwable $error): void {
    if ($error instanceof FbProjectDependencyException) {
        http_response_code(409);
        echo json_encode(['error' => $error->getMessage(), 'errorCode' => $error->errorCode]);
        exit;
    }
}

/** One indexed metadata query for a result page; archives are never sent for graph rendering. */
function fb_attachSubFlows(mysqli $conn, array &$projects): void {
    if (!$projects) return;
    $guids = array_column($projects, 'Guid');
    $placeholders = implode(',', array_fill(0, count($guids), '?'));
    $query = $conn->prepare("SELECT p.Guid,d.TargetProjectGuid,d.TargetVersionNumber FROM FbProjectDependency d
        JOIN FbProject p ON p.ProjectID=d.SourceProjectID
        WHERE d.SourceVersionNumber=0 AND p.Guid IN ($placeholders) ORDER BY d.TargetProjectGuid,d.TargetVersionNumber");
    $query->bind_param(str_repeat('s', count($guids)), ...$guids); $query->execute();
    $references = [];
    foreach ($query->get_result() as $row) $references[$row['Guid']][$row['TargetProjectGuid']] = true;
    foreach ($projects as &$project) $project['SubFlowGuids'] = array_keys($references[$project['Guid']] ?? []);
}

function fb_projectVersionSubFlows(mysqli $conn, string $guid, int $version): ?array {
    $query = $conn->prepare('SELECT v.ProjectVersionID FROM FbProjectVersion v JOIN FbProject p ON p.ProjectID=v.ProjectID WHERE p.Guid=? AND v.VersionNumber=?');
    $query->bind_param('si', $guid, $version); $query->execute();
    if (!$query->get_result()->fetch_row()) return null;
    $query = $conn->prepare('SELECT DISTINCT d.TargetProjectGuid FROM FbProjectDependency d JOIN FbProject p ON p.ProjectID=d.SourceProjectID
        WHERE p.Guid=? AND d.SourceVersionNumber=? ORDER BY d.TargetProjectGuid');
    $query->bind_param('si', $guid, $version); $query->execute();
    return array_column($query->get_result()->fetch_all(MYSQLI_ASSOC), 'TargetProjectGuid');
}
