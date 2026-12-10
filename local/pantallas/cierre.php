<?php
$totC = ['n' => 0, 'e' => 0, 'm' => 0, 't' => 0, 'g' => 0];
$efectivoEsperado = 0.0;
if ($cajaAbierta) {
    $totC = run($conn, 'SELECT COUNT(*) n, COALESCE(SUM(total_venta),0) g
        FROM ventas WHERE id_cierre=?', 'i', [$cajaAbierta['id_cierre']])->fetch_assoc();
    $pagos = run($conn, "SELECT
        COALESCE(SUM(CASE WHEN LOWER(fp.nombre) LIKE '%efectivo%' THEN vp.monto ELSE 0 END),0) e,
        COALESCE(SUM(CASE WHEN LOWER(fp.nombre) LIKE '%mercado%' OR LOWER(fp.nombre) LIKE '%billetera%' OR LOWER(fp.nombre) LIKE '%qr%' THEN vp.monto ELSE 0 END),0) m,
        COALESCE(SUM(CASE WHEN LOWER(fp.nombre) NOT LIKE '%efectivo%' AND LOWER(fp.nombre) NOT LIKE '%mercado%'
            AND LOWER(fp.nombre) NOT LIKE '%billetera%' AND LOWER(fp.nombre) NOT LIKE '%qr%' THEN vp.monto ELSE 0 END),0) t
        FROM ventas v JOIN venta_pagos vp ON vp.id_venta=v.id_venta
        JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE v.id_cierre=?",
        'i', [$cajaAbierta['id_cierre']])->fetch_assoc();
    $totC = array_merge($totC, $pagos);
    $efectivoEsperado = (float)$cajaAbierta['monto_inicial'] + (float)$totC['e'];
}

// CAMBIO: los cierres históricos muestran lookup de estado y rendiciones normalizadas.
$histCierres = run($conn, "SELECT c.id_cierre, c.fecha_inicio, c.fecha_fin, c.monto_inicial,
    c.rendicion_sugerida, c.rendicion_real, c.observaciones, ec.nombre estado,
    COALESCE((SELECT SUM(v.total_venta) FROM ventas v WHERE v.id_cierre=c.id_cierre),0) total_general,
    COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) LIKE '%efectivo%' THEN vp.monto ELSE 0 END)
        FROM ventas v JOIN venta_pagos vp ON vp.id_venta=v.id_venta
        JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE v.id_cierre=c.id_cierre),0) total_efectivo,
    COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) LIKE '%mercado%' OR LOWER(fp.nombre) LIKE '%billetera%' OR LOWER(fp.nombre) LIKE '%qr%' THEN vp.monto ELSE 0 END)
        FROM ventas v JOIN venta_pagos vp ON vp.id_venta=v.id_venta
        JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE v.id_cierre=c.id_cierre),0) total_mp,
    COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) NOT LIKE '%efectivo%' AND LOWER(fp.nombre) NOT LIKE '%mercado%'
        AND LOWER(fp.nombre) NOT LIKE '%billetera%' AND LOWER(fp.nombre) NOT LIKE '%qr%' THEN vp.monto ELSE 0 END)
        FROM ventas v JOIN venta_pagos vp ON vp.id_venta=v.id_venta
        JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE v.id_cierre=c.id_cierre),0) total_tarjeta
    FROM cierre_caja c JOIN estados_cierre ec ON ec.id_estado=c.id_estado
    WHERE c.id_sucursal=? ORDER BY c.id_cierre DESC LIMIT 8", 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
