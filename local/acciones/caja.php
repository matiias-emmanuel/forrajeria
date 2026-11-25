<?php
if ($acc === 'cerrar_caja') {
    $conn->begin_transaction();
    try {
        // CAMBIO: el estado de cierre se consulta/actualiza mediante id_estado.
        $cierre = run($conn, "SELECT c.id_cierre, c.monto_inicial FROM cierre_caja c
            JOIN estados_cierre ec ON ec.id_estado=c.id_estado
            WHERE c.id_sucursal=? AND ec.nombre='ABIERTA' FOR UPDATE", 'i', [$SUC])->fetch_assoc();
        if (!$cierre) throw new RuntimeException('No hay caja abierta para cerrar.');

        $totales = run($conn, 'SELECT COUNT(*) n, COALESCE(SUM(total_venta),0) g
            FROM ventas WHERE id_cierre=?', 'i', [$cierre['id_cierre']])->fetch_assoc();
        // CAMBIO: los importes por medio de pago residen en venta_pagos.
        $pagos = run($conn, "SELECT
            COALESCE(SUM(CASE WHEN LOWER(fp.nombre) LIKE '%efectivo%' THEN vp.monto ELSE 0 END),0) e,
            COALESCE(SUM(CASE WHEN LOWER(fp.nombre) LIKE '%mercado%' OR LOWER(fp.nombre) LIKE '%billetera%' OR LOWER(fp.nombre) LIKE '%qr%' THEN vp.monto ELSE 0 END),0) m,
            COALESCE(SUM(CASE WHEN LOWER(fp.nombre) NOT LIKE '%efectivo%' AND LOWER(fp.nombre) NOT LIKE '%mercado%'
                AND LOWER(fp.nombre) NOT LIKE '%billetera%' AND LOWER(fp.nombre) NOT LIKE '%qr%' THEN vp.monto ELSE 0 END),0) t
            FROM ventas v JOIN venta_pagos vp ON vp.id_venta=v.id_venta
            JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago
            WHERE v.id_cierre=?", 'i', [$cierre['id_cierre']])->fetch_assoc();
        $esperado = (float)$cierre['monto_inicial'] + (float)$pagos['e'];
        $declarado = trim($_POST['efectivo_declarado'] ?? '');
        $observaciones = trim($_POST['observaciones'] ?? '') ?: null;
        if ($declarado === '') {
            run($conn, 'UPDATE cierre_caja SET id_estado=2, fecha_fin=NOW(), rendicion_sugerida=?, rendicion_real=NULL, observaciones=? WHERE id_cierre=?',
                'dsi', [$esperado, $observaciones, $cierre['id_cierre']]);
        } else {
            run($conn, 'UPDATE cierre_caja SET id_estado=2, fecha_fin=NOW(), rendicion_sugerida=?, rendicion_real=?, observaciones=? WHERE id_cierre=?',
                'ddsi', [$esperado, (float)$declarado, $observaciones, $cierre['id_cierre']]);
        }
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof RuntimeException) ir('cierre', $exception->getMessage(), true);
        if ($exception instanceof mysqli_sql_exception) ir('cierre', 'Error al cerrar la caja.', true);
        throw $exception;
    }
    ir('cierre', 'Caja cerrada correctamente (HU3).');
}

if ($acc === 'abrir_caja') {
    $montoInicial = (float)($_POST['monto_inicial'] ?? 0);
    if ($montoInicial < 0) ir('cierre', 'El monto inicial no puede ser negativo.', true);
    $conn->begin_transaction();
    try {
        // CAMBIO: serializar aperturas por sucursal para impedir dos cajas abiertas en paralelo.
        run($conn, 'SELECT id_sucursal FROM sucursales WHERE id_sucursal=? FOR UPDATE', 'i', [$SUC]);
        $abierta = run($conn, "SELECT c.id_cierre FROM cierre_caja c
            JOIN estados_cierre ec ON ec.id_estado=c.id_estado
            WHERE c.id_sucursal=? AND ec.nombre='ABIERTA' FOR UPDATE", 'i', [$SUC])->fetch_assoc();
        if ($abierta) throw new RuntimeException('Ya hay una caja abierta.');
        // CAMBIO: fecha_inicio y la clave de estado reemplazan los campos ENUM antiguos.
        run($conn, 'INSERT INTO cierre_caja (id_sucursal, id_usuario, id_estado, fecha_inicio, monto_inicial) VALUES (?,?,1,NOW(),?)',
            'iid', [$SUC, $_SESSION['id_usuario'], $montoInicial]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof RuntimeException) ir('cierre', $exception->getMessage(), true);
        if ($exception instanceof mysqli_sql_exception) ir('cierre', 'Error al abrir la caja.', true);
        throw $exception;
    }
    ir('cierre', 'Nuevo turno de caja abierto. ¡A vender!');
}

ir('cierre', 'Acción no reconocida.', true);
