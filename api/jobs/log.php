<?php
declare(strict_types=1);

function fb_apiJobLog(array $record): bool
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    $directory = getenv('FLOWBLOX_API_JOB_LOG_DIR') ?: __DIR__ . '/logs';
    if (!is_dir($directory)) {
        @mkdir($directory, 0700, true);
    }
    $text = '[' . $now->format(DateTimeInterface::ATOM) . "] API daily cleanup\n"
        . json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
    if (@file_put_contents($directory . '/' . $now->format('Y-m-d') . '.txt', $text, FILE_APPEND | LOCK_EX) !== strlen($text)) {
        error_log('FlowBlox API daily log unavailable: ' . json_encode($record));
        return false;
    }
    return true;
}
