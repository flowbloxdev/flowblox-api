<?php
declare(strict_types=1);
require_once __DIR__ . '/private_config.php';

function fb_adminError(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error' => $message]);
    exit;
}

function fb_requireAdminPermission(string $method): void
{
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        fb_adminError(405, 'Method Not Allowed');
    }
    $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    $localTest = getenv('FLOWBLOX_ALLOW_HTTP_ADMIN') === '1'
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$https && !$localTest) {
        fb_adminError(403, 'HTTPS is required for administrative requests');
    }
    $configured = getenv('FLOWBLOX_ADMIN_KEY_SHA256');
    if ($configured === false) {
        $configured = fb_privateConfig('security')['admin_key_sha256'] ?? '';
    }
    if (!is_string($configured) || !preg_match('/^[a-f0-9]{64}$/i', $configured)) {
        fb_adminError(503, 'Administrative access is not configured');
    }
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer ([A-Za-z0-9_-]{32,512})$/D', $header, $match)
        || !hash_equals(strtolower($configured), hash('sha256', $match[1]))) {
        fb_adminError(403, 'Administrative permission required');
    }
    // Keys in query strings or request bodies are intentionally not accepted.
}

function fb_adminAccountId(): int
{
    $data = json_decode(file_get_contents('php://input'), true);
    $id = is_array($data) ? ($data['AccountId'] ?? null) : null;
    if (!is_int($id) || $id <= 0 || $id > 2147483647) {
        fb_adminError(400, 'JSON body must contain a positive integer AccountId');
    }
    return $id;
}
