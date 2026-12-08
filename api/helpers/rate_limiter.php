<?php
// helpers/rate_limiter.php
// KISS Token Bucket Rate Limiter using filesystem + flock.
// Works on shared hosting, single node. No external dependencies.

/**
 * Returns the client IP address.
 * NOTE: Only trust X-Forwarded-For if you are behind a trusted proxy.
 */
function rl_storageDirectory(): string
{
    return getenv('FLOWBLOX_RATE_LIMIT_DIR') ?: __DIR__ . '/../_ratelimit';
}

function rl_getClientIp(bool $trustForwardedFor = false): string
{
    if ($trustForwardedFor && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        // XFF can contain multiple IPs: client, proxy1, proxy2...
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($parts[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return '0.0.0.0';
    }
    return $ip;
}

/**
 * Sanitizes a key to be safe for filenames.
 */
function rl_sanitizeKey(string $key): string
{
    // Stable, filesystem-safe, IPv4/IPv6 safe
    return hash('sha256', $key);
}

/**
 * Ensures the storage directory exists.
 */
function rl_ensureDir(string $dir): void
{
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
}

/**
 * Main token bucket check.
 *
 * @param string $key              Unique key, e.g. "ip:1.2.3.4" or "user:123".
 * @param int    $capacity         Max tokens in bucket (burst).
 * @param float  $refillPerSecond  Tokens refilled per second.
 * @param int    $cost             Cost per request (usually 1).
 * @param string $storageDir       Writable directory for limiter state files.
 *
 * @return array {
 *   allowed: bool,
 *   retry_after: int,          // seconds until next token is available (if not allowed)
 *   remaining: float,          // remaining tokens after consumption (if allowed)
 *   limit: int                 // capacity
 * }
 */
function rl_consumeToken(
    string $key,
    int $capacity,
    float $refillPerSecond,
    int $cost = 1,
    string $storageDir = __DIR__ . '/../_ratelimit'
): array {
    rl_ensureDir($storageDir);

    $safeKey = rl_sanitizeKey($key);
    $file = rtrim($storageDir, '/\\') . DIRECTORY_SEPARATOR . $safeKey . '.json';

    $now = microtime(true);

    // Open file (create if missing)
    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        // If storage fails, fail-open (do not block the API).
        return ['allowed' => true, 'retry_after' => 0, 'remaining' => $capacity, 'limit' => $capacity];
    }

    // Exclusive lock for atomic updates
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return ['allowed' => true, 'retry_after' => 0, 'remaining' => $capacity, 'limit' => $capacity];
    }

    // Read current state
    $contents = stream_get_contents($fh);
    $state = null;

    if ($contents !== false && strlen(trim($contents)) > 0) {
        $state = json_decode($contents, true);
    }

    $tokens = $capacity;
    $last = $now;

    if (is_array($state)) {
        $tokens = isset($state['tokens']) ? (float)$state['tokens'] : (float)$capacity;
        $last   = isset($state['last']) ? (float)$state['last'] : (float)$now;
    }

    // Refill
    $elapsed = max(0.0, $now - $last);
    $tokens = min((float)$capacity, $tokens + ($elapsed * $refillPerSecond));

    $allowed = ($tokens >= $cost);
    $retryAfter = 0;

    if ($allowed) {
        $tokens -= $cost;
    } else {
        // Seconds until enough tokens for this cost
        $needed = $cost - $tokens;
        $retryAfter = (int)ceil($needed / $refillPerSecond);
        if ($retryAfter < 1) $retryAfter = 1;
    }

    // Persist updated state
    $newState = json_encode(['tokens' => $tokens, 'last' => $now], JSON_UNESCAPED_SLASHES);

    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, $newState);
    fflush($fh);

    flock($fh, LOCK_UN);
    fclose($fh);

    return [
        'allowed' => $allowed,
        'retry_after' => $retryAfter,
        'remaining' => $tokens,
        'limit' => $capacity
    ];
}

/**
 * Sends a standard 429 response and exits.
 */
function rl_blockRequest(int $retryAfterSeconds): void
{
    http_response_code(429);
    header('Content-Type: application/json');
    header('Retry-After: ' . $retryAfterSeconds);
    // Optional: helpful for debugging/clients
    header('X-RateLimit-Blocked: 1');

    echo json_encode([
        'error' => 'Too Many Requests',
        'retryAfterSeconds' => $retryAfterSeconds
    ]);
    exit;
}
