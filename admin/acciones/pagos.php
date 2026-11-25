<?php
if ($acc === 'nueva_forma_pago') {
    $nombre = trim($_POST['nombre']);
    if ($nombre === '') ir('pagos', 'Ingresá un nombre para la forma de pago.', true);

    $recargoEntrada = $_POST['recargo'] ?? '0';
    $descuentoEntrada = $_POST['descuento'] ?? '0';
    if (!is_numeric($recargoEntrada) || !is_numeric($descuentoEntrada)) {
        ir('pagos', 'Ingresá porcentajes válidos.', true);
    }
    $recargo = (float)$recargoEntrada;
    $descuento = (float)$descuentoEntrada;
    if (!is_finite($recargo) || !is_finite($descuento) || $recargo < 0 || $descuento < 0
        || $recargo > 100 || $descuento > 100 || ($recargo > 0 && $descuento > 0)) {
        ir('pagos', 'Ingresá un recargo o un descuento entre 0 y 100, no ambos.', true);
    }
    try {
        run($conn, 'INSERT INTO formas_pago (nombre, comision_añadida, descuento) VALUES (?,?,?)', 'sdd', [$nombre, $recargo, $descuento]);
    } catch (mysqli_sql_exception $exception) {
        ir('pagos', 'Esa forma de pago ya existe.', true);
    }
    ir('pagos', 'Forma de pago agregada.');
}

if ($acc === 'guardar_forma_pago') {
    $id = (int)($_POST['id'] ?? 0);
    $nombre = trim($_POST['nombre'] ?? '');
    if ($id <= 0 || $nombre === '' || strlen($nombre) > 50) {
        ir('pagos', 'Ingresá un nombre válido para la forma de pago.', true);
    }
    if (run($conn, 'SELECT id_forma_pago FROM formas_pago WHERE nombre=? AND id_forma_pago<>?', 'si', [$nombre, $id])->fetch_assoc()) {
        ir('pagos', 'Ya existe otra forma de pago con ese nombre.', true);
    }

    $recargoEntrada = $_POST['recargo'] ?? '0';
    $descuentoEntrada = $_POST['descuento'] ?? '0';
    if (!is_numeric($recargoEntrada) || !is_numeric($descuentoEntrada)) {
        ir('pagos', 'Ingresá porcentajes válidos.', true);
    }
    $recargo = (float)$recargoEntrada;
    $descuento = (float)$descuentoEntrada;
    if (!is_finite($recargo) || !is_finite($descuento) || $recargo < 0 || $descuento < 0
        || $recargo > 100 || $descuento > 100 || ($recargo > 0 && $descuento > 0)) {
        ir('pagos', 'Ingresá un recargo o un descuento entre 0 y 100, no ambos.', true);
    }
    run($conn, 'UPDATE formas_pago SET nombre=?, comision_añadida=?, descuento=? WHERE id_forma_pago=?', 'sddi',
        [$nombre, $recargo, $descuento, $id]);
    ir('pagos', 'Forma de pago actualizada: nombre y porcentajes rigen al instante en el POS.');
}

if ($acc === 'toggle_forma_pago') {
    run($conn, 'UPDATE formas_pago SET activa = 1 - activa WHERE id_forma_pago=?', 'i', [(int)$_POST['id']]);
    ir('pagos', 'Forma de pago actualizada.');
}

ir('pagos', 'Acción no reconocida.', true);