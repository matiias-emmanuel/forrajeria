<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
session_start();

// Se llama al validar o finalizar la sincronizacion de ventas; devuelve el cuerpo JSON con el status
// indicado y detiene la ejecucion para no continuar procesando una solicitud rechazada.
function salesSyncResponse(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Se usa al validar cantidades, precios y bases de cada linea y medio de pago; acepta un numero positivo
// finito y devuelve null cuando el valor no puede convertirse o es cero o negativo.
function salePositiveNumber($value): ?float
{
    if (!is_numeric($value)) {
        return null;
    }
    $number = (float)$value;
    return is_finite($number) && $number > 0 ? $number : null;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    salesSyncResponse(405, ['error' => 'Método no permitido.']);
}
if (($_SESSION['rol'] ?? '') !== 'LOCAL' || empty($_SESSION['id_usuario']) || empty($_SESSION['id_sucursal'])) {
    salesSyncResponse(401, ['error' => 'Se requiere una sesión local activa.']);
}
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!is_string($csrf) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $csrf)) {
    salesSyncResponse(403, ['error' => 'Token CSRF inválido o sesión expirada.']);
}

$now = time();
$window = $_SESSION['offline_sales_rate'] ?? ['start' => $now, 'count' => 0];
if ($now - (int)$window['start'] >= 60) {
    $window = ['start' => $now, 'count' => 0];
}
$window['count']++;
$_SESSION['offline_sales_rate'] = $window;
if ($window['count'] > 30) {
    header('Retry-After: 60');
    salesSyncResponse(429, ['error' => 'Demasiadas solicitudes. Reintentá en un minuto.']);
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false || strlen($rawBody) > 262144) {
    salesSyncResponse(413, ['error' => 'El lote supera el tamaño permitido.']);
}
$request = json_decode($rawBody, true);
$sales = is_array($request) ? ($request['sales'] ?? null) : null;
if (!is_array($sales) || count($sales) < 1 || count($sales) > 20) {
    salesSyncResponse(400, ['error' => 'Se requiere un lote de entre 1 y 20 ventas.']);
}

