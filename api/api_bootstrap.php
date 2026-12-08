<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers/rate_limiter.php';

/**
 * Applies a simple token bucket rate limit.
 * - KISS filesystem storage (single node)
 * - Keyed by IP by default
 * - Separate limits for read vs write methods
 */
function api_apply_rate_limit(): void
{
    // On shared hosting, default: do NOT trust X-Forwarded-For
    $ip = rl_getClientIp(false);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // Stricter limits for write operations
    if (in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
        $capacity = 30;              // burst
        $refillPerSecond = 30 / 60;  // 30 per minute
    } else {
        $capacity = 90;
        $refillPerSecond = 90 / 60;  // 90 per minute
    }

    // Key by IP (KISS). If you have auth, you can extend this later.
    $key = 'ip:' . $ip;

    $result = rl_consumeToken(
        $key,
        $capacity,
        $refillPerSecond,
        1,
        rl_storageDirectory()
    );

    if (!$result['allowed']) {
        rl_blockRequest($result['retry_after']);
    }
}

/** Bound JSON payloads and reject unexpected top-level collections. */
function fb_readJsonBody(): array
{
    $maximum = 48 * 1024 * 1024;
    $body = file_get_contents('php://input', false, null, 0, $maximum + 1);
    if ($body === false || strlen($body) > $maximum) {
        http_response_code(413);
        exit(json_encode(['error' => 'Request body is too large']));
    }
    $data = json_decode($body, true);
    if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE || substr(ltrim($body), 0, 1) !== '{') {
        http_response_code(400);
        exit(json_encode(['error' => 'A JSON object is required']));
    }
    foreach ($data as $key => $value) {
        if (is_array($value) && $key !== 'Dependencies') {
            http_response_code(400);
            exit(json_encode(['error' => 'Invalid field type']));
        }
    }
    return $data;
}

api_apply_rate_limit();

// Start output buffering so we can discard accidental HTML output on errors
ob_start();

// Always JSON for API
header('Content-Type: application/json; charset=utf-8');

// --- Debug switch ---
// Recommended: set API_DEBUG=1 in your dev environment (Apache/Nginx env), keep 0 in production.
$API_DEBUG = false;
if (isset($_SERVER['API_DEBUG'])) {
    $API_DEBUG = ($_SERVER['API_DEBUG'] === '1' || strtolower((string)$_SERVER['API_DEBUG']) === 'true');
}

// You may also allow ?debug=1 in dev only (optional). Comment out if you don't want it.
// if ($API_DEBUG && isset($_GET['debug']) && $_GET['debug'] === '1') { $API_DEBUG = true; }

ini_set('display_errors', $API_DEBUG ? '1' : '0');
ini_set('display_startup_errors', $API_DEBUG ? '1' : '0');
error_reporting(E_ALL);

// Generate a request id for correlation (client + server logs)
$requestId = bin2hex(random_bytes(8));
header('X-Request-Id: ' . $requestId);

/**
 * Sends a JSON error response safely (clears buffered output, sets status code if possible).
 */
function api_send_error(
    int $statusCode,
    string $publicMessage,
    string $requestId,
    bool $debug,
    array $details = []
): void {
    // Clear any accidental output (HTML etc.)
    if (ob_get_level() > 0) {
        ob_clean();
    }

    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Request-Id: ' . $requestId);
    }

    $payload = [
        'error' => $publicMessage,
        'requestId' => $requestId,
    ];

    if ($debug && !empty($details)) {
        $payload['details'] = $details;
    }

    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * Converts PHP errors into exceptions (so warnings/notices can become 500 in APIs).
 * If you prefer "warnings are not fatal", you can remove this handler.
 */
set_error_handler(function (int $severity, string $message, string $file, int $line) use ($requestId, $API_DEBUG): bool {
    // Respect @ operator
    if (!(error_reporting() & $severity)) {
        return true;
    }

    // Turn into exception so it gets handled uniformly
    throw new ErrorException($message, 0, $severity, $file, $line);
});

/**
 * Handles uncaught exceptions/errors.
 * PHP 7+ uses Throwable for both Exception and Error.
 */
set_exception_handler(function (Throwable $e) use ($requestId, $API_DEBUG): void {
    // Log full detail server-side
    error_log("[$requestId] Uncaught: " . get_class($e) . ": " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    error_log("[$requestId] Trace: " . $e->getTraceAsString());

    $details = [
        'type' => get_class($e),
        'message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ];

    api_send_error(
        500,
        'Internal Server Error',
        $requestId,
        $API_DEBUG,
        $details
    );
});

/**
 * Handles fatal errors that bypass the exception handler (parse errors, compile errors, redeclare, etc.)
 */
register_shutdown_function(function () use ($requestId, $API_DEBUG): void {
    $err = error_get_last();
    if ($err === null) {
        return;
    }

    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array($err['type'], $fatalTypes, true)) {
        return;
    }

    // Log full detail server-side
    error_log("[$requestId] FATAL: {$err['message']} in {$err['file']}:{$err['line']} (type {$err['type']})");

    $details = [
        'type' => $err['type'],
        'message' => $err['message'],
        'file' => $err['file'],
        'line' => $err['line'],
    ];

    api_send_error(
        500,
        'Internal Server Error',
        $requestId,
        $API_DEBUG,
        $details
    );
});

?>