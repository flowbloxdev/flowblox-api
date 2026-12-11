<?php
declare(strict_types=1);

/** Caller owns the transaction; keep this lock until content, metadata and dependencies are committed. */
function fb_lockProjectRevision(mysqli $conn, string $guid): ?array
{
    $statement = $conn->prepare('SELECT ProjectID, CreatedBy, UpdatedAt, Revision FROM FbProject WHERE Guid = ? FOR UPDATE');
    $statement->bind_param('s', $guid);
    $statement->execute();
    return $statement->get_result()->fetch_assoc();
}

/** Revision is the working concurrency token; UpdatedAt remains display metadata. */
function fb_nextProjectRevision(int $previous): int
{
    if ($previous < 1 || $previous === PHP_INT_MAX) {
        throw new RuntimeException('Project revision is invalid or exhausted');
    }
    return $previous + 1;
}
