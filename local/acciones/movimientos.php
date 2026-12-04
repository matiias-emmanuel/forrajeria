<?php
if ($acc === 'enviar_traslado') {
    $destino = (int)($_POST['destino'] ?? 0);
    $productoId = (int)($_POST['producto'] ?? 0);
    $cantidad = (float)($_POST['cantidad'] ?? 0);
    $observacion = trim($_POST['obs'] ?? '') ?: null;
    if ($destino <= 0 || $destino === $SUC || $productoId <= 0 || $cantidad <= 0) {
        ir('movimientos', 'Completá una sucursal destino distinta, producto y cantidad válidos.', true);
    }

    $conn->begin_transaction();
    try {
        // CAMBIO: validar y bloquear saldo en la misma transacción del envío.
        $stock = run($conn, 'SELECT cantidad FROM stock WHERE id_sucursal=? AND id_producto=? FOR UPDATE', 'ii', [$SUC, $productoId])->fetch_assoc();
        if (!$stock || $cantidad > (float)$stock['cantidad']) {
            throw new RuntimeException('Stock insuficiente para realizar el traslado.');
        }
        $sucursalDestino = run($conn, 'SELECT id_sucursal FROM sucursales WHERE id_sucursal=? AND activa=1', 'i', [$destino])->fetch_assoc();
        if (!$sucursalDestino) throw new RuntimeException('La sucursal destino no existe o está inactiva.');

        // CAMBIO: estado y fecha son columnas/lookup del esquema nuevo; observación queda auditada en el movimiento.
        run($conn, 'INSERT INTO traslados (id_sucursal_origen, id_sucursal_destino, id_usuario_envia, id_estado, fecha_envio) VALUES (?,?,?,2,NOW())',
            'iii', [$SUC, $destino, $_SESSION['id_usuario']]);
        $trasladoId = $conn->insert_id;
        run($conn, 'INSERT INTO detalle_traslados (id_traslado, id_producto, cantidad) VALUES (?,?,?)',
            'iid', [$trasladoId, $productoId, $cantidad]);
        // CAMBIO: el trigger descuenta stock mediante el movimiento tipo 6.
        run($conn, 'INSERT INTO movimientos_stock (id_sucursal, id_producto, id_tipo_movimiento, id_usuario, cantidad, observacion) VALUES (?,?,?,?,?,?)',
            'iiiids', [$SUC, $productoId, 6, $_SESSION['id_usuario'], -$cantidad, $observacion ?: 'Envío traslado #' . $trasladoId]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof RuntimeException) ir('movimientos', $exception->getMessage(), true);
        if ($exception instanceof mysqli_sql_exception) ir('movimientos', 'Error al enviar el traslado.', true);
        throw $exception;
    }
    ir('movimientos', 'Traslado #' . $trasladoId . ' enviado. No suma a la caja del día.');
}

