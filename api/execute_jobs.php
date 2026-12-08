<?php
declare(strict_types=1);
require_once __DIR__ . '/api_bootstrap.php';
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}
// No administrator key or account data is accepted or returned by this hook.
// Explicit job requests use the same gate, even if traffic-driven cleanup is off.
define('FLOWBLOX_SKIP_AUTO_MAINTENANCE', true);
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/jobs/cleanup.php';
try {
    fb_runMaintenance($conn);
} catch (Throwable $error) {
    error_log('FlowBlox explicit daily cleanup failed; inspect the API job log.');
}
http_response_code(200);
echo json_encode(['status' => 'ok']);
