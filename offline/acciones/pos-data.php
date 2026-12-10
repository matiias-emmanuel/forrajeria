<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
session_start();

if (($_SESSION['rol'] ?? '') !== 'LOCAL' || empty($_SESSION['id_usuario']) || empty($_SESSION['id_sucursal'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Se requiere una sesión local activa.']);
    exit;
}

$connection = db_try_connect();
if (!$connection) {
    http_response_code(503);
    echo json_encode(['error' => 'Servidor de base de datos no disponible.']);
    exit;
}

try {
    $branchId = (int)$_SESSION['id_sucursal'];
    $cash = run($connection, "SELECT c.id_cierre FROM cierre_caja c
        JOIN estados_cierre ec ON ec.id_estado=c.id_estado
        WHERE c.id_sucursal=? AND ec.nombre='ABIERTA' LIMIT 1", 'i', [$branchId])->fetch_assoc();
    $products = run($connection, 'SELECT p.id_producto, p.codigo_barra AS codigo, p.nombre,
            um.simbolo AS unidad_medida, p.precio_venta,
            COALESCE(s.cantidad,0) AS stock
        FROM productos p
        JOIN unidades_medida um ON um.id_unidad=p.id_unidad
        LEFT JOIN stock s ON s.id_producto=p.id_producto AND s.id_sucursal=?
        WHERE p.activo=1 ORDER BY p.nombre', 'i', [$branchId])->fetch_all(MYSQLI_ASSOC);
    $paymentMethods = run($connection, 'SELECT id_forma_pago, nombre FROM formas_pago
        WHERE activa=1 ORDER BY id_forma_pago')->fetch_all(MYSQLI_ASSOC);
    $plansByMethod = [];
    $configuredPlans = run($connection, 'SELECT fpc.id_forma_pago, fpc.cantidad_cuotas, fpc.recargo, fpc.descuento
        FROM formas_pago_cuotas fpc JOIN formas_pago fp ON fp.id_forma_pago=fpc.id_forma_pago
        WHERE fp.activa=1 ORDER BY fpc.id_forma_pago, fpc.cantidad_cuotas')->fetch_all(MYSQLI_ASSOC);
    foreach ($configuredPlans as $plan) {
        $plansByMethod[(int)$plan['id_forma_pago']][] = [
            'cantidad_cuotas' => (int)$plan['cantidad_cuotas'],
            'recargo' => (float)$plan['recargo'],
            'descuento' => (float)$plan['descuento'],
        ];
    }
    foreach ($paymentMethods as &$paymentMethod) {
        $paymentMethod['planes'] = $plansByMethod[(int)$paymentMethod['id_forma_pago']] ?? [];
    }
    unset($paymentMethod);
    echo json_encode([
        'csrf' => $_SESSION['csrf'],
        'branchId' => $branchId,
        'branchName' => (string)($_SESSION['sucursal'] ?? 'Local'),
        'userId' => (int)$_SESSION['id_usuario'],
        'userName' => (string)($_SESSION['usuario'] ?? ''),
        'cashRegisterId' => $cash ? (int)$cash['id_cierre'] : null,
        'products' => $products,
        'paymentMethods' => $paymentMethods,
        'fetchedAt' => gmdate(DATE_ATOM),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    http_response_code(503);
    echo json_encode(['error' => 'No se pudieron cargar los datos del punto de venta.']);
} finally {
    $connection->close();
}