?>
<?php if ($cajaAbierta): ?>
    <div class="panel">
        <h3>Cierre de caja — Totales del turno</h3>
        <p class="nota">Totales calculados sobre <?= (int)$totC['n']; ?> venta(s). El efectivo esperado incluye el monto inicial más las ventas en efectivo; no es ingreso por ventas.</p>
        <div class="cierre-grid">
            <div class="tarjeta-total"><p class="etiqueta">Monto inicial</p><p class="monto"><?= fmon($cajaAbierta['monto_inicial']); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Ventas en efectivo</p><p class="monto"><?= fmon($totC['e']); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Efectivo esperado en caja</p><p class="monto"><?= fmon($efectivoEsperado); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Total Billetera virtual</p><p class="monto"><?= fmon($totC['m']); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Total Tarjeta</p><p class="monto"><?= fmon($totC['t']); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Total ventas del turno</p><p class="monto"><?= fmon($totC['g']); ?></p></div>
        </div>
        <p><a class="btn-mini" href="../informes/cierre-pdf.php?id=<?= (int)$cajaAbierta['id_cierre']; ?>" target="_blank" rel="noopener">Generar informe PDF</a></p>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="cerrar_caja">
            <div class="form-traslado form-cierre">
                <div class="campo-mini"><label>Efectivo contado al cierre (incluye monto inicial, opcional)</label>
                    <input type="number" step="0.01" min="0" name="efectivo_declarado" placeholder="Esperado: <?= fmon($efectivoEsperado); ?>"></div>
                <div class="campo-mini"><label>Observaciones (opcional)</label>
                    <input type="text" name="observaciones" placeholder='Ej: "Faltaron $10 por falta de cambio"'></div>
            </div>
            <button class="btn-primario auto" onclick="return confirm('Se cerrará la caja y el local no podrá vender hasta abrir un nuevo turno. ¿Continuar?')">Cerrar caja</button>
        </form>
    </div>
<?php else: ?>
    <div class="panel">
        <div class="aviso-caja-cerrada">Caja cerrada. Para volver a vender, abrí un nuevo turno.</div>
        <h3>Apertura de nuevo turno de caja</h3>
        <form method="POST" class="form-traslado form-apertura">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="abrir_caja">
            <div class="campo-mini"><label>Monto inicial ($)</label><input type="number" step="0.01" min="0" name="monto_inicial" value="0" required></div>
            <button class="btn-primario auto">Abrir turno de caja</button>
        </form>
    </div>
<?php endif; ?>

<h3 class="titulo-bloque">Historial de cierres del local</h3>
<div class="panel">
    <table class="tabla"><thead><tr><th>#</th><th>Apertura</th><th>Cierre</th><th>Monto inicial</th><th>Ventas efectivo</th><th>Efectivo esperado</th><th>Contado</th><th>Diferencia</th><th>Billetera</th><th>Tarjeta</th><th>Total ventas</th><th>Estado</th><th>Observ.</th><th>Informe</th></tr></thead><tbody>
    <?php foreach ($histCierres as $c): ?>
        <?php
        $efectivoEsperadoCierre = (float)$c['rendicion_sugerida'];
        $diferenciaEfectivo = $c['rendicion_real'] !== null
            ? (float)$c['rendicion_real'] - $efectivoEsperadoCierre
            : null;
        ?>
        <tr><td><?= $c['id_cierre']; ?></td><td><?= h($c['fecha_inicio']); ?></td><td><?= h($c['fecha_fin'] ?? '—'); ?></td>
        <td class="num"><?= fmon($c['monto_inicial']); ?></td><td class="num"><?= fmon($c['total_efectivo']); ?></td>
        <td class="num"><?= fmon($efectivoEsperadoCierre); ?></td>
        <td class="num"><?= $c['rendicion_real'] !== null ? fmon($c['rendicion_real']) : '—'; ?></td>
        <td class="num"><?= $diferenciaEfectivo !== null ? fmon($diferenciaEfectivo) : '—'; ?></td>
        <td class="num"><?= fmon($c['total_mp']); ?></td><td class="num"><?= fmon($c['total_tarjeta']); ?></td>
        <td class="num"><strong><?= fmon($c['total_general']); ?></strong></td>
        <td><span class="badge-caja <?= $c['estado'] === 'ABIERTA' ? 'badge-abierta' : 'badge-cerrada'; ?>"><?= h($c['estado']); ?></span></td>
        <td><?= h($c['observaciones'] ?? '—'); ?></td>
        <td><a class="btn-mini" href="../informes/cierre-pdf.php?id=<?= (int)$c['id_cierre']; ?>" target="_blank" rel="noopener">PDF</a></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
