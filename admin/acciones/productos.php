<?php
$registrarVersionProducto = static function (int $productoId) use ($conn): void {
    $usuarioId = (int)($_SESSION['id_usuario'] ?? 0);
    $statement = $conn->prepare(
        "INSERT INTO sync_versions (entity_name, record_id, modified_at, user_id)
         VALUES ('productos', ?, UTC_TIMESTAMP(6), ?)
         ON DUPLICATE KEY UPDATE modified_at=VALUES(modified_at), user_id=VALUES(user_id)"
    );
    $statement->bind_param('ii', $productoId, $usuarioId);
    $statement->execute();
    $statement->close();
};

if ($acc === 'guardar_producto') {
    $id = (int)($_POST['id'] ?? 0);
    $nombre = trim($_POST['nombre']);
    $codigo = trim($_POST['codigo']) ?: null;
    $unidad = $_POST['unidad'];
    $costo = (float)$_POST['costo'];
    $venta = (float)$_POST['venta'];
    $stockMinimo = (float)($_POST['stock_min'] ?: 5);

    if ($nombre === '' || $venta <= 0 || $costo < 0) ir('productos', 'Completá nombre y precios válidos.', true);
    if ($venta < $costo) ir('productos', 'El precio de venta no puede ser menor al costo.', true);

    if ($id > 0) {
        $conn->begin_transaction();
        try {
            run($conn, 'UPDATE productos SET nombre=?, codigo=?, unidad_medida=?, precio_costo=?, precio_venta=?, stock_minimo=? WHERE id_producto=?',
                'sssdddi', [$nombre, $codigo, $unidad, $costo, $venta, $stockMinimo, $id]);
            $registrarVersionProducto($id);
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
        ir('productos', 'Producto actualizado.');
    }

    $conn->begin_transaction();
    try {
        run($conn, 'INSERT INTO productos (nombre, codigo, unidad_medida, precio_costo, precio_venta, stock_minimo) VALUES (?,?,?,?,?,?)',
            'sssddd', [$nombre, $codigo, $unidad, $costo, $venta, $stockMinimo]);
        $productoId = $conn->insert_id;
        run($conn, 'INSERT INTO stock (id_sucursal, id_producto, cantidad) SELECT id_sucursal, ?, 0 FROM sucursales WHERE activa=1', 'i', [$productoId]);
        $registrarVersionProducto($productoId);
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
        $registrarVersionProducto($productoId);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
    ir('productos', 'Estado del producto actualizado.');
}

ir('productos', 'Acción no reconocida.', true);