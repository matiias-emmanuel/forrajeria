<?php
if ($acc === 'solicitar_traslado') {
    $productoId = (int)($_POST['producto'] ?? 0);
    $sucursalOrigenId = (int)($_POST['sucursal_origen'] ?? 0);
    $sucursalDestinoId = (int)($_POST['sucursal_destino'] ?? 0);

    if ($productoId <= 0 || $sucursalOrigenId <= 0 || $sucursalDestinoId <= 0
        || $sucursalOrigenId === $sucursalDestinoId) {
        ir('panel', 'No se pudo identificar el producto o las sucursales para la solicitud.', true);
    }

    $conn->begin_transaction();
    try {
        $producto = run($conn, 'SELECT stock_minimo FROM productos WHERE id_producto=? AND activo=1 FOR UPDATE',
            'i', [$productoId])->fetch_assoc();
        $sucursales = run($conn, 'SELECT id_sucursal FROM sucursales WHERE activa=1 AND id_sucursal IN (?,?) ORDER BY id_sucursal',
            'ii', [$sucursalOrigenId, $sucursalDestinoId])->fetch_all(MYSQLI_ASSOC);
        if (!$producto || count($sucursales) !== 2) {
            throw new RuntimeException('El producto o alguna sucursal ya no está disponible.');
        }

        $stockRows = run($conn, 'SELECT id_sucursal, cantidad FROM stock
            WHERE id_producto=? AND id_sucursal IN (?,?) ORDER BY id_sucursal FOR UPDATE',
            'iii', [$productoId, $sucursalOrigenId, $sucursalDestinoId])->fetch_all(MYSQLI_ASSOC);
        $stockPorSucursal = [];
        foreach ($stockRows as $stockRow) {
            $stockPorSucursal[(int)$stockRow['id_sucursal']] = (float)$stockRow['cantidad'];
        }
        $minimo = (float)$producto['stock_minimo'];
        $stockOrigen = $stockPorSucursal[$sucursalOrigenId] ?? 0.0;
        $stockDestino = $stockPorSucursal[$sucursalDestinoId] ?? 0.0;
        $cantidad = min(max(0.0, $minimo - $stockDestino), max(0.0, $stockOrigen - $minimo));
        if ($cantidad <= 0) {
            throw new RuntimeException('La condición de stock cambió: ya no hay un excedente disponible para solicitar.');
        }

        $pendiente = run($conn, 'SELECT id_solicitud FROM solicitudes_traslado
            WHERE id_producto=? AND id_sucursal_origen=? AND id_sucursal_destino=?
                AND id_traslado IS NULL AND fecha_atencion IS NULL
            LIMIT 1 FOR UPDATE', 'iii', [$productoId, $sucursalOrigenId, $sucursalDestinoId])->fetch_assoc();
        if ($pendiente) {
            throw new RuntimeException('Ya existe una solicitud pendiente para ese producto y sucursales.');
        }

        run($conn, 'INSERT INTO solicitudes_traslado
            (id_producto, id_sucursal_origen, id_sucursal_destino, id_usuario_solicita, cantidad)
            VALUES (?,?,?,?,?)', 'iiiid',
            [$productoId, $sucursalOrigenId, $sucursalDestinoId, $_SESSION['id_usuario'], $cantidad]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof RuntimeException) ir('panel', $exception->getMessage(), true);
        throw $exception;
    }

    ir('panel', 'Solicitud enviada al local; podrá aceptarla y generar el traslado desde Movimientos internos.');
}

ir('panel', 'Acción no reconocida.', true);
