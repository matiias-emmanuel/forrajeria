<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_start();

if (!in_array($_SESSION['rol'] ?? '', ['ADMIN', 'LOCAL'], true)) {
    http_response_code(401);
    echo json_encode(['error' => 'Sesión no válida.']);
    exit;
}

try {
    $connection = db_try_connect();
    if (!$connection) {
        http_response_code(503);
        echo json_encode(['error' => 'Servidor de base de datos no disponible.']);
        exit;
    }
    $statement = $connection->prepare(
        'SELECT uuid, operation_type, table_name, status, created_at, synced_at
         FROM sync_log WHERE user_id=? ORDER BY created_at DESC LIMIT 30'
    );
    $userId = (int)($_SESSION['id_usuario'] ?? 0);
    $statement->bind_param('i', $userId);
    $statement->execute();
    $history = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();
    echo json_encode(['history' => $history], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $connection->close();
} catch (Throwable $exception) {
    http_response_code(503);
    echo json_encode(['error' => 'No se pudo consultar el historial de sincronización.']);
}