<?php
declare(strict_types=1);

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES);
}

function fmon($value): string
{
    return '$ ' . number_format((float)$value, 2, ',', '.');
}

function fcant($value): string
{
    return number_format((float)$value, 2, ',', '.');
}

function run(mysqli $connection, string $sql, string $types = '', array $params = []): mysqli_result|bool
{
    $statement = $connection->prepare($sql);
    if ($types !== '') {
        $statement->bind_param($types, ...$params);
    }
    $statement->execute();
    return $statement->get_result();
}

// CAMBIO: persistir el log de sincronización contra la tabla definida en offline/schema.sql.
function logSyncOperation(
    string $uuid,
    string $operationType,
    string $status,
    mysqli $connection,
    string $tableName,
    int $userId,
    string $payloadHash
): void {
    $statement = $connection->prepare(
        "INSERT INTO sync_log (uuid, user_id, operation_type, table_name, status, payload_hash, synced_at)
         VALUES (?, ?, ?, ?, ?, ?, IF(?='synced', CURRENT_TIMESTAMP, NULL))
         ON DUPLICATE KEY UPDATE status=VALUES(status),
             synced_at=IF(VALUES(status)='synced', CURRENT_TIMESTAMP, NULL)"
    );
    $statement->bind_param(
        'sisssss',
        $uuid,
        $userId,
        $operationType,
        $tableName,
        $status,
        $payloadHash,
        $status
    );
    $statement->execute();
    $statement->close();
}