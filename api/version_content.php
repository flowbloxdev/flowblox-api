<?php
require_once 'db_connect.php';
require_once 'api_bootstrap.php';
require_once 'session_verification.php';
require_once 'api_helper.php';
require_once __DIR__ . '/helpers/download_statistics.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}
$guid = $_GET['guid'] ?? '';
$version = $_GET['version'] ?? '';
if (!is_string($guid) || $guid === '' || !is_string($version) || $version === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Guid and version must be specified.']);
    exit;
}
$guid = convertGuid($guid);
$viewerId = (int)(getLoggedInUserId(false) ?? 0);
$hasContent = ($_GET['mode'] ?? '') === 'hasContent';
$columns = $hasContent ? '(v.Content IS NOT NULL AND LENGTH(v.Content) > 0) AS HasContent' : 'v.VersionID, v.ExtensionID, v.Content';
$stmt = $conn->prepare("SELECT $columns FROM ExtensionVersion v
    JOIN Extension e ON v.ExtensionID = e.ExtensionID
    WHERE e.Guid = ? AND v.Version = ?
      AND (e.CreatedBy = ? OR (e.Active = 1 AND v.Active = 1 AND v.Released = 1))
    LIMIT 1");
$stmt->bind_param('ssi', $guid, $version, $viewerId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
if ($hasContent) {
    echo json_encode(['hasContent' => $row && (bool)$row['HasContent']]);
} elseif (!$row || !is_string($row['Content']) || $row['Content'] === '') {
    http_response_code(404);
    echo json_encode(['error' => 'Extension version content not found']);
} else {
    $base64 = base64_encode($row['Content']);
    fb_recordDownload($conn, 'extension', (int)$row['ExtensionID'], (int)$row['VersionID']);
    echo json_encode(['content' => $base64]);
}
$conn->close();
