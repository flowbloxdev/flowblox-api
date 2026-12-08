<?php
declare(strict_types=1);

/** Read the notice only; never extract archives or expose the remaining project definition. */
function fb_projectNoticeFromArchive(string $archive): string
{
    $maxBytes = 32 * 1024 * 1024;
    if (strlen($archive) > $maxBytes || !class_exists('ZipArchive')) {
        throw new RuntimeException('Project notice archive is too large or ZIP support is unavailable.');
    }
    $temporary = tempnam(sys_get_temp_dir(), 'fb-notice-');
    $zip = new ZipArchive();
    $opened = false;
    try {
        if ($temporary === false || file_put_contents($temporary, $archive) !== strlen($archive)) {
            throw new RuntimeException('Cannot prepare project notice archive.');
        }
        if ($zip->open($temporary, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Invalid project notice archive.');
        }
        $opened = true;
        $entry = null;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $info = $zip->statIndex($index);
            if (!$info || $info['name'] !== 'project_file.json') continue;
            if ($entry !== null || $info['size'] > $maxBytes) {
                throw new RuntimeException('Duplicate or oversized project notice definition.');
            }
            $entry = $index;
        }
        $content = $entry === null ? false : $zip->getFromIndex($entry, $maxBytes + 1);
        if (!is_string($content) || strlen($content) > $maxBytes) {
            throw new RuntimeException('Project notice definition is missing or unreadable.');
        }
        $project = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $content), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($project)) throw new RuntimeException('Invalid project notice definition.');
        return is_string($project['Notice'] ?? null) ? $project['Notice'] : '';
    } finally {
        if ($opened) $zip->close();
        if (is_string($temporary) && is_file($temporary)) unlink($temporary);
    }
}

/** Recheck access in the content query; reading a notice must not count as a download. */
function fb_projectNotice(mysqli $connection, string $guid): ?string
{
    $viewer = (int)(getLoggedInUserId(false) ?? 0);
    $query = $connection->prepare('SELECT CASE WHEN OCTET_LENGTH(Content)<=33554432 THEN Content ELSE NULL END AS Content,
        OCTET_LENGTH(Content) AS ContentLength FROM FbProject WHERE Guid=? AND (Visibility=1 OR CreatedBy=?)');
    $query->bind_param('si', $guid, $viewer);
    $query->execute();
    $row = $query->get_result()->fetch_assoc();
    $query->close();
    if (!$row) return null;
    if ((int)$row['ContentLength'] > 33554432) return null;
    if (empty($row['Content'])) return '';
    try {
        return fb_projectNoticeFromArchive($row['Content']);
    } catch (RuntimeException | JsonException $error) {
        error_log('Project notice could not be read from its archive.');
        return null;
    }
}
