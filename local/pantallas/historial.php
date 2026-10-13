<?php
$turnos = run($conn, "SELECT c.id_cierre, c.fecha_apertura, c.fecha_cierre, c.estado, u.usuario
    FROM cierres_caja c JOIN usuarios u ON u.id_usuario=c.id_usuario
    WHERE c.id_sucursal=? AND (DATE(c.fecha_apertura)=CURDATE() OR EXISTS (
        SELECT 1 FROM ventas v WHERE v.id_cierre=c.id_cierre AND DATE(v.fecha)=CURDATE() AND v.estado='CONFIRMADA'
    )) ORDER BY c.fecha_apertura DESC", 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
$ventasPorTurno = [];
$idsVentas = [];
if ($turnos) {
    $idsTurnos = array_map('intval', array_column($turnos, 'id_cierre'));
    $marcadores = implode(',', array_fill(0, count($idsTurnos), '?'));
    $ventasHoy = run($conn, "SELECT v.id_venta, v.id_cierre, v.fecha, u.usuario, v.total_venta,
        (SELECT COUNT(*) FROM ventas anterior
         WHERE anterior.id_cierre=v.id_cierre AND anterior.estado='CONFIRMADA'
           AND (anterior.fecha<v.fecha OR (anterior.fecha=v.fecha AND anterior.id_venta<=v.id_venta))) numero_venta_caja,
        v.monto_efectivo, v.monto_mp, v.monto_tarjeta
        FROM ventas v JOIN usuarios u ON u.id_usuario=v.id_usuario
        WHERE v.id_cierre IN ($marcadores) AND DATE(v.fecha)=CURDATE() AND v.estado='CONFIRMADA'
        ORDER BY v.fecha DESC, v.id_venta DESC", str_repeat('i', count($idsTurnos)), $idsTurnos)->fetch_all(MYSQLI_ASSOC);
    foreach ($ventasHoy as $venta) {
        $venta['productos'] = [];
        $venta['pagos'] = [];
        $ventasPorTurno[$venta['id_cierre']][] = $venta;
        $idsVentas[] = (int)$venta['id_venta'];
    }
    if ($idsVentas) {
        $marcadoresVentas = implode(',', array_fill(0, count($idsVentas), '?'));
        $typesVentas = str_repeat('i', count($idsVentas));
        $detalles = run($conn, "SELECT d.id_venta, p.nombre, d.cantidad, p.unidad_medida
            FROM detalle_ventas d JOIN productos p ON p.id_producto=d.id_producto
            WHERE d.id_venta IN ($marcadoresVentas) ORDER BY p.nombre", $typesVentas, $idsVentas)->fetch_all(MYSQLI_ASSOC);
        foreach ($detalles as $detalle) {
            foreach ($ventasPorTurno as &$ventasTurno) foreach ($ventasTurno as &$venta) {
                if ((int)$venta['id_venta'] === (int)$detalle['id_venta']) $venta['productos'][] = $detalle;
            }
            unset($ventasTurno, $venta);
        }
        $pagos = run($conn, "SELECT id_venta, nombre_forma, monto_final FROM venta_pagos
            WHERE id_venta IN ($marcadoresVentas) ORDER BY id_venta_pago", $typesVentas, $idsVentas)->fetch_all(MYSQLI_ASSOC);
        foreach ($pagos as $pago) {
            foreach ($ventasPorTurno as &$ventasTurno) foreach ($ventasTurno as &$venta) {
                if ((int)$venta['id_venta'] === (int)$pago['id_venta']) $venta['pagos'][] = $pago;
            }
            unset($ventasTurno, $venta);
        }
    }
}
?>
<div class="historial-encabezado">
    <div><h3>Ventas de hoy</h3><p class="nota">Actualización automática cada 15 segundos · <?= date('d/m/Y'); ?></p></div>
    <span class="historial-vivo"><span></span> En vivo</span>
</div>
<?php if (!$turnos): ?>
    <div class="panel historial-vacio"><h3>Sin turnos de caja hoy</h3><p>Las aperturas y ventas del día aparecerán acá.</p></div>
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
            <div class="turno-horarios"><span>Apertura <strong><?= h(date('H:i', strtotime($turno['fecha_apertura']))); ?></strong></span>
                <span>Cierre <strong><?= $turno['fecha_cierre'] ? h(date('H:i', strtotime($turno['fecha_cierre']))) : 'En curso'; ?></strong></span></div>
            <div class="turno-total"><span><?= count($ventasTurno); ?> ventas · <?= fcant($unidadesTurno); ?> productos</span><strong><?= fmon($totalTurno); ?></strong></div>
        </header>
        <?php if (!$ventasTurno): ?>
            <p class="turno-sin-ventas">Todavía no hay ventas registradas en este turno.</p>
        <?php else: ?>
        <div class="historial-tabla-wrap"><table class="tabla historial-tabla">
            <thead><tr><th>Venta / hora</th><th>Productos</th><th>Medios de pago</th><th class="num">Total</th></tr></thead>
            <tbody><?php foreach ($ventasTurno as $venta): ?>
                <tr><td><div class="venta-referencia"><strong>Venta #<?= (int)$venta['numero_venta_caja']; ?></strong><small><?= h(date('d/m/Y H:i:s', strtotime($venta['fecha']))); ?> · <?= h($venta['usuario']); ?></small></div></td>
                    <td><?php if ($venta['productos']): ?><div class="venta-productos"><?php foreach ($venta['productos'] as $producto): ?>
                        <div class="detalle-linea"><span><?= h($producto['nombre']); ?></span><strong><?= fcant($producto['cantidad']); ?> <?= h($producto['unidad_medida']); ?></strong></div>
                    <?php endforeach; ?></div><?php else: ?><span class="texto-suave">Detalle no disponible</span><?php endif; ?></td>
                    <td><?php if ($venta['pagos']): foreach ($venta['pagos'] as $pago): ?>
                        <span class="pago-linea"><?= h($pago['nombre_forma']); ?> <strong><?= fmon($pago['monto_final']); ?></strong></span>
                    <?php endforeach; else: ?>
                        <span class="pago-linea">Efectivo <strong><?= fmon($venta['monto_efectivo']); ?></strong></span>
                        <span class="pago-linea">Billetera / MP <strong><?= fmon($venta['monto_mp']); ?></strong></span>
                        <span class="pago-linea">Tarjeta <strong><?= fmon($venta['monto_tarjeta']); ?></strong></span>
                        <small class="texto-suave">Desglose detallado no disponible para esta venta anterior.</small>
                    <?php endif; ?></td>
                    <td class="num"><strong><?= fmon($venta['total_venta']); ?></strong></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
<?php endif; ?>
<script>window.setTimeout(function(){ window.location.reload(); }, 15000);</script>