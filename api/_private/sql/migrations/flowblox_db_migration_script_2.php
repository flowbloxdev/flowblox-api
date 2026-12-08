<?php
// Uses the same parser and synchronizer as project content updates.
return static function (mysqli $conn): void {
    require_once __DIR__ . '/../../../helpers/project_usage.php';
    $ids = $conn->query('SELECT ProjectID FROM FbProject WHERE Content IS NOT NULL ORDER BY ProjectID')->fetch_all(MYSQLI_NUM);
    foreach ($ids as [$id]) {
        $statement = $conn->prepare('SELECT Content FROM FbProject WHERE ProjectID = ? FOR UPDATE');
        $statement->bind_param('i', $id);
        $statement->execute();
        $content = $statement->get_result()->fetch_row()[0];
        $statement->close();
        try {
            fb_syncProjectUsage($conn, (int)$id, fb_projectUsageTargets($content));
        } catch (InvalidArgumentException | JsonException $error) {
            // Leave malformed legacy archives usable; a later valid content update resynchronizes them.
            error_log('Project usage backfill skipped an invalid legacy archive, project ID ' . (int)$id);
        }
    }
};
