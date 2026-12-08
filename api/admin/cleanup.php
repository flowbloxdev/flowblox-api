<?php
declare(strict_types=1);
require_once __DIR__ . '/../api_bootstrap.php';
require_once __DIR__ . '/../helpers/admin_auth.php';
fb_requireAdminPermission('POST');
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../helpers/maintenance.php';
echo json_encode(fb_runMaintenance($conn));
