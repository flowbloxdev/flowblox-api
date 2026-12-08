<?php
return static function (mysqli $conn): void {
    require_once __DIR__ . '/../../../helpers/project_dependencies.php';
    $sources = $conn->query('SELECT ProjectID,0 AS VersionNumber FROM FbProject WHERE Content IS NOT NULL
        UNION ALL SELECT ProjectID,VersionNumber FROM FbProjectVersion WHERE Content IS NOT NULL')->fetch_all(MYSQLI_ASSOC);
    foreach ($sources as $source) {
        $id = (int)$source['ProjectID']; $version = (int)$source['VersionNumber'];
        $sql = $version === 0 ? 'SELECT Content FROM FbProject WHERE ProjectID=?' : 'SELECT Content FROM FbProjectVersion WHERE ProjectID=? AND VersionNumber=?';
        $query = $conn->prepare($sql);
        if ($version === 0) $query->bind_param('i', $id); else $query->bind_param('ii', $id, $version);
        $query->execute(); $content = $query->get_result()->fetch_row()[0];
        try { fb_syncProjectDependencies($conn, $id, fb_projectReferences($content), $version); }
        catch (InvalidArgumentException | JsonException $error) { error_log('Dependency index skipped invalid archive for project ID ' . $id . ', version ' . $version); }
    }
};
