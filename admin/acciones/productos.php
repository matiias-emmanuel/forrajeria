<?php
if ($acc === 'guardar_producto') {
    $id = (int)($_POST['id'] ?? 0);
    $nombre = trim($_POST['nombre'] ?? '');
    $codigo = trim($_POST['codigo'] ?? '') ?: null;
    $unidad = (int)($_POST['unidad'] ?? 0);
    $costoEntrada = $_POST['costo'] ?? '';
    $ventaEntrada = $_POST['venta'] ?? '';
    $stockMinimoEntrada = $_POST['stock_min'] ?? '5';
    $costo = is_numeric($costoEntrada) ? (float)$costoEntrada : NAN;
    $venta = is_numeric($ventaEntrada) ? (float)$ventaEntrada : NAN;
    $stockMinimo = $stockMinimoEntrada === '' ? 5.0 : (is_numeric($stockMinimoEntrada) ? (float)$stockMinimoEntrada : NAN);

    if ($codigo !== null && preg_match('/^\d+[.,]\d+$/', $codigo)) {
        ir('productos', 'El código debe ser un número entero, sin decimales.', true);
    }

    if ($nombre === '' || strlen($nombre) > 100 || ($codigo !== null && strlen($codigo) > 50)
        || $unidad <= 0 || !is_finite($costo) || !is_finite($venta) || !is_finite($stockMinimo)
        || $costo < 0 || $venta <= 0 || $stockMinimo < 0) {
        ir('productos', 'Completá nombre, código, unidad y precios válidos.', true);
    }
    if ($venta < $costo) ir('productos', 'El precio de venta no puede ser menor al costo.', true);
    if (!run($conn, 'SELECT id_unidad FROM unidades_medida WHERE id_unidad=?', 'i', [$unidad])->fetch_assoc()) {
        ir('productos', 'La unidad seleccionada no existe.', true);
    }

    if ($id > 0) {
        $conn->begin_transaction();
        try {
            // CAMBIO: la unidad normalizada se persiste mediante su FK.
            run($conn, 'UPDATE productos SET nombre=?, codigo_barra=?, id_unidad=?, precio_costo=?, precio_venta=?, stock_minimo=? WHERE id_producto=?',
                'ssidddi', [$nombre, $codigo, $unidad, $costo, $venta, $stockMinimo, $id]);
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
        ir('productos', 'Producto actualizado.');
    }

    $conn->begin_transaction();
    try {
        // CAMBIO: el stock solo se crea/modifica por movimientos y sus triggers.
        run($conn, 'INSERT INTO productos (nombre, codigo_barra, id_unidad, precio_costo, precio_venta, stock_minimo) VALUES (?,?,?,?,?,?)',
            'ssiddd', [$nombre, $codigo, $unidad, $costo, $venta, $stockMinimo]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
    ir('productos', 'Producto creado con stock 0 en sucursales activas.');
}

if ($acc === 'toggle_producto') {
    $productoId = (int)$_POST['id'];
    $conn->begin_transaction();
    try {
        run($conn, 'UPDATE productos SET activo = 1 - activo WHERE id_producto=?', 'i', [$productoId]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
    ir('productos', 'Estado del producto actualizado.');
}

ir('productos', 'Acción no reconocida.', true);