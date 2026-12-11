<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
session_start();

// Se llama en cualquier validacion o resultado de sincronizacion CRUD; escribe el JSON, establece
// el status HTTP indicado y corta inmediatamente el procesamiento de la solicitud.
function syncResponse(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    syncResponse(405, ['error' => 'Método no permitido.']);
}
if (($_SESSION['rol'] ?? '') !== 'ADMIN' || empty($_SESSION['id_usuario'])) {
    syncResponse(401, ['error' => 'Se requiere una sesión de administrador activa.']);
}
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($csrf) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
    syncResponse(403, ['error' => 'Token CSRF inválido o sesión expirada.']);
}

// Límite sencillo por sesión: 30 lotes por minuto.
$now = time();
$window = $_SESSION['offline_sync_rate'] ?? ['start' => $now, 'count' => 0];
if ($now - (int)$window['start'] >= 60) {
    $window = ['start' => $now, 'count' => 0];
}
$window['count']++;
$_SESSION['offline_sync_rate'] = $window;
if ($window['count'] > 30) {
    header('Retry-After: 60');
    syncResponse(429, ['error' => 'Demasiadas solicitudes. Reintentá en un minuto.']);
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false || strlen($rawBody) > 262144) {
    syncResponse(413, ['error' => 'El lote supera el tamaño permitido.']);
}
$request = json_decode($rawBody, true);
$operations = $request['operations'] ?? null;
if (!is_array($operations) || count($operations) < 1 || count($operations) > 50) {
    syncResponse(400, ['error' => 'Se requiere un lote de entre 1 y 50 operaciones.']);
}

$connection = db_try_connect();
if (!$connection) {
    syncResponse(503, ['error' => 'Servidor de base de datos no disponible.']);
}
$results = [];
$userId = (int)$_SESSION['id_usuario'];

// Se ejecuta al insertar o actualizar un producto; usa id_unidad si viene en la cola nueva y, si solo
// existe la unidad legacy por nombre o simbolo, busca su ID en la base antes de aplicar el cambio.
function syncUnitId(mysqli $connection, array $data): int
{
    if (array_key_exists('id_unidad', $data)) {
        $unitId = filter_var($data['id_unidad'], FILTER_VALIDATE_INT);
        if ($unitId === false || $unitId <= 0) throw new DomainException('La unidad de medida no es válida.');
        $unit = $connection->prepare('SELECT id_unidad FROM unidades_medida WHERE id_unidad=?');
        $unit->bind_param('i', $unitId);
    } else {
        $legacy = strtoupper(trim((string)($data['unidad_medida'] ?? 'UNIDAD')));
        $symbols = ['UNIDAD' => 'UN', 'KILOGRAMO' => 'KG', 'GRAMO' => 'G', 'LITRO' => 'LT'];
        $symbol = $symbols[$legacy] ?? $legacy;
        $unit = $connection->prepare('SELECT id_unidad FROM unidades_medida WHERE simbolo=? OR nombre=? LIMIT 1');
        $unit->bind_param('ss', $symbol, $legacy);
    }
    $unit->execute();
    $row = $unit->get_result()->fetch_assoc();
    $unit->close();
    if (!$row) throw new DomainException('La unidad de medida no existe.');
    return (int)$row['id_unidad'];
}

