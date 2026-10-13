<?php
if ($acc === 'cerrar_caja') {
    $cierre = run($conn, "SELECT id_cierre FROM cierres_caja WHERE id_sucursal=? AND estado='ABIERTA'", 'i', [$SUC])->fetch_assoc();
    if (!$cierre) ir('cierre', 'No hay caja abierta para cerrar.', true);

    $totales = run($conn, "SELECT COALESCE(SUM(monto_efectivo),0) e, COALESCE(SUM(monto_mp),0) m, COALESCE(SUM(monto_tarjeta),0) t, COALESCE(SUM(total_venta),0) g
        FROM ventas WHERE id_cierre=? AND estado='CONFIRMADA'", 'i', [$cierre['id_cierre']])->fetch_assoc();
    $efectivoDeclarado = trim($_POST['efectivo_declarado'] ?? '') !== '' ? (float)$_POST['efectivo_declarado'] : null;
    run($conn, "UPDATE cierres_caja SET estado='CERRADA', fecha_cierre=NOW(), total_efectivo=?, total_mp=?, total_tarjeta=?, total_general=?, efectivo_declarado=?, observaciones=? WHERE id_cierre=?",
        'ddddssi', [$totales['e'], $totales['m'], $totales['t'], $totales['g'], $efectivoDeclarado, trim($_POST['observaciones'] ?? '') ?: null, $cierre['id_cierre']]);
    ir('cierre', 'Caja cerrada correctamente (HU3).');
}

if ($acc === 'abrir_caja') {
    if (run($conn, "SELECT id_cierre FROM cierres_caja WHERE id_sucursal=? AND estado='ABIERTA'", 'i', [$SUC])->num_rows) {
        ir('cierre', 'Ya hay una caja abierta.', true);
    }
    run($conn, 'INSERT INTO cierres_caja (id_sucursal, id_usuario, fecha_apertura, monto_inicial) VALUES (?,?,NOW(),?)',
        'iid', [$SUC, $_SESSION['id_usuario'], (float)($_POST['monto_inicial'] ?? 0)]);
    ir('cierre', 'Nuevo turno de caja abierto. ¡A vender!');
}

ir('cierre', 'Acción no reconocida.', true);