if ($acc === 'aceptar_solicitud_traslado') {
    $solicitudId = (int)($_POST['id_solicitud'] ?? 0);
    if ($solicitudId <= 0) ir('movimientos', 'Solicitud de traslado inválida.', true);

    $conn->begin_transaction();
    try {
        $solicitud = run($conn, 'SELECT st.id_solicitud, st.id_producto, st.id_sucursal_destino,
                st.cantidad, p.activo, p.stock_minimo
            FROM solicitudes_traslado st
            JOIN productos p ON p.id_producto=st.id_producto
            WHERE st.id_solicitud=? AND st.id_sucursal_origen=?
                AND st.id_traslado IS NULL AND st.fecha_atencion IS NULL
            FOR UPDATE', 'ii', [$solicitudId, $SUC])->fetch_assoc();
        if (!$solicitud || !(int)$solicitud['activo']) {
            throw new RuntimeException('La solicitud ya fue atendida o el producto no está disponible.');
        }

        $destino = (int)$solicitud['id_sucursal_destino'];
        $sucursalDestino = run($conn, 'SELECT id_sucursal FROM sucursales WHERE id_sucursal=? AND activa=1',
            'i', [$destino])->fetch_assoc();
        if (!$sucursalDestino || $destino === $SUC) {
            throw new RuntimeException('La sucursal solicitante ya no está disponible.');
        }

        $productoId = (int)$solicitud['id_producto'];
        $cantidad = (float)$solicitud['cantidad'];
        $stock = run($conn, 'SELECT cantidad FROM stock WHERE id_sucursal=? AND id_producto=? FOR UPDATE',
            'ii', [$SUC, $productoId])->fetch_assoc();
        if (!$stock || (float)$stock['cantidad'] - $cantidad < (float)$solicitud['stock_minimo']) {
            throw new RuntimeException('El stock disponible cambió y no permite completar la solicitud sin dejar este local debajo del mínimo. El administrador deberá revisar la alerta.');
        }

        run($conn, 'INSERT INTO traslados
            (id_sucursal_origen, id_sucursal_destino, id_usuario_envia, id_estado, fecha_envio)
            VALUES (?,?,?,2,NOW())', 'iii', [$SUC, $destino, $_SESSION['id_usuario']]);
        $trasladoId = $conn->insert_id;
        run($conn, 'INSERT INTO detalle_traslados (id_traslado, id_producto, cantidad) VALUES (?,?,?)',
            'iid', [$trasladoId, $productoId, $cantidad]);
        run($conn, 'INSERT INTO movimientos_stock
            (id_sucursal, id_producto, id_tipo_movimiento, id_usuario, cantidad, observacion)
            VALUES (?,?,?,?,?,?)', 'iiiids',
            [$SUC, $productoId, 6, $_SESSION['id_usuario'], -$cantidad, 'Solicitud admin #' . $solicitudId . '; traslado #' . $trasladoId]);
        run($conn, 'UPDATE solicitudes_traslado SET id_traslado=?, fecha_atencion=NOW()
            WHERE id_solicitud=? AND id_traslado IS NULL AND fecha_atencion IS NULL', 'ii', [$trasladoId, $solicitudId]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof RuntimeException) ir('movimientos', $exception->getMessage(), true);
        if ($exception instanceof mysqli_sql_exception) ir('movimientos', 'Error al generar el traslado desde la solicitud.', true);
        throw $exception;
    }

    ir('movimientos', 'Solicitud aceptada: traslado #' . $trasladoId . ' enviado; la otra sucursal ya puede recibirlo.');
}

if ($acc === 'rechazar_solicitud_traslado') {
    $solicitudId = (int)($_POST['id_solicitud'] ?? 0);
    if ($solicitudId <= 0) ir('movimientos', 'Solicitud de traslado inválida.', true);

    $conn->begin_transaction();
    try {
        $solicitud = run($conn, 'SELECT id_solicitud FROM solicitudes_traslado
            WHERE id_solicitud=? AND id_sucursal_origen=?
                AND id_traslado IS NULL AND fecha_atencion IS NULL
            FOR UPDATE', 'ii', [$solicitudId, $SUC])->fetch_assoc();
        if (!$solicitud) {
            throw new RuntimeException('La solicitud ya fue atendida o no corresponde a este local.');
        }

        run($conn, 'UPDATE solicitudes_traslado SET fecha_atencion=NOW()
            WHERE id_solicitud=? AND id_traslado IS NULL AND fecha_atencion IS NULL',
            'i', [$solicitudId]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof RuntimeException) ir('movimientos', $exception->getMessage(), true);
        if ($exception instanceof mysqli_sql_exception) ir('movimientos', 'Error al rechazar la solicitud de traslado.', true);
        throw $exception;
    }

    ir('movimientos', 'Solicitud de traslado rechazada. No se modificó el stock.');
}

if ($acc === 'recibir_traslado') {
    $trasladoId = (int)($_POST['id'] ?? 0);
    if ($trasladoId <= 0) ir('movimientos', 'Traslado inválido.', true);

    $conn->begin_transaction();
    try {
        // CAMBIO: bloquear el encabezado impide recibir un envío más de una vez.
        $traslado = run($conn, 'SELECT id_traslado FROM traslados
            WHERE id_traslado=? AND id_sucursal_destino=? AND id_estado=2 FOR UPDATE',
            'ii', [$trasladoId, $SUC])->fetch_assoc();
        if (!$traslado) throw new RuntimeException('Traslado inexistente o ya recibido.');
        $lineas = run($conn, 'SELECT id_producto, cantidad FROM detalle_traslados WHERE id_traslado=?', 'i', [$trasladoId])->fetch_all(MYSQLI_ASSOC);
        if (!$lineas) throw new RuntimeException('El traslado no contiene productos.');

        foreach ($lineas as $linea) {
            // CAMBIO: la recepción crea movimientos tipo 3; los triggers ingresan el stock.
            run($conn, 'INSERT INTO movimientos_stock (id_sucursal, id_producto, id_tipo_movimiento, id_usuario, cantidad, observacion) VALUES (?,?,?,?,?,?)',
                'iiiids', [$SUC, (int)$linea['id_producto'], 3, $_SESSION['id_usuario'], (float)$linea['cantidad'], 'Recepción traslado #' . $trasladoId]);
        }
        run($conn, 'UPDATE traslados SET id_estado=3, id_usuario_recibe=?, fecha_recepcion=NOW() WHERE id_traslado=? AND id_estado=2',
            'ii', [$_SESSION['id_usuario'], $trasladoId]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof RuntimeException) ir('movimientos', $exception->getMessage(), true);
        if ($exception instanceof mysqli_sql_exception) ir('movimientos', 'Error al confirmar la recepción.', true);
        throw $exception;
    }
    ir('movimientos', 'Recepción confirmada: los triggers ingresaron el stock al local.');
}

ir('movimientos', 'Acción no reconocida.', true);
