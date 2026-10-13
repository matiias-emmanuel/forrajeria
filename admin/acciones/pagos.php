<?php
if ($acc === 'nueva_forma_pago') {
    $nombre = trim($_POST['nombre']);
    if ($nombre === '') ir('pagos', 'Ingresá un nombre para la forma de pago.', true);

    $recargo = (float)($_POST['recargo'] ?? 0);
    $descuento = (float)($_POST['descuento'] ?? 0);
    try {
        run($conn, 'INSERT INTO formas_pago (nombre, comision_añadida, descuento) VALUES (?,?,?)', 'sdd', [$nombre, $recargo, $descuento]);
    } catch (mysqli_sql_exception $exception) {
        ir('pagos', 'Esa forma de pago ya existe.', true);
    }
    ir('pagos', 'Forma de pago agregada.');
}

if ($acc === 'guardar_forma_pago') {
    $recargo = (float)($_POST['recargo'] ?? 0);
    $descuento = (float)($_POST['descuento'] ?? 0);
    if ($recargo < 0 || $descuento < 0 || $recargo > 100 || $descuento > 100) {
        ir('pagos', 'Los porcentajes deben estar entre 0 y 100.', true);
    }
    run($conn, 'UPDATE formas_pago SET comision_añadida=?, descuento=? WHERE id_forma_pago=?', 'ddi',
        [$recargo, $descuento, (int)$_POST['id']]);
    ir('pagos', 'Porcentajes actualizados: rigen al instante en el POS (RF01).');
}

if ($acc === 'toggle_forma_pago') {
    run($conn, 'UPDATE formas_pago SET activa = 1 - activa WHERE id_forma_pago=?', 'i', [(int)$_POST['id']]);
    ir('pagos', 'Forma de pago actualizada.');
}

ir('pagos', 'Acción no reconocida.', true);