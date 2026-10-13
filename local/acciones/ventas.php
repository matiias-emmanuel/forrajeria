<?php
$items = json_decode($_POST['items'] ?? '[]', true);
$pagos = json_decode($_POST['pagos'] ?? '[]', true);
if (!$items) ir('ventas', 'El carrito está vacío.', true);
if (!$pagos) ir('ventas', 'Debés seleccionar al menos un medio de pago (RF01).', true);

$cierre = run($conn, "SELECT id_cierre FROM cierres_caja WHERE id_sucursal=? AND estado='ABIERTA'", 'i', [$SUC])->fetch_assoc();
if (!$cierre) ir('ventas', 'La caja está cerrada. Abrí un nuevo turno para vender (HU3).', true);
$idCierre = (int)$cierre['id_cierre'];

$subtotal = 0.0;
$detalle = [];
foreach ($items as $item) {
    $productoId = (int)($item['id'] ?? 0);
    $cantidad = (float)($item['cant'] ?? 0);
    if ($productoId <= 0 || $cantidad <= 0) ir('ventas', 'Ítems inválidos.', true);

    $producto = run($conn, 'SELECT id_producto, nombre, unidad_medida, precio_venta, activo FROM productos WHERE id_producto=?', 'i', [$productoId])->fetch_assoc();
    if (!$producto || !(int)$producto['activo']) ir('ventas', 'Producto inexistente o inactivo.', true);
    if ($producto['unidad_medida'] === 'UNIDAD' && abs($cantidad - floor($cantidad)) > 0.0001) {
        ir('ventas', $producto['nombre'] . ': las unidades no se venden fraccionadas (B2).', true);
    }

    $stock = (float)(run($conn, 'SELECT cantidad FROM stock WHERE id_sucursal=? AND id_producto=?', 'ii', [$SUC, $productoId])->fetch_assoc()['cantidad'] ?? 0);
    if ($cantidad > $stock) ir('ventas', 'Stock insuficiente de ' . $producto['nombre'] . ' en ' . $SUC_NOMBRE . '.', true);
    $subtotal += $cantidad * (float)$producto['precio_venta'];
    $detalle[] = ['pid'=>$productoId, 'cant'=>$cantidad, 'precio'=>(float)$producto['precio_venta']];
}
$subtotal = round($subtotal, 2);

$sumBase = 0.0;
$mEfe = 0.0;
$mMp = 0.0;
$mTar = 0.0;
$detallePagos = [];
foreach ($pagos as $pago) {
    $formaId = (int)($pago['fp'] ?? 0);
    $base = round((float)($pago['base'] ?? 0), 2);
    $forma = run($conn, 'SELECT nombre, comision_añadida, descuento, activa FROM formas_pago WHERE id_forma_pago=?', 'i', [$formaId])->fetch_assoc();
    if (!$forma || !(int)$forma['activa'] || $base <= 0) ir('ventas', 'Medio de pago inválido.', true);

    $sumBase += $base;
    $final = round($base - $base * (float)$forma['descuento'] / 100 + $base * (float)$forma['comision_añadida'] / 100, 2);
    $detallePagos[] = ['nombre' => $forma['nombre'], 'base' => $base, 'final' => $final];
    $nombreForma = strtolower($forma['nombre']);
    if (strpos($nombreForma, 'efectivo') !== false) $mEfe += $final;
    elseif (strpos($nombreForma, 'mercado') !== false || strpos($nombreForma, 'billetera') !== false || strpos($nombreForma, 'qr') !== false) $mMp += $final;
    else $mTar += $final;
}

if (abs($sumBase - $subtotal) > 0.01) ir('ventas', 'El pago debe cubrir exactamente el subtotal de la venta.', true);
$total = round($mEfe + $mMp + $mTar, 2);

$conn->begin_transaction();
try {
    run($conn, 'INSERT INTO ventas (id_sucursal, id_usuario, id_cierre, monto_efectivo, monto_mp, monto_tarjeta, total_venta) VALUES (?,?,?,?,?,?,?)',
        'iiidddd', [$SUC, $_SESSION['id_usuario'], $idCierre, $mEfe, $mMp, $mTar, $total]);
    $idVenta = $conn->insert_id;
    foreach ($detallePagos as $pago) {
        run($conn, 'INSERT INTO venta_pagos (id_venta, nombre_forma, monto_base, monto_final) VALUES (?,?,?,?)',
            'isdd', [$idVenta, $pago['nombre'], $pago['base'], $pago['final']]);
    }
    foreach ($detalle as $linea) {
        run($conn, 'INSERT INTO detalle_ventas (id_venta, id_producto, cantidad, precio_unitario) VALUES (?,?,?,?)', 'iidd', [$idVenta, $linea['pid'], $linea['cant'], $linea['precio']]);
        run($conn, 'UPDATE stock SET cantidad = cantidad - ? WHERE id_sucursal=? AND id_producto=?', 'dii', [$linea['cant'], $SUC, $linea['pid']]);
    }
    $conn->commit();
} catch (mysqli_sql_exception $exception) {
    $conn->rollback();
    ir('ventas', 'Error al registrar la venta. Reintentá.', true);
}
ir('ventas', 'Venta #' . $idVenta . ' registrada por ' . fmon($total) . '. Stock actualizado (RF02).');