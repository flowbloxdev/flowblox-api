<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../../api/helpers/virus_total_rate_limiter.php';

putenv('FLOWBLOX_RATE_LIMIT_DIR=' . $argv[1]);
try {
    fb_virusTotalRateLimitedCall(
        'parallel-test-key',
        static function (): void {
            usleep(20000);
            echo 'sent';
        },
        static function (): float { return 1000.0; },
        static function (float $delay): void { throw new OverflowException('wait'); }
    );
} catch (OverflowException $error) {
    echo 'wait';
}
