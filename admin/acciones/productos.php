<?php
if ($acc === 'guardar_producto') {
    $id = (int)($_POST['id'] ?? 0);
    $nombre = trim($_POST['nombre'] ?? '');
    $unidad = (int)($_POST['unidad'] ?? 0);
    $costoEntrada = $_POST['costo'] ?? '';
    $ventaEntrada = $_POST['venta'] ?? '';
    $stockMinimoEntrada = $_POST['stock_min'] ?? '5';
    $costo = is_numeric($costoEntrada) ? (float)$costoEntrada : NAN;
    $venta = is_numeric($ventaEntrada) ? (float)$ventaEntrada : NAN;
    $stockMinimo = $stockMinimoEntrada === '' ? 5.0 : (is_numeric($stockMinimoEntrada) ? (float)$stockMinimoEntrada : NAN);

    if ($nombre === '' || strlen($nombre) > 100
        || $unidad <= 0 || !is_finite($costo) || !is_finite($venta) || !is_finite($stockMinimo)
        || $costo < 0 || $venta <= 0 || $stockMinimo < 0) {
        ir('productos', 'Completá nombre, unidad y precios válidos.', true);
    }
    if (run($conn, 'SELECT id_producto FROM productos
        WHERE LOWER(TRIM(nombre))=LOWER(?) AND id_producto<>? LIMIT 1', 'si', [$nombre, $id])->fetch_assoc()) {
        ir('productos', 'Ya existe un producto con ese nombre.', true);
    }
    if ($venta < $costo) ir('productos', 'El precio de venta no puede ser menor al costo.', true);
    if (!run($conn, 'SELECT id_unidad FROM unidades_medida WHERE id_unidad=?', 'i', [$unidad])->fetch_assoc()) {
        ir('productos', 'La unidad seleccionada no existe.', true);
    }

    if ($id > 0) {
        $conn->begin_transaction();
        try {
            // CAMBIO: la unidad normalizada se persiste mediante su FK.
            run($conn, 'UPDATE productos SET nombre=?, id_unidad=?, precio_costo=?, precio_venta=?, stock_minimo=? WHERE id_producto=?',
                'sidddi', [$nombre, $unidad, $costo, $venta, $stockMinimo, $id]);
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
        run($conn, 'INSERT INTO productos (nombre, codigo_barra, id_unidad, precio_costo, precio_venta, stock_minimo) VALUES (?,NULL,?,?,?,?)',
            'siddd', [$nombre, $unidad, $costo, $venta, $stockMinimo]);
        $idProducto = (int)$conn->insert_id;
        $codigoGenerado = (string)$idProducto;
        while (run($conn, 'SELECT id_producto FROM productos WHERE codigo_barra=? AND id_producto<>? LIMIT 1',
            'si', [$codigoGenerado, $idProducto])->fetch_assoc()) {
            $codigoGenerado = (string)((int)$codigoGenerado + 1);
        }
        run($conn, 'UPDATE productos SET codigo_barra=? WHERE id_producto=?', 'si', [$codigoGenerado, $idProducto]);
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