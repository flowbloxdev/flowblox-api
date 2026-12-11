<?php
return static function (mysqli $conn): void {
    $column = $conn->query("SELECT DATETIME_PRECISION FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'FbProject' AND COLUMN_NAME = 'UpdatedAt'")->fetch_assoc();
    if ($column === null) throw new RuntimeException('FbProject.UpdatedAt is missing');
    if ((int)$column['DATETIME_PRECISION'] !== 6) {
        $conn->query('ALTER TABLE FbProject MODIFY COLUMN UpdatedAt DATETIME(6) NOT NULL');
    }
};