foreach ($operations as $operation) {
    $uuid = is_array($operation) ? ($operation['uuid'] ?? '') : '';
    if (!is_string($uuid) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid)) {
        $results[] = ['uuid' => null, 'status' => 'failed', 'retryable' => false, 'error' => 'UUID inválido.'];
        continue;
    }

    $type = strtoupper((string)($operation['type'] ?? ''));
    $entity = (string)($operation['table'] ?? '');
    $data = $operation['data'] ?? null;
    $timestamp = $operation['timestamp'] ?? '';
    if (!in_array($type, ['INSERT', 'UPDATE', 'DELETE'], true) || $entity !== 'productos' || !is_array($data) || !is_string($timestamp)) {
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => 'Operación no admitida.'];
        continue;
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/', $timestamp)) {
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => 'Timestamp ISO 8601 inválido.'];
        continue;
    }
    try {
        $localTime = new DateTimeImmutable($timestamp);
        $localTime = $localTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        if ($localTime > (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+5 minutes')->format('Y-m-d H:i:s.u')) {
            throw new DomainException('Timestamp futuro fuera del margen permitido.');
        }
    } catch (DomainException $exception) {
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => $exception->getMessage()];
        continue;
    } catch (Throwable $exception) {
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => 'Timestamp inválido.'];
        continue;
    }
    $payloadHash = hash('sha256', json_encode([
        'type' => $type,
        'table' => $entity,
        'data' => $data,
        'timestamp' => $timestamp,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));

    try {
        $connection->begin_transaction();
        $duplicate = $connection->prepare('SELECT status, payload_hash, user_id, operation_type, table_name FROM sync_log WHERE uuid=? FOR UPDATE');
        $duplicate->bind_param('s', $uuid);
        $duplicate->execute();
        $existing = $duplicate->get_result()->fetch_assoc();
        $duplicate->close();
        if ($existing && (!hash_equals((string)$existing['payload_hash'], $payloadHash)
            || (int)$existing['user_id'] !== $userId
            || $existing['operation_type'] !== $type
            || $existing['table_name'] !== $entity)) {
            $connection->commit();
            $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => 'El UUID ya está asociado a otra operación.'];
            continue;
        }
        if (($existing['status'] ?? '') === 'synced') {
            $connection->commit();
            $results[] = ['uuid' => $uuid, 'status' => 'synced', 'duplicate' => true];
            continue;
        }

        logSyncOperation($uuid, $type, 'processing', $connection, $entity, $userId, $payloadHash);
        $recordId = (int)($data['id_producto'] ?? 0);
        if ($type !== 'INSERT' && $recordId <= 0) {
            throw new DomainException('Se requiere id_producto para actualizar o eliminar.');
        }

        if ($type !== 'INSERT') {
            $productCheck = $connection->prepare('SELECT id_producto FROM productos WHERE id_producto=?');
            $productCheck->bind_param('i', $recordId);
            $productCheck->execute();
            $productExists = $productCheck->get_result()->fetch_assoc();
            $productCheck->close();
            if (!$productExists) {
                throw new DomainException('Producto inexistente.');
            }

            $versionQuery = $connection->prepare('SELECT modified_at FROM sync_versions WHERE entity_name=? AND record_id=? FOR UPDATE');
            $versionQuery->bind_param('si', $entity, $recordId);
            $versionQuery->execute();
            $version = $versionQuery->get_result()->fetch_assoc();
            $versionQuery->close();
            if ($version && strcmp($localTime, (string)$version['modified_at']) <= 0) {
                logSyncOperation($uuid, $type, 'conflict', $connection, $entity, $userId, $payloadHash);
                $connection->commit();
                $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'conflict' => true, 'error' => 'Existe una versión más reciente en el servidor.'];
                continue;
            }
        }

        if ($type === 'INSERT') {
            $name = trim((string)($data['nombre'] ?? ''));
            $code = isset($data['codigo_barra']) ? trim((string)$data['codigo_barra']) : (isset($data['codigo']) ? trim((string)$data['codigo']) : null);
            $cost = filter_var($data['precio_costo'] ?? null, FILTER_VALIDATE_FLOAT);
            $price = filter_var($data['precio_venta'] ?? null, FILTER_VALIDATE_FLOAT);
            $minimum = filter_var($data['stock_minimo'] ?? 5, FILTER_VALIDATE_FLOAT);
            if ($name === '' || strlen($name) > 100 || strlen((string)$code) > 50 || $cost === false || $price === false || $minimum === false || $cost < 0 || $price <= 0 || $price < $cost || $minimum < 0) {
                throw new DomainException('Datos de producto inválidos.');
            }
            $unitId = syncUnitId($connection, $data);
            $insert = $connection->prepare('INSERT INTO productos (nombre, codigo_barra, id_unidad, precio_costo, precio_venta, stock_minimo) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->bind_param('ssiddd', $name, $code, $unitId, $cost, $price, $minimum);
            $insert->execute();
            $recordId = (int)$connection->insert_id;
            $insert->close();
        } elseif ($type === 'UPDATE') {
            $name = trim((string)($data['nombre'] ?? ''));
            $code = isset($data['codigo_barra']) ? trim((string)$data['codigo_barra']) : (isset($data['codigo']) ? trim((string)$data['codigo']) : null);
            $cost = filter_var($data['precio_costo'] ?? null, FILTER_VALIDATE_FLOAT);
            $price = filter_var($data['precio_venta'] ?? null, FILTER_VALIDATE_FLOAT);
            $minimum = filter_var($data['stock_minimo'] ?? 5, FILTER_VALIDATE_FLOAT);
            if ($name === '' || strlen($name) > 100 || strlen((string)$code) > 50 || $cost === false || $price === false || $minimum === false || $cost < 0 || $price <= 0 || $price < $cost || $minimum < 0) {
                throw new DomainException('Datos de producto inválidos.');
            }
            $unitId = syncUnitId($connection, $data);
            $update = $connection->prepare('UPDATE productos SET nombre=?, codigo_barra=?, id_unidad=?, precio_costo=?, precio_venta=?, stock_minimo=? WHERE id_producto=?');
            $update->bind_param('ssidddi', $name, $code, $unitId, $cost, $price, $minimum, $recordId);
            $update->execute();
            if ($update->affected_rows < 0) {
                throw new RuntimeException('No se pudo actualizar el producto.');
            }
            $update->close();
        } else {
            $delete = $connection->prepare('UPDATE productos SET activo=0 WHERE id_producto=?');
            $delete->bind_param('i', $recordId);
            $delete->execute();
            if ($delete->affected_rows === 0) {
                $delete->close();
                throw new DomainException('Producto inexistente o ya inactivo.');
            }
            $delete->close();
        }

        $versionWrite = $connection->prepare(
            'INSERT INTO sync_versions (entity_name, record_id, modified_at, user_id) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE modified_at=VALUES(modified_at), user_id=VALUES(user_id)'
        );
        $versionWrite->bind_param('sisi', $entity, $recordId, $localTime, $userId);
        $versionWrite->execute();
        $versionWrite->close();
        logSyncOperation($uuid, $type, 'synced', $connection, $entity, $userId, $payloadHash);
        $connection->commit();
        $results[] = ['uuid' => $uuid, 'status' => 'synced', 'record_id' => $recordId];
    } catch (DomainException $exception) {
        $connection->rollback();
        try {
            logSyncOperation($uuid, $type, 'failed', $connection, $entity, $userId, $payloadHash);
        } catch (Throwable $ignored) {
        }
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => $exception->getMessage()];
    } catch (Throwable $exception) {
        $connection->rollback();
        try {
            logSyncOperation($uuid, $type, 'failed', $connection, $entity, $userId, $payloadHash);
        } catch (Throwable $ignored) {
        }
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => true, 'error' => 'Error temporal al aplicar la operación.'];
    }
}

$connection->close();
syncResponse(200, ['results' => $results]);