$connection = db_try_connect();
if (!$connection) {
    salesSyncResponse(503, ['error' => 'Servidor de base de datos no disponible.']);
}
$syncLog = $connection->query("SELECT COUNT(*) total FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sync_log'")->fetch_assoc();
if ((int)$syncLog['total'] !== 1) {
    $connection->close();
    salesSyncResponse(503, ['error' => 'Falta instalar offline/schema.sql para habilitar la sincronización.']);
}
$stockTriggers = $connection->query("SELECT COUNT(*) total FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='movimientos_stock'
    AND TRIGGER_NAME IN ('trg_movimientos_stock_insert','trg_movimientos_stock_update','trg_movimientos_stock_delete')")
    ->fetch_assoc();
if ((int)$stockTriggers['total'] !== 3) {
    $connection->close();
    salesSyncResponse(503, ['error' => 'No se pudo sincronizar la venta porque el stock no pudo actualizarse. Contactá al administrador del sistema.']);
}
$results = [];
$userId = (int)$_SESSION['id_usuario'];
$branchId = (int)$_SESSION['id_sucursal'];

foreach ($sales as $queuedSale) {
    $uuid = is_array($queuedSale) ? ($queuedSale['uuid'] ?? '') : '';
    if (!is_string($uuid) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid)) {
        $results[] = ['uuid' => null, 'status' => 'failed', 'retryable' => false, 'error' => 'UUID inválido.'];
        continue;
    }

    $createdAt = $queuedSale['createdAt'] ?? '';
    $sale = $queuedSale['sale'] ?? null;
    if (!is_string($createdAt) || !is_array($sale)) {
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => 'Datos de venta inválidos.'];
        continue;
    }
    try {
        $payloadHash = hash('sha256', json_encode(
            ['createdAt' => $createdAt, 'sale' => $sale],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        ));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/', $createdAt)) {
            throw new DomainException('Fecha de venta inválida.');
        }
        $saleTime = new DateTimeImmutable($createdAt);
        $utcSaleTime = $saleTime->setTimezone(new DateTimeZone('UTC'));
        if ($utcSaleTime > (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+5 minutes')) {
            throw new DomainException('La fecha de venta está fuera del margen permitido.');
        }
        $databaseSaleTime = $saleTime->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');

        $saleBranchId = filter_var($sale['branchId'] ?? null, FILTER_VALIDATE_INT);
        $cashId = filter_var($sale['cashRegisterId'] ?? null, FILTER_VALIDATE_INT);
        $lines = $sale['lines'] ?? null;
        $payments = $sale['payments'] ?? null;
        if ($saleBranchId !== $branchId || $cashId === false || $cashId <= 0 ||
            !is_array($lines) || count($lines) < 1 || count($lines) > 100 ||
            !is_array($payments) || count($payments) < 1 || count($payments) > 10) {
            throw new DomainException('La sucursal, caja o el detalle de la venta no son válidos.');
        }

        $connection->begin_transaction();
        $duplicate = $connection->prepare('SELECT status, payload_hash, user_id, operation_type, table_name
            FROM sync_log WHERE uuid=? FOR UPDATE');
        $duplicate->bind_param('s', $uuid);
        $duplicate->execute();
        $existing = $duplicate->get_result()->fetch_assoc();
        $duplicate->close();
        if ($existing && (!hash_equals((string)$existing['payload_hash'], $payloadHash)
            || (int)$existing['user_id'] !== $userId
            || $existing['operation_type'] !== 'SALE'
            || $existing['table_name'] !== 'ventas')) {
            $connection->commit();
            $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => 'El UUID ya está asociado a otra operación.'];
            continue;
        }
        if (($existing['status'] ?? '') === 'synced') {
            $connection->commit();
            $results[] = ['uuid' => $uuid, 'status' => 'synced', 'duplicate' => true];
            continue;
        }

        logSyncOperation($uuid, 'SALE', 'processing', $connection, 'ventas', $userId, $payloadHash);

        $cash = run($connection, "SELECT c.id_cierre FROM cierre_caja c
            JOIN estados_cierre ec ON ec.id_estado=c.id_estado
            WHERE c.id_cierre=? AND c.id_sucursal=? AND ec.nombre='ABIERTA' FOR UPDATE",
            'ii', [$cashId, $branchId])->fetch_assoc();
        if (!$cash) {
            logSyncOperation($uuid, 'SALE', 'conflict', $connection, 'ventas', $userId, $payloadHash);
            $connection->commit();
            $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'conflict' => true, 'error' => 'La caja asociada a esta venta ya no está abierta. La venta quedó guardada para revisión.'];
            continue;
        }

        $quantities = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new DomainException('El detalle de la venta no es válido.');
            }
            $productId = filter_var($line['id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = salePositiveNumber($line['quantity'] ?? null);
            $unitPrice = salePositiveNumber($line['unitPrice'] ?? null);
            $unitCostInput = $line['unitCost'] ?? null;
            if ($productId === false || $productId <= 0 || $quantity === null || $unitPrice === null
                || !is_numeric($unitCostInput) || !is_finite((float)$unitCostInput) || (float)$unitCostInput < 0) {
                throw new DomainException('El detalle de la venta contiene cantidades, precios o costos inválidos.');
            }
            $unitCost = (float)$unitCostInput;
            if (isset($quantities[$productId]) && (
                round($quantities[$productId]['unitPrice'], 2) !== round($unitPrice, 2)
                || round($quantities[$productId]['unitCost'], 2) !== round($unitCost, 2)
            )) {
                throw new DomainException('Un producto aparece con más de un precio o costo en la venta.');
            }
            if (!isset($quantities[$productId])) {
                $quantities[$productId] = [
                    'quantity' => 0.0, 'unitPrice' => $unitPrice, 'unitCost' => $unitCost
                ];
            }
            $quantities[$productId]['quantity'] += $quantity;
        }
        ksort($quantities, SORT_NUMERIC);

        $subtotal = 0.0;
        $details = [];
        foreach ($quantities as $productId => $line) {
            $product = run($connection, 'SELECT p.id_producto, p.nombre, p.precio_costo, p.precio_venta, p.activo, um.simbolo,
                    COALESCE(s.cantidad,0) AS stock
                FROM productos p
                JOIN unidades_medida um ON um.id_unidad=p.id_unidad
                LEFT JOIN stock s ON s.id_sucursal=? AND s.id_producto=p.id_producto
                WHERE p.id_producto=? FOR UPDATE', 'ii', [$branchId, $productId])->fetch_assoc();
            if (!$product || !(int)$product['activo']) {
                throw new DomainException('Uno de los productos de la venta ya no está activo.');
            }
            if (round((float)$product['precio_venta'], 2) !== round($line['unitPrice'], 2)) {
                logSyncOperation($uuid, 'SALE', 'conflict', $connection, 'ventas', $userId, $payloadHash);
                $connection->commit();
                $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'conflict' => true, 'error' => 'Cambió el precio de ' . $product['nombre'] . '. La venta quedó guardada para revisión.'];
                continue 2;
            }
            if (round((float)$product['precio_costo'], 2) !== round($line['unitCost'], 2)) {
                logSyncOperation($uuid, 'SALE', 'conflict', $connection, 'ventas', $userId, $payloadHash);
                $connection->commit();
                $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'conflict' => true, 'error' => 'Cambió el costo de ' . $product['nombre'] . '. La venta quedó guardada para revisión.'];
                continue 2;
            }
            if (!in_array($product['simbolo'], ['KG', 'G', 'LT'], true) &&
                abs($line['quantity'] - floor($line['quantity'])) > 0.0001) {
                throw new DomainException($product['nombre'] . ': las unidades no se venden fraccionadas.');
            }
            if ($line['quantity'] > (float)$product['stock']) {
                logSyncOperation($uuid, 'SALE', 'conflict', $connection, 'ventas', $userId, $payloadHash);
                $connection->commit();
                $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'conflict' => true, 'error' => 'Stock insuficiente de ' . $product['nombre'] . '. La venta quedó guardada para revisión.'];
                continue 2;
            }
            $price = (float)$product['precio_venta'];
            $subtotal += $line['quantity'] * $price;
            $details[] = [
                'pid' => (int)$productId, 'cant' => $line['quantity'],
                'precio' => $price, 'costo' => (float)$product['precio_costo']
            ];
        }
        $subtotal = round($subtotal, 2);

        $paymentTotal = 0.0;
        $paymentDetails = [];
        $usedMethods = [];
        foreach ($payments as $payment) {
            if (!is_array($payment)) {
                throw new DomainException('Un medio de pago no es válido.');
            }
            $methodId = filter_var($payment['id'] ?? null, FILTER_VALIDATE_INT);
            $base = salePositiveNumber($payment['base'] ?? null);
            if ($methodId === false || $methodId <= 0 || $base === null || isset($usedMethods[$methodId])) {
                throw new DomainException('Un medio de pago es inválido o está repetido.');
            }
            $method = run($connection, 'SELECT nombre, activa
                FROM formas_pago WHERE id_forma_pago=? FOR UPDATE', 'i', [$methodId])->fetch_assoc();
            if (!$method || !(int)$method['activa']) {
                throw new DomainException('Uno de los medios de pago ya no está activo.');
            }
            $installments = filter_var($payment['cantidad_cuotas'] ?? 1, FILTER_VALIDATE_INT);
            if ($installments === false || $installments < 1 || $installments > 24) {
                throw new DomainException('La cantidad de cuotas debe estar entre 1 y 24.');
            }
            $plan = run($connection, 'SELECT recargo, descuento FROM formas_pago_cuotas
                WHERE id_forma_pago=? AND cantidad_cuotas=?', 'ii', [$methodId, $installments])->fetch_assoc();
            if (!$plan) {
                throw new DomainException('La cantidad de cuotas ya no está configurada para este medio de pago.');
            }
            $recargo = (float)$plan['recargo'];
            $descuento = (float)$plan['descuento'];
            if (array_key_exists('recargo_porcentaje', $payment) || array_key_exists('descuento_porcentaje', $payment)) {
                $recargoEnCola = $payment['recargo_porcentaje'] ?? null;
                $descuentoEnCola = $payment['descuento_porcentaje'] ?? null;
                if (!is_numeric($recargoEnCola) || !is_numeric($descuentoEnCola)) {
                    throw new DomainException('Las tasas guardadas para el pago offline no son válidas.');
                }
                $recargoEnCola = (float)$recargoEnCola;
                $descuentoEnCola = (float)$descuentoEnCola;
                if (!is_finite($recargoEnCola) || !is_finite($descuentoEnCola)
                    || $recargoEnCola < 0 || $descuentoEnCola < 0
                    || $recargoEnCola > 100 || $descuentoEnCola > 100
                    || ($recargoEnCola > 0 && $descuentoEnCola > 0)
                    || abs($recargoEnCola - $recargo) > 0.0001
                    || abs($descuentoEnCola - $descuento) > 0.0001) {
                    throw new DomainException('Cambió la tasa del plan desde que se guardó la venta offline. Revisá la venta antes de reintentar.');
                }
            }
            $final = round($base - $base * $descuento / 100 + $base * $recargo / 100, 2);
            $paymentDetails[] = [
                'id' => $methodId, 'base' => $base, 'final' => $final, 'cantidad_cuotas' => $installments,
                'recargo_porcentaje' => $recargo, 'descuento_porcentaje' => $descuento
            ];
            $usedMethods[$methodId] = true;
            $paymentTotal += $base;
        }
        if (abs($paymentTotal - $subtotal) > 0.01) {
            throw new DomainException('Los pagos no cubren el subtotal de la venta.');
        }
        $total = round(array_sum(array_column($paymentDetails, 'final')), 2);
        $incomeByDetail = repartirIngresoVenta($details, $total);
        foreach ($details as $index => &$detail) {
            $detail['ingreso_neto'] = $incomeByDetail[$index];
        }
        unset($detail);

        run($connection, 'INSERT INTO ventas (id_sucursal, id_usuario, id_cierre, total_venta, fecha_hora)
            VALUES (?,?,?,?,?)', 'iiids', [$branchId, $userId, $cashId, $total, $databaseSaleTime]);
        $saleId = (int)$connection->insert_id;
        foreach ($paymentDetails as $payment) {
            run($connection, 'INSERT INTO venta_pagos
                (id_venta, id_forma_pago, monto, cantidad_cuotas, monto_base, recargo_porcentaje, descuento_porcentaje)
                VALUES (?,?,?,?,?,?,?)', 'iididdd', [
                    $saleId, $payment['id'], $payment['final'], $payment['cantidad_cuotas'], $payment['base'],
                    $payment['recargo_porcentaje'], $payment['descuento_porcentaje']
                ]);
        }
        foreach ($details as $detail) {
            run($connection, 'INSERT INTO detalle_ventas
                (id_venta, id_producto, cantidad, precio_unitario, costo_unitario, ingreso_neto)
                VALUES (?,?,?,?,?,?)', 'iidddd', [
                    $saleId, $detail['pid'], $detail['cant'], $detail['precio'],
                    $detail['costo'], $detail['ingreso_neto']
                ]);
            run($connection, 'INSERT INTO movimientos_stock
                (id_sucursal, id_producto, id_tipo_movimiento, id_usuario, cantidad, observacion)
                VALUES (?,?,?,?,?,?)', 'iiiids', [
                    $branchId, $detail['pid'], 4, $userId, -$detail['cant'], 'Venta offline #' . $saleId . ' · ' . $uuid
                ]);
        }
        logSyncOperation($uuid, 'SALE', 'synced', $connection, 'ventas', $userId, $payloadHash);
        $connection->commit();
        $results[] = ['uuid' => $uuid, 'status' => 'synced', 'sale_id' => $saleId];
    } catch (DomainException $exception) {
        $connection->rollback();
        try {
            logSyncOperation($uuid, 'SALE', 'failed', $connection, 'ventas', $userId, $payloadHash ?? '');
        } catch (Throwable $logException) {
            error_log('No se pudo registrar el fallo de sincronización de venta: ' . $logException->getMessage());
        }
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => false, 'error' => $exception->getMessage()];
    } catch (Throwable $exception) {
        $connection->rollback();
        try {
            logSyncOperation($uuid, 'SALE', 'failed', $connection, 'ventas', $userId, $payloadHash ?? '');
        } catch (Throwable $logException) {
            error_log('No se pudo registrar el fallo de sincronización de venta: ' . $logException->getMessage());
        }
        error_log('Error al sincronizar venta offline: ' . $exception->getMessage());
        $results[] = ['uuid' => $uuid, 'status' => 'failed', 'retryable' => true, 'error' => 'Error temporal al registrar la venta.'];
    }
}

$connection->close();
salesSyncResponse(200, ['results' => $results]);
