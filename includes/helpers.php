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

function repartirIngresoVenta(array $detalle, float $ingresoTotal): array
{
    $baseTotal = 0.0;
    foreach ($detalle as $linea) {
        $baseTotal += (float)$linea['cant'] * (float)$linea['precio'];
    }
    if (!$detalle || $baseTotal <= 0) {
        throw new InvalidArgumentException('No se puede distribuir el ingreso de una venta sin importes válidos.');
    }

    $ingresoTotal = round($ingresoTotal, 2);
    $ultimoIndice = array_key_last($detalle);
    $ingresos = [];
    $asignado = 0.0;
    foreach ($detalle as $indice => $linea) {
        $ingreso = $indice === $ultimoIndice
            ? round($ingresoTotal - $asignado, 2)
            : round($ingresoTotal * ((float)$linea['cant'] * (float)$linea['precio']) / $baseTotal, 2);
        $ingresos[$indice] = $ingreso;
        $asignado += $ingreso;
    }

    return $ingresos;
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