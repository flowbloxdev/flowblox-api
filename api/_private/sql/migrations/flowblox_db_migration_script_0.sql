-- Additive and retry-safe on MySQL and MariaDB; DDL may commit implicitly.
SET @fb_download_sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'FbProject' AND COLUMN_NAME = 'DownloadCount'),
    'SELECT 1',
    'ALTER TABLE `FbProject` ADD COLUMN `DownloadCount` BIGINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE fb_download_statement FROM @fb_download_sql;
EXECUTE fb_download_statement;
DEALLOCATE PREPARE fb_download_statement;

SET @fb_download_sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'FbProjectVersion' AND COLUMN_NAME = 'DownloadCount'),
    'SELECT 1',
    'ALTER TABLE `FbProjectVersion` ADD COLUMN `DownloadCount` BIGINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE fb_download_statement FROM @fb_download_sql;
EXECUTE fb_download_statement;
DEALLOCATE PREPARE fb_download_statement;

SET @fb_download_sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Extension' AND COLUMN_NAME = 'DownloadCount'),
    'SELECT 1',
    'ALTER TABLE `Extension` ADD COLUMN `DownloadCount` BIGINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE fb_download_statement FROM @fb_download_sql;
EXECUTE fb_download_statement;
DEALLOCATE PREPARE fb_download_statement;

SET @fb_download_sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ExtensionVersion' AND COLUMN_NAME = 'DownloadCount'),
    'SELECT 1',
    'ALTER TABLE `ExtensionVersion` ADD COLUMN `DownloadCount` BIGINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE fb_download_statement FROM @fb_download_sql;
EXECUTE fb_download_statement;
DEALLOCATE PREPARE fb_download_statement;

