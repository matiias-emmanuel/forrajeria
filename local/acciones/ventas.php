<?php
$items = json_decode($_POST['items'] ?? '[]', true);
$pagos = json_decode($_POST['pagos'] ?? '[]', true);
if (!is_array($items) || !$items) ir('ventas', 'El carrito está vacío.', true);
if (!is_array($pagos) || !$pagos) ir('ventas', 'Debés seleccionar al menos un medio de pago.', true);

$cantidades = [];
foreach ($items as $item) {
    if (!is_array($item)) ir('ventas', 'Ítems inválidos.', true);
    $productoId = (int)($item['id'] ?? 0);
    $cantidad = (float)($item['cant'] ?? 0);
    if ($productoId <= 0 || $cantidad <= 0) ir('ventas', 'Ítems inválidos.', true);
    $cantidades[$productoId] = ($cantidades[$productoId] ?? 0) + $cantidad;
}

$sumBase = 0.0;
$detallePagos = [];
$formasUsadas = [];
foreach ($pagos as $pago) {
    if (!is_array($pago)) ir('ventas', 'Medio de pago inválido.', true);
    $formaId = (int)($pago['fp'] ?? 0);
    $base = round((float)($pago['base'] ?? 0), 2);
    if ($formaId <= 0 || $base <= 0 || isset($formasUsadas[$formaId])) {
        ir('ventas', 'Medio de pago inválido o repetido.', true);
    }
    $forma = run($conn, 'SELECT nombre, activa
        FROM formas_pago WHERE id_forma_pago=?', 'i', [$formaId])->fetch_assoc();
    if (!$forma || !(int)$forma['activa']) ir('ventas', 'Medio de pago inválido.', true);
    $cantidadCuotas = filter_var($pago['cantidad_cuotas'] ?? 1, FILTER_VALIDATE_INT);
    if ($cantidadCuotas === false || $cantidadCuotas < 1 || $cantidadCuotas > 24) {
        ir('ventas', 'Ingresá una cantidad de cuotas entre 1 y 24.', true);
    }
    $plan = run($conn, 'SELECT recargo, descuento FROM formas_pago_cuotas
        WHERE id_forma_pago=? AND cantidad_cuotas=?', 'ii', [$formaId, $cantidadCuotas])->fetch_assoc();
    if (!$plan) ir('ventas', 'La cantidad de cuotas no está configurada para este medio de pago.', true);
    $recargo = (float)$plan['recargo'];
    $descuento = (float)$plan['descuento'];
    $final = round($base - $base * $descuento / 100 + $base * $recargo / 100, 2);
    $detallePagos[] = [
        'id' => $formaId, 'nombre' => $forma['nombre'], 'base' => $base,
        'final' => $final, 'cantidad_cuotas' => $cantidadCuotas,
        'recargo_porcentaje' => $recargo, 'descuento_porcentaje' => $descuento
    ];
    $formasUsadas[$formaId] = true;
    $sumBase += $base;
}

$subtotal = 0.0;
$detalle = [];
$conn->begin_transaction();
try {
    // CAMBIO: bloquear la caja evita registrar ventas sobre un turno que se cierra simultáneamente.
    $cierre = run($conn, "SELECT c.id_cierre FROM cierre_caja c
        JOIN estados_cierre ec ON ec.id_estado=c.id_estado
        WHERE c.id_sucursal=? AND ec.nombre='ABIERTA' FOR UPDATE", 'i', [$SUC])->fetch_assoc();
    if (!$cierre) throw new RuntimeException('La caja está cerrada. Abrí un nuevo turno para vender.');
    $idCierre = (int)$cierre['id_cierre'];

    foreach ($cantidades as $productoId => $cantidad) {
        // CAMBIO: unidad y código vienen de sus tablas normalizadas; bloquear el saldo antes de validar.
        $producto = run($conn, 'SELECT p.id_producto, p.nombre, p.precio_costo, p.precio_venta, p.activo, um.simbolo,
                COALESCE(s.cantidad,0) AS stock
            FROM productos p JOIN unidades_medida um ON um.id_unidad=p.id_unidad
            LEFT JOIN stock s ON s.id_sucursal=? AND s.id_producto=p.id_producto
            WHERE p.id_producto=? FOR UPDATE', 'ii', [$SUC, $productoId])->fetch_assoc();
        if (!$producto || !(int)$producto['activo']) throw new RuntimeException('Producto inexistente o inactivo.');
        if (!in_array($producto['simbolo'], ['KG', 'G', 'LT'], true) && abs($cantidad - floor($cantidad)) > 0.0001) {
            throw new RuntimeException($producto['nombre'] . ': las unidades no se venden fraccionadas (B2).');
        }
        if ($cantidad > (float)$producto['stock']) {
            throw new RuntimeException('Stock insuficiente de ' . $producto['nombre'] . ' en ' . $SUC_NOMBRE . '.');
        }
        $precio = (float)$producto['precio_venta'];
        $subtotal += $cantidad * $precio;
        $detalle[] = [
            'pid' => (int)$productoId, 'cant' => $cantidad, 'precio' => $precio,
            'costo' => (float)$producto['precio_costo']
        ];
    }
    $subtotal = round($subtotal, 2);
    if (abs($sumBase - $subtotal) > 0.01) throw new RuntimeException('El pago debe cubrir exactamente el subtotal de la venta.');

    $total = round(array_sum(array_column($detallePagos, 'final')), 2);
    $ingresosPorDetalle = repartirIngresoVenta($detalle, $total);
    foreach ($detalle as $indice => &$linea) {
        $linea['ingreso_neto'] = $ingresosPorDetalle[$indice];
    }
    unset($linea);

    run($conn, 'INSERT INTO ventas (id_sucursal, id_usuario, id_cierre, total_venta) VALUES (?,?,?,?)',
        'iiid', [$SUC, $_SESSION['id_usuario'], $idCierre, $total]);
    $idVenta = $conn->insert_id;

    foreach ($detallePagos as $pago) {
        // CAMBIO: la tabla normalizada registra FK de forma de pago y monto final.
        run($conn, 'INSERT INTO venta_pagos
            (id_venta, id_forma_pago, monto, cantidad_cuotas, monto_base, recargo_porcentaje, descuento_porcentaje)
            VALUES (?,?,?,?,?,?,?)', 'iididdd', [
                $idVenta, $pago['id'], $pago['final'], $pago['cantidad_cuotas'], $pago['base'],
                $pago['recargo_porcentaje'], $pago['descuento_porcentaje']
            ]);
    }
    foreach ($detalle as $linea) {
        run($conn, 'INSERT INTO detalle_ventas
            (id_venta, id_producto, cantidad, precio_unitario, costo_unitario, ingreso_neto)
            VALUES (?,?,?,?,?,?)', 'iidddd', [
                $idVenta, $linea['pid'], $linea['cant'], $linea['precio'],
                $linea['costo'], $linea['ingreso_neto']
            ]);
        // CAMBIO: la cantidad negativa y el tipo 4 activan el trigger; no modificar stock directamente.
        run($conn, 'INSERT INTO movimientos_stock (id_sucursal, id_producto, id_tipo_movimiento, id_usuario, cantidad, observacion) VALUES (?,?,?,?,?,?)',
            'iiiids', [$SUC, $linea['pid'], 4, $_SESSION['id_usuario'], -$linea['cant'], 'Venta #' . $idVenta]);
    }
    $conn->commit();
} catch (Throwable $exception) {
    $conn->rollback();
    if ($exception instanceof RuntimeException) ir('ventas', $exception->getMessage(), true);
    if ($exception instanceof mysqli_sql_exception) ir('ventas', 'Error al registrar la venta. Reintentá.', true);
    throw $exception;
}
ir('ventas', 'Venta #' . $idVenta . ' registrada por ' . fmon($total) . '. Stock actualizado.');
