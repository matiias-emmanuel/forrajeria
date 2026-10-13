<?php
if ($acc === 'enviar_traslado') {
    $destino = (int)$_POST['destino'];
    $productoId = (int)$_POST['producto'];
    $cantidad = (float)$_POST['cantidad'];
    if ($destino <= 0 || $productoId <= 0 || $cantidad <= 0) ir('movimientos', 'Completá destino, producto y cantidad.', true);

    $stock = (float)(run($conn, 'SELECT cantidad FROM stock WHERE id_sucursal=? AND id_producto=?', 'ii', [$SUC, $productoId])->fetch_assoc()['cantidad'] ?? 0);
    if ($cantidad > $stock) ir('movimientos', 'Stock insuficiente para realizar el traslado', true);

    $conn->begin_transaction();
    try {
        run($conn, 'INSERT INTO traslados (id_sucursal_origen, id_sucursal_destino, id_usuario_envia, observaciones) VALUES (?,?,?,?)',
            'iiis', [$SUC, $destino, $_SESSION['id_usuario'], trim($_POST['obs'] ?? '') ?: null]);
        $trasladoId = $conn->insert_id;
        run($conn, 'INSERT INTO detalle_traslados (id_traslado, id_producto, cantidad) VALUES (?,?,?)', 'iid', [$trasladoId, $productoId, $cantidad]);
        run($conn, 'UPDATE stock SET cantidad = cantidad - ? WHERE id_sucursal=? AND id_producto=?', 'dii', [$cantidad, $SUC, $productoId]);
        $conn->commit();
    } catch (mysqli_sql_exception $exception) {
        $conn->rollback();
        ir('movimientos', 'Error al enviar el traslado.', true);
    }
    ir('movimientos', 'Traslado #' . $trasladoId . ' enviado. No suma a la caja del día (HU5).');
}

if ($acc === 'recibir_traslado') {
    $trasladoId = (int)$_POST['id'];
    $lineas = run($conn, "SELECT d.id_producto, d.cantidad FROM traslados t
        JOIN detalle_traslados d ON d.id_traslado = t.id_traslado
        WHERE t.id_traslado=? AND t.id_sucursal_destino=? AND t.estado='EN_TRANSITO'", 'ii', [$trasladoId, $SUC])->fetch_all(MYSQLI_ASSOC);
    if (!$lineas) ir('movimientos', 'Traslado inexistente o ya recibido.', true);

    $conn->begin_transaction();
    try {
        foreach ($lineas as $linea) {
            run($conn, 'UPDATE stock SET cantidad = cantidad + ? WHERE id_sucursal=? AND id_producto=?', 'dii', [(float)$linea['cantidad'], $SUC, (int)$linea['id_producto']]);
        }
        run($conn, "UPDATE traslados SET estado='RECIBIDO', id_usuario_recibe=?, fecha_recepcion=NOW() WHERE id_traslado=?", 'ii', [$_SESSION['id_usuario'], $trasladoId]);
        $conn->commit();
    } catch (mysqli_sql_exception $exception) {
        $conn->rollback();
        ir('movimientos', 'Error al confirmar la recepción.', true);
    }
    ir('movimientos', 'Recepción confirmada: stock ingresado al local (HU5).');
}

ir('movimientos', 'Acción no reconocida.', true);