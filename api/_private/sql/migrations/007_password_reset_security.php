<?php
return static function (mysqli $conn): void {
    $columns = [
        'PasswordResetExpiresAt' => 'DATETIME NULL',
        'PasswordResetAttempts' => 'INT NOT NULL DEFAULT 0',
    ];
    foreach ($columns as $name => $definition) {
        $check = $conn->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='FbUsers' AND COLUMN_NAME=?");
        $check->bind_param('s', $name);
        $check->execute();
        if (!$check->get_result()->fetch_row()) $conn->query("ALTER TABLE FbUsers ADD COLUMN $name $definition");
    }
};
