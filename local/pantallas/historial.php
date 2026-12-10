<?php
$cajaFiltro = (int)($_GET['caja'] ?? 0);
// CAMBIO: el historial usa fecha_hora, venta_pagos normalizada y lookup de cierre.
$turnos = run($conn, 'SELECT c.id_cierre, c.fecha_inicio AS fecha_apertura, c.fecha_fin AS fecha_cierre,
    ec.nombre estado, u.usuario
    FROM cierre_caja c JOIN estados_cierre ec ON ec.id_estado=c.id_estado
    JOIN usuarios u ON u.id_usuario=c.id_usuario
    WHERE c.id_sucursal=? ORDER BY c.fecha_inicio DESC', 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
$cajasDisponibles = $turnos;
$cajaAbiertaId = 0;
foreach ($turnos as $turno) {
    if ($turno['estado'] === 'ABIERTA') {
        $cajaAbiertaId = (int)$turno['id_cierre'];
        break;
    }
}
$cajaConsultada = $cajaFiltro > 0 ? $cajaFiltro : $cajaAbiertaId;
$actualizarEnVivo = false;
foreach ($cajasDisponibles as $turno) {
    if ((int)$turno['id_cierre'] === $cajaConsultada && $turno['estado'] === 'ABIERTA') {
        $actualizarEnVivo = true;
        break;
    }
}
$ventasWhere = 'v.id_sucursal=? AND v.id_cierre=?';
$ventasTypes = 'ii';
$ventasParams = [$SUC, $cajaConsultada];
if ($cajaConsultada > 0) {
    $ventasSql = "SELECT v.id_venta, v.id_cierre, v.fecha_hora AS fecha, u.usuario, v.total_venta,
    (SELECT COUNT(*) FROM ventas anterior
     WHERE anterior.id_cierre=v.id_cierre
       AND (anterior.fecha_hora<v.fecha_hora OR (anterior.fecha_hora=v.fecha_hora AND anterior.id_venta<=v.id_venta))) numero_venta_caja
    FROM ventas v JOIN usuarios u ON u.id_usuario=v.id_usuario
    WHERE $ventasWhere ORDER BY v.fecha_hora DESC, v.id_venta DESC";
    $ventas = run($conn, $ventasSql, $ventasTypes, $ventasParams)->fetch_all(MYSQLI_ASSOC);
} else {
    $ventas = [];
}
$ventasPorTurno = [];
$posicionesVentas = [];
foreach ($ventas as $venta) {
    $venta['productos'] = [];
    $venta['pagos'] = [];
    $ventasPorTurno[$venta['id_cierre']][] = $venta;
    $posicionesVentas[$venta['id_venta']] = [$venta['id_cierre'], count($ventasPorTurno[$venta['id_cierre']]) - 1];
}

if ($ventas) {
    $detalles = run($conn, "SELECT d.id_venta, p.nombre, d.cantidad, um.simbolo AS unidad_medida
        FROM detalle_ventas d JOIN ventas v ON v.id_venta=d.id_venta
        JOIN productos p ON p.id_producto=d.id_producto
        JOIN unidades_medida um ON um.id_unidad=p.id_unidad
        WHERE $ventasWhere ORDER BY p.nombre", $ventasTypes, $ventasParams)->fetch_all(MYSQLI_ASSOC);
    foreach ($detalles as $detalle) {
        $posicion = $posicionesVentas[$detalle['id_venta']] ?? null;
        if ($posicion !== null) {
            $ventasPorTurno[$posicion[0]][$posicion[1]]['productos'][] = $detalle;
        }
    }
    $pagos = run($conn, "SELECT vp.id_venta, fp.nombre AS nombre_forma, vp.monto AS monto_final,
            vp.monto_base, vp.cantidad_cuotas, vp.recargo_porcentaje, vp.descuento_porcentaje
        FROM venta_pagos vp JOIN ventas v ON v.id_venta=vp.id_venta
        JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago
        WHERE $ventasWhere ORDER BY vp.id_venta, vp.id_forma_pago", $ventasTypes, $ventasParams)->fetch_all(MYSQLI_ASSOC);
    foreach ($pagos as $pago) {
        $posicion = $posicionesVentas[$pago['id_venta']] ?? null;
        if ($posicion !== null) {
            $ventasPorTurno[$posicion[0]][$posicion[1]]['pagos'][] = $pago;
        }
    }
}

if ($cajaConsultada > 0) {
    $turnos = array_values(array_filter($turnos, static function ($turno) use ($cajaConsultada) {
        return (int)$turno['id_cierre'] === $cajaConsultada;
    }));
}
?>
<div class="historial-encabezado">
    <div><h3>Historial de ventas por caja</h3><p class="nota">La caja abierta se actualiza automáticamente. Elegí una caja cerrada para consultar su historial.</p></div>
    <?php if ($actualizarEnVivo): ?><span class="historial-vivo"><span></span> En vivo</span><?php endif; ?>
</div>
<form class="filtros historial-filtros" method="GET">
    <input type="hidden" name="sec" value="historial">
    <div class="campo-mini"><label>Número de caja</label><select name="caja">
        <option value="0">Seleccioná una caja</option>
        <?php foreach ($cajasDisponibles as $turno): ?>
            <option value="<?= (int)$turno['id_cierre']; ?>" <?= $cajaConsultada === (int)$turno['id_cierre'] ? 'selected' : ''; ?>>
                Caja #<?= (int)$turno['id_cierre']; ?> — <?= h(date('d/m/Y', strtotime($turno['fecha_apertura']))); ?> (<?= h($turno['estado']); ?>)
            </option>
        <?php endforeach; ?>
    </select></div>
    <button class="btn-primario auto">Buscar</button>
    <a class="btn-primario auto" href="?sec=historial">Limpiar</a>
</form>
<?php if ($cajaConsultada <= 0): ?>
    <div class="panel historial-vacio"><h3>No hay una caja abierta</h3><p>Seleccioná una caja cerrada para consultar sus ventas.</p></div>
<?php elseif (!$turnos): ?>
    <div class="panel historial-vacio"><h3>No hay cajas para esos filtros</h3><p>Probá con otra caja o fecha.</p></div>
<?php else: ?>
    <?php foreach ($turnos as $turno):
        $ventasTurno = $ventasPorTurno[$turno['id_cierre']] ?? [];
        $totalTurno = array_sum(array_column($ventasTurno, 'total_venta'));
        $unidadesTurno = 0.0;
        foreach ($ventasTurno as $venta) foreach ($venta['productos'] as $producto) $unidadesTurno += (float)$producto['cantidad'];
    ?>
    <section class="historial-turno">
        <header class="turno-cabecera">
            <div><span class="turno-numero">Caja #<?= (int)$turno['id_cierre']; ?></span>
                <h3><?= h($turno['estado'] === 'ABIERTA' ? 'Turno abierto' : 'Turno cerrado'); ?></h3>
                <p>Encargado: <?= h($turno['usuario']); ?></p></div>
            <div class="turno-horarios"><span>Apertura <strong><?= h(date('d/m/Y H:i', strtotime($turno['fecha_apertura']))); ?></strong></span>
                <span>Cierre <strong><?= $turno['fecha_cierre'] ? h(date('d/m/Y H:i', strtotime($turno['fecha_cierre']))) : 'En curso'; ?></strong></span></div>
            <div class="turno-total"><span><?= count($ventasTurno); ?> ventas · <?= fcant($unidadesTurno); ?> productos</span><strong><?= fmon($totalTurno); ?></strong></div>
        </header>
        <?php if (!$ventasTurno): ?>
            <p class="turno-sin-ventas">No hay ventas para esta caja en la fecha seleccionada.</p>
        <?php else: ?>
        <div class="historial-tabla-wrap"><table class="tabla historial-tabla">
            <thead><tr><th>Venta / hora</th><th>Productos</th><th>Medios de pago</th><th class="num">Total</th></tr></thead>
            <tbody><?php foreach ($ventasTurno as $venta): ?>
                <tr><td><div class="venta-referencia"><strong>Venta #<?= (int)$venta['numero_venta_caja']; ?></strong><small><?= h(date('d/m/Y H:i:s', strtotime($venta['fecha']))); ?> · <?= h($venta['usuario']); ?></small></div></td>
                    <td><?php if ($venta['productos']): ?><div class="venta-productos"><?php foreach ($venta['productos'] as $producto): ?>
                        <div class="detalle-linea"><span><?= h($producto['nombre']); ?></span><strong><?= fcant($producto['cantidad']); ?> <?= h($producto['unidad_medida']); ?></strong></div>
                    <?php endforeach; ?></div><?php else: ?><span class="texto-suave">Detalle no disponible</span><?php endif; ?></td>
                    <td><?php if ($venta['pagos']): foreach ($venta['pagos'] as $pago): ?>
                        <span class="pago-linea"><?= h($pago['nombre_forma']); ?><?= (int)$pago['cantidad_cuotas'] > 1 ? ' · ' . (int)$pago['cantidad_cuotas'] . ' cuotas' : ''; ?>
                            <?php if ((float)$pago['recargo_porcentaje'] > 0): ?><small>Base <?= fmon($pago['monto_base']); ?> · recargo <?= h($pago['recargo_porcentaje']); ?>%</small>
                            <?php elseif ((float)$pago['descuento_porcentaje'] > 0): ?><small>Base <?= fmon($pago['monto_base']); ?> · descuento <?= h($pago['descuento_porcentaje']); ?>%</small><?php endif; ?>
                            <strong><?= fmon($pago['monto_final']); ?></strong></span>
                    <?php endforeach; else: ?>
                        <small class="texto-suave">Sin desglose de pago registrado para esta venta.</small>
                    <?php endif; ?></td>
                    <td class="num"><strong><?= fmon($venta['total_venta']); ?></strong></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <?php if ($actualizarEnVivo): ?>
        <script>window.setTimeout(function(){ window.location.reload(); }, 15000);</script>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
<?php endif; ?>
