<?php
declare(strict_types=1);

/** Build synthetic ZIPs without extracting any filesystem content. */
final class ArchiveFixture
{
    public static function create(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'flowblox-archive-test-');
        $archive = new ZipArchive();
        $opened = false;
        try {
            $opened = $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;
            if (!$opened) throw new RuntimeException('Cannot create archive fixture');
            foreach ($entries as $name => $content) $archive->addFromString($name, $content);
            $archive->close();
            $opened = false;
            return file_get_contents($path);
        } finally {
            if ($opened) $archive->close();
            unlink($path);
        }
    }
}
