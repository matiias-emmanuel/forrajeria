<?php
$r = run($conn, "SELECT COALESCE(SUM(total_venta),0) t FROM ventas WHERE estado='CONFIRMADA' AND DATE(fecha)=CURDATE()");
$totalHoy = (float)$r->fetch_assoc()['t'];
$r = run($conn, "SELECT COUNT(*) n FROM traslados WHERE estado='EN_TRANSITO'");
$nTrans = (int)$r->fetch_assoc()['n'];
$panelSuc = run($conn, "SELECT s.id_sucursal, s.nombre, s.activa,
    (SELECT COALESCE(SUM(v.total_venta),0) FROM ventas v WHERE v.id_sucursal=s.id_sucursal AND DATE(v.fecha)=CURDATE() AND v.estado='CONFIRMADA') venta_hoy,
    (SELECT COUNT(*) FROM cierres_caja c WHERE c.id_sucursal=s.id_sucursal AND c.estado='ABIERTA') caja
    FROM sucursales s ORDER BY s.id_sucursal")->fetch_all(MYSQLI_ASSOC);
$bajos = run($conn, "SELECT p.nombre, s.nombre suc, st.cantidad, p.stock_minimo
    FROM stock st JOIN productos p ON p.id_producto=st.id_producto JOIN sucursales s ON s.id_sucursal=st.id_sucursal
    WHERE p.activo=1 AND st.cantidad <= p.stock_minimo")->fetch_all(MYSQLI_ASSOC);
$transitos = run($conn, "SELECT t.id_traslado, so.nombre origen, sd.nombre destino,
    (SELECT GROUP_CONCAT(CONCAT(CAST(d.cantidad AS DECIMAL(12,2)),' × ',p.nombre) SEPARATOR ' · ')
     FROM detalle_traslados d JOIN productos p ON p.id_producto=d.id_producto WHERE d.id_traslado=t.id_traslado) dets
    FROM traslados t JOIN sucursales so ON so.id_sucursal=t.id_sucursal_origen
    JOIN sucursales sd ON sd.id_sucursal=t.id_sucursal_destino WHERE t.estado='EN_TRANSITO'")->fetch_all(MYSQLI_ASSOC);
?>
<div class="kpi-grid">
    <div class="kpi verde"><p class="kpi-titulo">Ventas de hoy (3 locales)</p><p class="kpi-valor"><?= fmon($totalHoy); ?></p></div>
    <div class="kpi amarillo"><p class="kpi-titulo">Traslados en tránsito</p><p class="kpi-valor"><?= $nTrans; ?></p></div>
    <div class="kpi <?= count($bajos) ? 'rojo' : ''; ?>"><p class="kpi-titulo">Alertas de stock bajo</p><p class="kpi-valor"><?= count($bajos); ?></p></div>
</div>
<div class="suc-grid">
    <?php foreach ($panelSuc as $s): ?>
    <div class="suc-card">
        <h4><?= h($s['nombre']); ?>
            <span class="badge-caja <?= $s['caja'] ? 'badge-abierta' : 'badge-cerrada'; ?>"><?= $s['caja'] ? 'Abierta' : 'Cerrada'; ?></span>
        </h4>
        <p class="suc-venta"><?= fmon($s['venta_hoy']); ?></p>
        <small><?= $s['activa'] ? 'Sucursal activa' : 'Inactiva'; ?></small>
    </div>
    <?php endforeach; ?>
</div>
<div class="panel">
    <h3>Alertas operativas</h3>
    <?php foreach ($bajos as $b): ?>
        <div class="alerta-item roja"><span><?= h($b['nombre']); ?></span><span><?= h($b['suc']); ?>: <?= fcant($b['cantidad']); ?> (mín. <?= fcant($b['stock_minimo']); ?>)</span></div>
    <?php endforeach; ?>
    <?php foreach ($transitos as $t): ?>
        <div class="alerta-item"><span><?= h($t['origen']); ?> → <?= h($t['destino']); ?></span><span><?= h($t['dets']); ?></span></div>
    <?php endforeach; ?>
    <?php if (!count($bajos) && !count($transitos)): ?><p class="nota">Sin alertas operativas.</p><?php endif; ?>
</div>