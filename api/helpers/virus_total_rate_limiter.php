<?php
declare(strict_types=1);
require_once __DIR__ . '/rate_limiter.php';

/**
 * Shares a rolling four-request/60-second budget across PHP workers for each API key.
 * The clock and wait callbacks allow deterministic offline verification of the same locking path.
 */
function fb_virusTotalRateLimitedCall(
    string $apiKey,
    callable $send,
    ?callable $clock = null,
    ?callable $wait = null
) {
    $clock = $clock ?? static function (): float { return microtime(true); };
    $wait = $wait ?? static function (float $seconds): void {
        usleep((int)ceil(min($seconds, 5.0) * 1000000));
    };
    $directory = rtrim(rl_storageDirectory(), '/\\') . '/virustotal';
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('VirusTotal rate-limit storage is unavailable.');
    }
    // Neither the API key nor uploaded content is stored in limiter state.
    $file = $directory . '/' . hash('sha256', $apiKey) . '.json';
    $lock = @fopen($file . '.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('VirusTotal rate-limit lock is unavailable.');
    }
    try {
        while (true) {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('VirusTotal rate-limit lock failed.');
            }
            try {
                $timestamps = [];
                if (is_file($file)) {
                    $contents = @file_get_contents($file, false, null, 0, 4096);
                    $timestamps = is_string($contents) ? json_decode($contents) : null;
                    if (!is_array($timestamps) || count($timestamps) > 4
                        || ($timestamps && array_keys($timestamps) !== range(0, count($timestamps) - 1))) {
                        throw new RuntimeException('Invalid VirusTotal rate-limit state.');
                    }
                    foreach ($timestamps as $timestamp) {
                        if ((!is_int($timestamp) && !is_float($timestamp)) || !is_finite((float)$timestamp) || $timestamp < 0) {
                            throw new RuntimeException('Invalid VirusTotal request timestamp.');
                        }
                    }
                }
                $now = $clock();
                $timestamps = array_values(array_filter($timestamps, static function ($timestamp) use ($now): bool {
                    return $timestamp >= $now - 60.0;
                }));
                sort($timestamps, SORT_NUMERIC);
                if (count($timestamps) < 4) {
                    $timestamps[] = $now;
                    fb_storeVirusTotalRequestTimes($file, $timestamps);
                    // Hold the lock through dispatch so delayed workers cannot reorder request starts.
                    // Failed HTTP attempts consume a slot too: they may have reached the provider.
                    return $send();
                }
                $delay = max(0.01, $timestamps[0] + 60.01 - $now);
            } finally {
                flock($lock, LOCK_UN);
            }
            // Never reserve a future slot. Release the lock, wait, then recheck competing workers.
            $wait($delay);
        }
    } finally {
        fclose($lock);
    }
}

/** Replace state atomically; a failed write must never erase the previously consumed budget. */
function fb_storeVirusTotalRequestTimes(string $file, array $timestamps): void
{
    $json = json_encode($timestamps);
    $temporary = @tempnam(dirname($file), 'vt-');
    if ($temporary === false) {
        throw new RuntimeException('VirusTotal rate-limit state could not be created.');
    }
    try {
        @chmod($temporary, 0600);
        if ($json === false || @file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
            || !@rename($temporary, $file)) {
            throw new RuntimeException('VirusTotal rate-limit state could not be saved.');
        }
    } finally {
        if (is_file($temporary)) @unlink($temporary);
    }
}
