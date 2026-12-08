<?php
declare(strict_types=1);

/** Central relevance expression shared by project and extension discovery. */
function fb_downloadRelevanceSql(string $alias): string {
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $alias)) {
        throw new InvalidArgumentException('Invalid relevance table alias');
    }
    return $alias . '.DownloadCount';
}

/** Counts one content response; version downloads also increment their parent. */
function fb_recordDownload(mysqli $conn, string $kind, int $parentId, ?int $versionId = null): void {
    $tables = match ($kind) {
        'project' => ['FbProject', 'ProjectID', 'FbProjectVersion', 'ProjectVersionID'],
        'extension' => ['Extension', 'ExtensionID', 'ExtensionVersion', 'VersionID'],
        default => throw new InvalidArgumentException('Unknown download kind'),
    };
    [$parentTable, $parentKey, $versionTable, $versionKey] = $tables;
    $conn->begin_transaction();
    try {
        $parent = $conn->prepare("UPDATE `$parentTable` SET DownloadCount = DownloadCount + 1 WHERE `$parentKey` = ?");
        $parent->bind_param('i', $parentId);
        $parent->execute();
        if ($parent->affected_rows !== 1) {
            throw new RuntimeException('Download parent no longer exists');
        }
        if ($versionId !== null) {
            $version = $conn->prepare("UPDATE `$versionTable` SET DownloadCount = DownloadCount + 1 WHERE `$versionKey` = ? AND `$parentKey` = ?");
            $version->bind_param('ii', $versionId, $parentId);
            $version->execute();
            if ($version->affected_rows !== 1) {
                throw new RuntimeException('Download version no longer exists');
            }
        }
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}
