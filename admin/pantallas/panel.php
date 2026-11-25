<?php
// CAMBIO: panel actualizado a fecha_hora y estados lookup, sin filtros por ENUM.
$r = run($conn, "SELECT COALESCE(SUM(total_venta),0) t FROM ventas WHERE DATE(fecha_hora)=CURDATE()");
$totalHoy = (float)$r->fetch_assoc()['t'];
$r = run($conn, "SELECT COUNT(*) n FROM traslados t JOIN estados_traslado et ON et.id_estado=t.id_estado WHERE et.nombre='EN_TRANSITO'");
$nTrans = (int)$r->fetch_assoc()['n'];
$panelSuc = run($conn, "SELECT s.id_sucursal, s.nombre, s.activa,
    (SELECT COALESCE(SUM(v.total_venta),0) FROM ventas v WHERE v.id_sucursal=s.id_sucursal AND DATE(v.fecha_hora)=CURDATE()) venta_hoy,
    (SELECT COUNT(*) FROM cierre_caja c JOIN estados_cierre ec ON ec.id_estado=c.id_estado
        WHERE c.id_sucursal=s.id_sucursal AND ec.nombre='ABIERTA') caja
    FROM sucursales s ORDER BY s.id_sucursal")->fetch_all(MYSQLI_ASSOC);
// CAMBIO: LEFT JOIN incluye productos/sucursales sin fila física de stock (saldo cero).
$bajos = run($conn, "SELECT p.id_producto, p.nombre, um.simbolo unidad, s.id_sucursal id_sucursal_baja, s.nombre suc,
        COALESCE(st.cantidad,0) cantidad, p.stock_minimo,
        (SELECT src.id_sucursal
         FROM sucursales src
         LEFT JOIN stock src_st ON src_st.id_producto=p.id_producto AND src_st.id_sucursal=src.id_sucursal
         WHERE src.activa=1 AND src.id_sucursal<>s.id_sucursal
           AND COALESCE(src_st.cantidad,0)>p.stock_minimo
         ORDER BY COALESCE(src_st.cantidad,0)-p.stock_minimo DESC, src.id_sucursal
         LIMIT 1) id_sucursal_recomendada,
        (SELECT src.nombre
         FROM sucursales src
         LEFT JOIN stock src_st ON src_st.id_producto=p.id_producto AND src_st.id_sucursal=src.id_sucursal
         WHERE src.activa=1 AND src.id_sucursal<>s.id_sucursal
           AND COALESCE(src_st.cantidad,0)>p.stock_minimo
         ORDER BY COALESCE(src_st.cantidad,0)-p.stock_minimo DESC, src.id_sucursal
         LIMIT 1) sucursal_recomendada,
        (SELECT LEAST(p.stock_minimo-COALESCE(st.cantidad,0), COALESCE(src_st.cantidad,0)-p.stock_minimo)
         FROM sucursales src
         LEFT JOIN stock src_st ON src_st.id_producto=p.id_producto AND src_st.id_sucursal=src.id_sucursal
         WHERE src.activa=1 AND src.id_sucursal<>s.id_sucursal
           AND COALESCE(src_st.cantidad,0)>p.stock_minimo
         ORDER BY COALESCE(src_st.cantidad,0)-p.stock_minimo DESC, src.id_sucursal
         LIMIT 1) cantidad_recomendada
    FROM productos p CROSS JOIN sucursales s
    JOIN unidades_medida um ON um.id_unidad=p.id_unidad
    LEFT JOIN stock st ON st.id_producto=p.id_producto AND st.id_sucursal=s.id_sucursal
    WHERE p.activo=1 AND s.activa=1 AND COALESCE(st.cantidad,0)<p.stock_minimo")->fetch_all(MYSQLI_ASSOC);
$transitos = run($conn, "SELECT t.id_traslado, so.nombre origen, sd.nombre destino,
    (SELECT GROUP_CONCAT(CONCAT(CAST(d.cantidad AS DECIMAL(12,2)),' × ',p.nombre) SEPARATOR ' · ')
     FROM detalle_traslados d JOIN productos p ON p.id_producto=d.id_producto WHERE d.id_traslado=t.id_traslado) dets
    FROM traslados t JOIN sucursales so ON so.id_sucursal=t.id_sucursal_origen
    JOIN sucursales sd ON sd.id_sucursal=t.id_sucursal_destino
    JOIN estados_traslado et ON et.id_estado=t.id_estado WHERE et.nombre='EN_TRANSITO'")->fetch_all(MYSQLI_ASSOC);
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
        <div class="alerta-item roja alerta-stock-bajo">
            <div><strong><?= h($b['nombre']); ?></strong><span class="alerta-stock-detalle"><?= h($b['suc']); ?>: <?= fcant($b['cantidad']); ?> (mín. <?= fcant($b['stock_minimo']); ?>)</span></div>
            <div class="alerta-recomendacion">
                <?php if ($b['sucursal_recomendada'] !== null): ?>
                    <span>Sugerencia de movimiento: solicitar <?= fcant($b['cantidad_recomendada']); ?> <?= h($b['unidad']); ?> a <?= h($b['sucursal_recomendada']); ?>.</span>
                    <form method="POST" class="form-solicitud-traslado">
                        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
                        <input type="hidden" name="accion" value="solicitar_traslado">
                        <input type="hidden" name="producto" value="<?= (int)$b['id_producto']; ?>">
                        <input type="hidden" name="sucursal_origen" value="<?= (int)$b['id_sucursal_recomendada']; ?>">
                        <input type="hidden" name="sucursal_destino" value="<?= (int)$b['id_sucursal_baja']; ?>">
                        <button class="btn-mini">Enviar solicitud</button>
                    </form>
                <?php else: ?>
                    Sin sucursal con excedente disponible para este producto.
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <?php foreach ($transitos as $t): ?>
        <div class="alerta-item"><span><?= h($t['origen']); ?> → <?= h($t['destino']); ?></span><span><?= h($t['dets']); ?></span></div>
    <?php endforeach; ?>
    <?php if (!count($bajos) && !count($transitos)): ?><p class="nota">Sin alertas operativas.</p><?php endif; ?>
</div>