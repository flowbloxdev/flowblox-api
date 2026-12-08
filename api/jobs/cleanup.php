<?php
declare(strict_types=1);
require_once __DIR__ . '/../helpers/account_erasure.php';
require_once __DIR__ . '/../helpers/rate_limiter.php';
require_once __DIR__ . '/log.php';

/** Earliest thresholds: seven days after expiry; thirty days unconfirmed. */
function fb_runMaintenance(mysqli $connection): array
{
    $lockName = 'flowblox_cleanup_' . sha1((string) $connection->query('SELECT DATABASE()')->fetch_row()[0]);
    $lock = $connection->prepare('SELECT GET_LOCK(?, 0)');
    $lock->bind_param('s', $lockName);
    $lock->execute();
    if ((int) $lock->get_result()->fetch_row()[0] !== 1) {
        return ['ran' => false, 'reason' => 'already_running'];
    }
    $started = false;
    $counts = [];
    try {
        $state = $connection->query("SELECT LastSuccessAt, LastSuccessAt > DATE_SUB(NOW(), INTERVAL 24 HOUR) AS RecentSuccess,
            LastAttemptAt > DATE_SUB(NOW(), INTERVAL 5 MINUTE) AS RecentAttempt
            FROM FbMaintenanceState WHERE JobName = 'retention'")->fetch_assoc();
        if ($state && (int) $state['RecentSuccess']) {
            return ['ran' => false, 'reason' => 'not_due', 'lastSuccessAt' => $state['LastSuccessAt']];
        }
        if ($state && (int) $state['RecentAttempt']) {
            return ['ran' => false, 'reason' => 'retry_later'];
        }
        $connection->query("INSERT INTO FbMaintenanceState (JobName, LastAttemptAt) VALUES ('retention', NOW())
            ON DUPLICATE KEY UPDATE LastAttemptAt = NOW()");
        $started = true;
        $counts = [];
        $connection->query('DELETE FROM Sessions WHERE expires_at < DATE_SUB(NOW(), INTERVAL 7 DAY)
            OR (expires_at IS NULL AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)) LIMIT 5000');
        $counts['sessions'] = $connection->affected_rows;
        $connection->query('DELETE FROM Captchas WHERE created_at < DATE_SUB(DATE_SUB(NOW(), INTERVAL 7 DAY), INTERVAL 5 MINUTE) LIMIT 5000');
        $counts['captchas'] = $connection->affected_rows;
        $accounts = $connection->query("SELECT UserID FROM FbUsers WHERE Status = 'Created'
            AND CreatedAt < DATE_SUB(NOW(), INTERVAL 30 DAY) ORDER BY UserID LIMIT 50")->fetch_all(MYSQLI_ASSOC);
        $counts['unconfirmedAccounts'] = 0;
        foreach ($accounts as $account) {
            // Recheck status and age under the account lock, so a concurrent
            // confirmation cannot cause a newly confirmed account to be erased.
            $erased = fb_eraseAccount($connection, (int) $account['UserID'], true);
            if ($erased !== null) {
                $counts['unconfirmedAccounts']++;
                $counts['sessions'] += $erased['sessions'];
            }
        }
        $counts['rateLimitFiles'] = fb_purgeOldRateLimitFiles(rl_storageDirectory());
        $pending = (bool) $connection->query("SELECT EXISTS(SELECT 1 FROM Sessions WHERE expires_at < DATE_SUB(NOW(), INTERVAL 7 DAY)
            OR (expires_at IS NULL AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)))
            OR EXISTS(SELECT 1 FROM Captchas WHERE created_at < DATE_SUB(DATE_SUB(NOW(), INTERVAL 7 DAY), INTERVAL 5 MINUTE))
            OR EXISTS(SELECT 1 FROM FbUsers WHERE Status = 'Created' AND CreatedAt < DATE_SUB(NOW(), INTERVAL 30 DAY)) AS Pending")->fetch_row()[0];
        $logged = fb_apiJobLog(['status' => $pending ? 'incomplete' : 'completed', 'counts' => $counts]);
        if (!$pending && $logged) {
            $connection->query("UPDATE FbMaintenanceState SET LastSuccessAt = NOW() WHERE JobName = 'retention'");
        }
        return ['ran' => true, 'complete' => !$pending && $logged, 'counts' => $counts, 'logWritten' => $logged];
    } catch (Throwable $error) {
        if ($started) {
            fb_apiJobLog(['status' => 'failed', 'counts' => $counts]);
        }
        throw $error;
    } finally {
        $release = $connection->prepare('SELECT RELEASE_LOCK(?)');
        $release->bind_param('s', $lockName);
        $release->execute();
    }
}

function fb_purgeOldRateLimitFiles(string $directory): int
{
    if (!is_dir($directory)) {
        return 0;
    }
    $deleted = 0;
    $cutoff = time() - 7 * 86400;
    $iterator = new DirectoryIterator($directory);
    foreach ($iterator as $entry) {
        if (!$entry->isFile() || $entry->isLink() || !preg_match('/^[a-f0-9]{64}\.json$/D', $entry->getFilename()) || $entry->getMTime() >= $cutoff) {
            continue;
        }
        $file = $entry->getPathname();
        $handle = @fopen($file, 'r+');
        if ($handle === false) {
            continue;
        }
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            $stat = fstat($handle);
            if ($stat && $stat['mtime'] < $cutoff && @unlink($file)) {
                $deleted++;
            }
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
    return $deleted;
}

function fb_maybeRunDailyMaintenance(mysqli $connection): void
{
    if (getenv('FLOWBLOX_AUTO_MAINTENANCE') === '0') {
        return;
    }
    try {
        fb_runMaintenance($connection);
    } catch (Throwable $error) {
        // Cleanup failure must not break normal API calls or reveal account data.
        error_log('FlowBlox retention maintenance failed; inspect database configuration and schema.');
    }
}
