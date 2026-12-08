<?php
declare(strict_types=1);

function fb_projectClassification($value): ?string {
    return is_string($value) ? match (strtolower($value)) {
        'solution', 'standard' => 'Solution', 'function' => 'Function', default => null,
    } : null;
}

/** Reads only literal ExecuteProject references, never origin metadata or arbitrary text. */
function fb_projectReferences(string $archive, bool $portable = false): array {
    $temporary = tempnam(sys_get_temp_dir(), 'fb-usage-');
    try {
        if (strlen($archive) > 32 * 1024 * 1024 || file_put_contents($temporary, $archive) === false) {
            throw new InvalidArgumentException('Project archive is too large or unreadable');
        }
        $zip = new ZipArchive();
        if ($zip->open($temporary) !== true) {
            throw new InvalidArgumentException('Invalid project archive');
        }
        try {
            $entries = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if ($zip->getNameIndex($i) === 'project_file.json') $entries++;
            }
            $content = $entries === 1 ? $zip->getFromName('project_file.json', 32 * 1024 * 1024 + 1) : false;
            if (!is_string($content) || strlen($content) > 32 * 1024 * 1024) {
                throw new InvalidArgumentException('Project archive needs one bounded project_file.json');
            }
        } finally {
            $zip->close();
        }
        $project = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $content), true, 256, JSON_THROW_ON_ERROR);
        if (!is_array($project)) throw new InvalidArgumentException('Invalid project definition');
        $targets = [];
        $nodes = [$project];
        while ($nodes) {
            $node = array_pop($nodes);
            $type = $node['$type'] ?? '';
            if (is_string($type) && preg_match('/(?:^|\.)ExecuteProjectFlowBlock(?:,|$)/D', $type)) {
                $guid = is_string($node['ProjectSpaceGuid'] ?? null) ? strtolower(str_replace('-', '', $node['ProjectSpaceGuid'])) : '';
                if (preg_match('/^[a-f0-9]{32}$/D', $guid)) {
                    $value = $node['ProjectSpaceVersion'] ?? 0;
                    $version = is_int($value) || (is_string($value) && ctype_digit($value)) ? max(0, (int)$value) : 0;
                    if (!empty($node['PropertySelectedFieldMap']['ProjectSpaceVersion'])) $version = 0;
                    $targets[$guid . ':' . $version] = ['Guid' => $guid, 'Version' => $version];
                } elseif ($portable && is_string($node['ProjectFile'] ?? null)
                    && trim($node['ProjectFile']) !== '' && !str_contains($node['ProjectFile'], '$')) {
                    throw new FbProjectDependencyException('LOCAL_PROJECT_REFERENCE',
                        'Project Space projects cannot contain fixed local ExecuteProject paths. Reference a Project Space project instead.');
                }
            }
            foreach ($node as $value) if (is_array($value)) $nodes[] = $value;
        }
        return array_values($targets);
    } finally {
        if (is_string($temporary) && is_file($temporary)) unlink($temporary);
    }
}

function fb_projectUsageTargets(string $archive): array {
    return array_values(array_unique(array_column(fb_projectReferences($archive), 'Guid')));
}

function fb_projectUsageTargetsOrFail(string $archive): array {
    try { return fb_projectUsageTargets($archive); }
    catch (InvalidArgumentException | JsonException $error) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid project definition in archive']);
        exit;
    }
}

/** Caller owns the content transaction and source-row lock. Unchanged links are untouched. */
function fb_syncProjectUsage(mysqli $conn, int $sourceId, array $targets): void {
    $source = $conn->prepare('SELECT Guid FROM FbProject WHERE ProjectID = ? FOR UPDATE');
    $source->bind_param('i', $sourceId);
    $source->execute();
    $ownGuid = $source->get_result()->fetch_row()[0];
    $targets = array_values(array_diff(array_unique($targets), [$ownGuid]));
    $query = $conn->prepare('SELECT TargetProjectGuid FROM FbProjectUsage WHERE SourceProjectID = ?');
    $query->bind_param('i', $sourceId);
    $query->execute();
    $existing = array_column($query->get_result()->fetch_all(MYSQLI_ASSOC), 'TargetProjectGuid');
    foreach (array_diff($existing, $targets) as $guid) {
        $delete = $conn->prepare('DELETE FROM FbProjectUsage WHERE SourceProjectID = ? AND TargetProjectGuid = ?');
        $delete->bind_param('is', $sourceId, $guid);
        $delete->execute();
    }
    foreach (array_diff($targets, $existing) as $guid) {
        $insert = $conn->prepare('INSERT INTO FbProjectUsage (SourceProjectID, TargetProjectGuid, TargetProjectID)
            VALUES (?, ?, (SELECT ProjectID FROM FbProject WHERE Guid = ?))');
        $insert->bind_param('iss', $sourceId, $guid, $guid);
        $insert->execute();
    }
}
