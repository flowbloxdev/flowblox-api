<?php
declare(strict_types=1);
require_once __DIR__ . '/../api_bootstrap.php';
require_once __DIR__ . '/../helpers/admin_auth.php';
fb_requireAdminPermission('DELETE');
$accountId = fb_adminAccountId();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../helpers/account_erasure.php';
$counts = fb_eraseAccount($conn, $accountId);
if ($counts === null) {
    fb_adminError(404, 'Account not found');
}
echo json_encode(['deleted' => true, 'accountId' => $accountId, 'counts' => $counts]);
