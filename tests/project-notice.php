<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/support/TestRunner.php';
require_once __DIR__ . '/support/ArchiveFixture.php';
require_once __DIR__ . '/../api/helpers/project_notice.php';

$runner = new TestRunner();
$runner->run('project-notice/preserves-unicode-markdown-and-bom', static function (): void {
    $markdown = "# Setup\n\nGrüße **world**.\n\n- First\n- Second\n\n```php\n<script>alert(1)</script>\n```";
    $definition = json_encode(['Notice' => $markdown, 'Password' => 'Do not publish other project fields']);
    $archive = ArchiveFixture::create([
        'project_file.json' => "\xef\xbb\xbf" . $definition,
        'extension_file.json' => '{"Notice":"Do not publish extension content"}',
    ]);

    TestRunner::assertSame($markdown, fb_projectNoticeFromArchive($archive), 'Only the project notice is returned unchanged');
});
$runner->run('project-notice/missing-notice-is-empty', static function (): void {
    $archive = ArchiveFixture::create(['project_file.json' => '{}']);
    TestRunner::assertSame('', fb_projectNoticeFromArchive($archive), 'Missing notice is empty');
});
$runner->run('project-notice/rejects-malformed-zip', static function (): void {
    TestRunner::assertThrows(RuntimeException::class, static function (): void {
        fb_projectNoticeFromArchive('not a zip');
    });
});
$runner->run('project-notice/rejects-invalid-project-json', static function (): void {
    $archive = ArchiveFixture::create(['project_file.json' => '{bad json']);
    TestRunner::assertThrows(JsonException::class, static function () use ($archive): void {
        fb_projectNoticeFromArchive($archive);
    });
});
$runner->finish();
