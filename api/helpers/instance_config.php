<?php
declare(strict_types=1);
require_once __DIR__ . '/private_config.php';

/** Use an operator-supplied origin, never an untrusted request Host header. */
function fb_confirmationUrl(string $doi, string $registration): string
{
    $base = fb_secretSetting('FLOWBLOX_PUBLIC_API_BASE_URL', 'public_api_base_url');
    $parts = parse_url($base);
    $local = is_array($parts) && in_array($parts['host'] ?? '', ['localhost', '127.0.0.1', '[::1]'], true);
    if (!is_array($parts) || empty($parts['host'])
        || (($parts['scheme'] ?? '') !== 'https' && !(($parts['scheme'] ?? '') === 'http' && $local))
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        throw new RuntimeException('Configure a valid public API base URL.');
    }
    return rtrim($base, '/') . '/confirmRegistration.php?' . http_build_query(['doi' => $doi, 'regCode' => $registration]);
}
