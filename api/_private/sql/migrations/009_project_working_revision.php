<?php
return static function (mysqli $conn): void {
    $column = $conn->query("SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'FbProject' AND COLUMN_NAME = 'Revision'")->fetch_assoc();
    if ($column === null) {
        $conn->query('ALTER TABLE FbProject ADD COLUMN Revision BIGINT NOT NULL DEFAULT 1');
    }
};
