<?php

require_once __DIR__ . '/private_config.php';
require_once __DIR__ . '/virus_total_rate_limiter.php';
$FLOWBLOX_VIRUSTOTAL_MAX_POLL_ATTEMPTS = 60;   // Attempt limit; total duration also includes HTTP and rate-limit waits.
$FLOWBLOX_VIRUSTOTAL_POLL_DELAY_US = 5000000;  // 5 seconds between incomplete analyses.

function fb_isLikelyZipContent($binaryContent) {
    if ($binaryContent === null || $binaryContent === '') {
        return false;
    }

    $signature = substr($binaryContent, 0, 4);
    return $signature === "PK\x03\x04" || $signature === "PK\x05\x06" || $signature === "PK\x07\x08";
}

function fb_getVirusTotalApiKey() {
    return fb_secretSetting('FLOWBLOX_VIRUSTOTAL_API_KEY', 'virustotal_api_key');
}

function fb_getVirusTotalPollConfig() {
    global $FLOWBLOX_VIRUSTOTAL_MAX_POLL_ATTEMPTS;
    global $FLOWBLOX_VIRUSTOTAL_POLL_DELAY_US;

    $attempts = (int)$FLOWBLOX_VIRUSTOTAL_MAX_POLL_ATTEMPTS;
    $delayUs = (int)$FLOWBLOX_VIRUSTOTAL_POLL_DELAY_US;

    if ($attempts < 1) {
        $attempts = 60;
    }

    if ($delayUs < 100000) {
        $delayUs = 5000000;
    }

    return [
        'attempts' => $attempts,
        'delayUs' => $delayUs,
    ];
}

/** All VirusTotal uploads and analysis requests must pass through this shared limiter. */
function fb_virusTotalRequest($curl, string $apiKey): array {
    try {
        return fb_virusTotalRateLimitedCall($apiKey, static function () use ($curl): array {
            $body = curl_exec($curl);
            return [
                'body' => $body,
                'status' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE),
                'error' => curl_error($curl),
            ];
        });
    } finally {
        curl_close($curl);
    }
}

function fb_virusTotalCompletedVerdict($stats): array {
    if (!is_array($stats) || !isset($stats['malicious'], $stats['suspicious'], $stats['undetected'])
        || !is_int($stats['malicious']) || !is_int($stats['suspicious']) || !is_int($stats['undetected'])
        || $stats['malicious'] < 0 || $stats['suspicious'] < 0 || $stats['undetected'] < 0) {
        return ['ok' => false, 'status' => 502, 'error' => 'Virus scan returned no usable verdict'];
    }
    $malicious = (int)$stats['malicious'];
    $suspicious = (int)($stats['suspicious'] ?? 0);

    if ($malicious > 0 || $suspicious > 0) {
        return [
            'ok' => false,
            'status' => 400,
            'error' => 'Upload blocked by virus scan',
            'details' => [
                'malicious' => $malicious,
                'suspicious' => $suspicious,
            ]
        ];
    }

    if ($stats['undetected'] + (int)($stats['harmless'] ?? 0) < 1) {
        return ['ok' => false, 'status' => 502, 'error' => 'Virus scan returned no completed detection results'];
    }
    return ['ok' => true];
}

