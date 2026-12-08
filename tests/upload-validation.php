<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/support/TestRunner.php';
require_once __DIR__ . '/support/ArchiveFixture.php';
require_once __DIR__ . '/../api/helpers/virus_scan_helper.php';

$runner = new TestRunner();
$verdicts = [
    'accepts-completed-undetected-results' => [['malicious' => 0, 'suspicious' => 0, 'undetected' => 40], true, null],
    'blocks-malicious-results' => [['malicious' => 1, 'suspicious' => 0, 'undetected' => 40], false, 400],
    'blocks-suspicious-results' => [['malicious' => 0, 'suspicious' => 1, 'undetected' => 40], false, 400],
    'rejects-missing-statistics' => [null, false, 502],
    'rejects-empty-statistics' => [[], false, 502],
    'rejects-no-completed-results' => [['malicious' => 0, 'suspicious' => 0, 'undetected' => 0], false, 502],
    'rejects-negative-counts' => [['malicious' => -1, 'suspicious' => 0, 'undetected' => 4], false, 502],
    'rejects-string-counts' => [['malicious' => '0', 'suspicious' => 0, 'undetected' => 4], false, 502],
];
foreach ($verdicts as $name => [$statistics, $allowed, $status]) {
    $runner->run('upload-verdict/' . $name, static function () use ($statistics, $allowed, $status): void {
        $result = fb_virusTotalCompletedVerdict($statistics);

        TestRunner::assertSame($allowed, $result['ok'], 'Upload decision must match the completed verdict');
        if (!$allowed) TestRunner::assertSame($status, $result['status'], 'Rejected verdict must return the expected status');
    });
}

$runner->run('upload-archive/accepts-safe-relative-path', static function (): void {
    $archive = ArchiveFixture::create(['project_file.json' => '{}']);
    fb_validateUploadArchive($archive);
});
$unsafePaths = [
    'parent-traversal' => '../project_file.json',
    'absolute-unix-path' => '/etc/file',
    'absolute-windows-path' => 'C:/file',
    'nested-traversal' => 'folder/../file',
];
foreach ($unsafePaths as $name => $path) {
    $runner->run('upload-archive/rejects-' . $name, static function () use ($path): void {
        $archive = ArchiveFixture::create([$path => '{}']);
        TestRunner::assertThrows(InvalidArgumentException::class, static function () use ($archive): void {
            fb_validateUploadArchive($archive);
        });
    });
}
$runner->run('upload-archive/rejects-malformed-directory', static function (): void {
    TestRunner::assertThrows(InvalidArgumentException::class, static function (): void {
        fb_validateUploadArchive("PK\x03\x04invalid");
    });
});
$runner->finish();
