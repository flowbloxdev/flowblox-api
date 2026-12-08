<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/support/TestRunner.php';
require_once __DIR__ . '/../api/helpers/instance_config.php';

function withPublicApiUrl(string $url, callable $case): void
{
    $previous = getenv('FLOWBLOX_PUBLIC_API_BASE_URL');
    putenv('FLOWBLOX_PUBLIC_API_BASE_URL=' . $url);
    try {
        $case();
    } finally {
        putenv($previous === false ? 'FLOWBLOX_PUBLIC_API_BASE_URL' : 'FLOWBLOX_PUBLIC_API_BASE_URL=' . $previous);
    }
}

$runner = new TestRunner();
$runner->run('confirmation-url/preserves-instance-path-and-encodes-tokens', static function (): void {
    withPublicApiUrl('https://knowledge.example.invalid/custom/api/', static function (): void {
        $actual = fb_confirmationUrl('a&b', 'c d');
        TestRunner::assertSame(
            'https://knowledge.example.invalid/custom/api/confirmRegistration.php?doi=a%26b&regCode=c+d',
            $actual,
            'Confirmation links must use the configured instance and encoded tokens'
        );
    });
});

$invalidUrls = [
    'missing-url' => '',
    'embedded-credentials' => 'https://user:pass@example.invalid/api',
    'query-string' => 'https://example.invalid/api?x=1',
    'fragment' => 'https://example.invalid/#x',
    'executable-scheme' => 'javascript:alert(1)',
    'insecure-remote-origin' => 'http://example.invalid/api',
];
foreach ($invalidUrls as $name => $url) {
    $runner->run('confirmation-url/rejects-' . $name, static function () use ($url): void {
        withPublicApiUrl($url, static function (): void {
            TestRunner::assertThrows(RuntimeException::class, static function (): void {
                fb_confirmationUrl('a', 'b');
            });
        });
    });
}
$runner->finish();