function fb_scanBinaryWithVirusTotal($binaryContent, $filename = 'upload.zip') {
    $apiKey = fb_getVirusTotalApiKey();

    if ($apiKey === '') {
        return [
            'ok' => false,
            'status' => 500,
            'error' => 'Virus scan is required but VirusTotal API key is not configured'
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'status' => 500,
            'error' => 'Virus scan is required but cURL is not available on server'
        ];
    }

    $tmpFile = tempnam(sys_get_temp_dir(), 'fbvt_');
    if ($tmpFile === false) {
        return [
            'ok' => false,
            'status' => 500,
            'error' => 'Failed to create temporary file for virus scan'
        ];
    }

    file_put_contents($tmpFile, $binaryContent);

    try {
        $uploadCurl = curl_init('https://www.virustotal.com/api/v3/files');
        $uploadPost = [
            'file' => new CURLFile($tmpFile, 'application/zip', $filename)
        ];

        curl_setopt_array($uploadCurl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $uploadPost,
            CURLOPT_HTTPHEADER => ['x-apikey: ' . $apiKey],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
        ]);

        $uploadResult = fb_virusTotalRequest($uploadCurl, $apiKey);
        $uploadResponse = $uploadResult['body'];
        $uploadHttpCode = $uploadResult['status'];
        $uploadError = $uploadResult['error'];

        if ($uploadResponse === false || $uploadHttpCode < 200 || $uploadHttpCode >= 300) {
            return [
                'ok' => false,
                'status' => 502,
                'error' => 'VirusTotal upload failed' . ($uploadError ? ': ' . $uploadError : '')
            ];
        }

        $uploadJson = json_decode($uploadResponse, true);
        $analysisId = $uploadJson['data']['id'] ?? null;

        if (!$analysisId) {
            return [
                'ok' => false,
                'status' => 502,
                'error' => 'VirusTotal upload returned no analysis id'
            ];
        }

        $pollConfig = fb_getVirusTotalPollConfig();
        $maxAttempts = $pollConfig['attempts'];
        $attempt = 0;

        while ($attempt < $maxAttempts) {
            $attempt++;

            $analysisCurl = curl_init('https://www.virustotal.com/api/v3/analyses/' . rawurlencode($analysisId));
            curl_setopt_array($analysisCurl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['x-apikey: ' . $apiKey],
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
            ]);

            $analysisResult = fb_virusTotalRequest($analysisCurl, $apiKey);
            $analysisResponse = $analysisResult['body'];
            $analysisHttpCode = $analysisResult['status'];
            $analysisError = $analysisResult['error'];

            if ($analysisResponse === false || $analysisHttpCode < 200 || $analysisHttpCode >= 300) {
                return [
                    'ok' => false,
                    'status' => 502,
                    'error' => 'VirusTotal analysis failed' . ($analysisError ? ': ' . $analysisError : '')
                ];
            }

            $analysisJson = json_decode($analysisResponse, true);
            $status = $analysisJson['data']['attributes']['status'] ?? 'queued';

            if ($status === 'completed') {
                return fb_virusTotalCompletedVerdict($analysisJson['data']['attributes']['stats'] ?? null);
            }

            usleep($pollConfig['delayUs']);
        }

        return [
            'ok' => false,
            'status' => 504,
            'error' => 'Virus scan timed out. Please retry upload.'
        ];
    } catch (RuntimeException $error) {
        error_log('VirusTotal request blocked: ' . $error->getMessage());
        return [
            'ok' => false,
            'status' => 503,
            'error' => 'Virus scan is temporarily unavailable. Please retry upload.',
        ];
    } finally {
        if (file_exists($tmpFile)) {
            @unlink($tmpFile);
        }
    }
}

/** Check archive structure and client extraction paths before any external scan. */
function fb_validateUploadArchive(string $binary): void {
    if (strlen($binary) > 32 * 1024 * 1024 || !fb_isLikelyZipContent($binary)) {
        throw new InvalidArgumentException('Content must be a ZIP archive of at most 32 MiB');
    }
    $file = tempnam(sys_get_temp_dir(), 'fb-zip-');
    if ($file === false) throw new RuntimeException('Upload validation storage is unavailable');
    $zip = new ZipArchive();
    $opened = false;
    try {
        if (file_put_contents($file, $binary) !== strlen($binary)) throw new RuntimeException('Cannot validate archive');
        $opened = $zip->open($file, ZipArchive::CHECKCONS) === true;
        if (!$opened || $zip->numFiles < 1 || $zip->numFiles > 1024) throw new InvalidArgumentException('Invalid or oversized ZIP directory');
        $size = 0;
        $names = [];
        for ($i=0; $i<$zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if ($entry === false) throw new InvalidArgumentException('Invalid ZIP entry');
            $name = str_replace('\\', '/', $entry['name']);
            if (str_starts_with($name, '/') || preg_match('/^[a-z]:/i', $name)
                || in_array('..', explode('/', $name), true) || str_contains($name, "\0") || isset($names[strtolower($name)])) {
                throw new InvalidArgumentException('Unsafe or duplicate ZIP entry path');
            }
            $names[strtolower($name)] = true;
            $size += $entry['size'];
            if ($size > 128 * 1024 * 1024 || ($entry['encryption_method'] ?? 0) !== 0) {
                throw new InvalidArgumentException('Encrypted or oversized ZIP contents are not supported');
            }
        }
    } finally {
        if ($opened) $zip->close();
        unlink($file);
    }
}

function fb_validateAndScanZipOrFail($binaryContent, $filename = 'upload.zip') {
    if (strlen($binaryContent) > 32 * 1024 * 1024) {
        http_response_code(413);
        exit(json_encode(['error' => 'Archive exceeds 32 MiB']));
    }
    if (!fb_isLikelyZipContent($binaryContent)) {
        http_response_code(400);
        echo json_encode(['error' => 'Content must be a ZIP file']);
        exit;
    }

    try {
        fb_validateUploadArchive($binaryContent);
    } catch (InvalidArgumentException $error) {
        http_response_code(400);
        exit(json_encode(['error' => $error->getMessage()]));
    }

    $scanResult = fb_scanBinaryWithVirusTotal($binaryContent, $filename);
    if (!$scanResult['ok']) {
        http_response_code((int)($scanResult['status'] ?? 500));
        $payload = ['error' => $scanResult['error'] ?? 'Virus scan failed'];

        if (isset($scanResult['details'])) {
            $payload['details'] = $scanResult['details'];
        }

        echo json_encode($payload);
        exit;
    }
}
