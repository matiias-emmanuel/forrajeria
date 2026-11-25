<?php
$sucursalId = (int)($_POST['sucursal'] ?? 0);
$productoId = (int)($_POST['producto'] ?? 0);
$tipo = (int)($_POST['tipo'] ?? 0);
$cantidadEntrada = $_POST['cantidad'] ?? '';
$cantidad = is_numeric($cantidadEntrada) ? (float)$cantidadEntrada : 0.0;
$direccionCorreccion = $_POST['direccion_correccion'] ?? 'entrada';
$motivo = trim($_POST['motivo'] ?? '') ?: null;
$tiposValidos = [1, 2, 5, 7, 8, 9];

if ($sucursalId <= 0 || $productoId <= 0 || !is_numeric($cantidadEntrada) || !is_finite($cantidad) || $cantidad <= 0
    || !in_array($tipo, $tiposValidos, true)
    || ($tipo === 9 && !in_array($direccionCorreccion, ['entrada', 'salida'], true))) {
    ir('stock', 'Completá sucursal, producto, tipo y cantidad válidos.', true);
}

$triggersStock = (int)run($conn, "SELECT COUNT(*) total FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='movimientos_stock'
    AND TRIGGER_NAME IN ('trg_movimientos_stock_insert','trg_movimientos_stock_update','trg_movimientos_stock_delete')")
    ->fetch_assoc()['total'];
if ($triggersStock !== 3) {
    ir('stock', 'No se registró el ajuste: primero ejecutá MIGRACION_3FN.sql para instalar los triggers de stock.', true);
}

$delta = in_array($tipo, [5, 7, 8], true) || ($tipo === 9 && $direccionCorreccion === 'salida')
    ? -$cantidad
    : $cantidad;
$conn->begin_transaction();
try {
    // CAMBIO: bloquear el saldo antes de validar evita salidas concurrentes por encima del stock.
    $stock = run($conn, 'SELECT cantidad FROM stock WHERE id_sucursal=? AND id_producto=? FOR UPDATE', 'ii', [$sucursalId, $productoId]);
    $actual = $stock->fetch_assoc();
    $actual = $actual ? (float)$actual['cantidad'] : 0.0;
    if ($actual + $delta < 0) {
        throw new RuntimeException('Stock insuficiente para esa salida.');
    }

    // CAMBIO: el trigger de movimientos_stock actualiza stock; PHP nunca escribe en stock.
    run($conn, 'INSERT INTO movimientos_stock (id_sucursal, id_producto, id_tipo_movimiento, id_usuario, cantidad, observacion) VALUES (?,?,?,?,?,?)',
        'iiiids', [$sucursalId, $productoId, $tipo, $_SESSION['id_usuario'], $delta, $motivo]);
    $conn->commit();
} catch (Throwable $exception) {
    $conn->rollback();
    if ($exception instanceof RuntimeException) {
        ir('stock', $exception->getMessage(), true);
    }
    throw $exception;
}
ir('stock', 'Movimiento registrado; el trigger actualizó el stock.');
