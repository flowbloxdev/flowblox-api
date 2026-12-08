<?php
declare(strict_types=1);

/** Irreversible owner-authorised erasure, including released extensions and ID. */
function fb_eraseAccount(mysqli $connection, int $accountId, bool $onlyStaleUnconfirmed = false): ?array
{
    $connection->begin_transaction();
    try {
        $statement = $connection->prepare("SELECT UserID, Status, CreatedAt < DATE_SUB(NOW(), INTERVAL 30 DAY) AS Stale FROM FbUsers WHERE UserID = ? FOR UPDATE");
        $statement->bind_param('i', $accountId);
        $statement->execute();
        $account = $statement->get_result()->fetch_assoc();
        if (!$account || ($onlyStaleUnconfirmed && ($account['Status'] !== 'Created' || !(int) $account['Stale']))) {
            $connection->rollback();
            return null;
        }
        // Lock the parent rows before deleting dependants. FK checks also block
        // concurrent inserts referring to this account while erasure is running.
        foreach (['SELECT ProjectID FROM FbProject WHERE CreatedBy = ? FOR UPDATE',
                  'SELECT ExtensionID FROM Extension WHERE CreatedBy = ? FOR UPDATE'] as $sql) {
            $statement = $connection->prepare($sql);
            $statement->bind_param('i', $accountId);
            $statement->execute();
            $statement->get_result()->fetch_all();
        }
        $deletions = [
            'extensionDependencyLinks' => ['DELETE d FROM ExtensionVersionDependency d
                JOIN ExtensionVersion v ON v.VersionID = d.ExtensionVersionID
                JOIN Extension source ON source.ExtensionID = v.ExtensionID
                JOIN Extension target ON target.ExtensionID = d.DependentExtensionID
                WHERE source.CreatedBy = ? OR target.CreatedBy = ?', true],
            'extensionVersions' => ['DELETE v FROM ExtensionVersion v JOIN Extension e ON e.ExtensionID = v.ExtensionID WHERE e.CreatedBy = ?', false],
            'extensions' => ['DELETE FROM Extension WHERE CreatedBy = ?', false],
            'projectVersions' => ['DELETE v FROM FbProjectVersion v JOIN FbProject p ON p.ProjectID = v.ProjectID WHERE p.CreatedBy = ? OR v.CreatedBy = ?', true],
            'projects' => ['DELETE FROM FbProject WHERE CreatedBy = ?', false],
            'sessions' => ['DELETE FROM Sessions WHERE user_id = ?', false],
            'accounts' => ['DELETE FROM FbUsers WHERE UserID = ?', false],
        ];
        $counts = [];
        foreach ($deletions as $name => [$sql, $twice]) {
            $statement = $connection->prepare($sql);
            if ($twice) {
                $statement->bind_param('ii', $accountId, $accountId);
            } else {
                $statement->bind_param('i', $accountId);
            }
            $statement->execute();
            $counts[$name] = $statement->affected_rows;
        }
        $connection->commit();
        return $counts;
    } catch (Throwable $error) {
        $connection->rollback();
        throw $error;
    }
}
