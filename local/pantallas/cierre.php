<?php
$totC = ['n'=>0,'e'=>0,'m'=>0,'t'=>0,'g'=>0];
$efectivoEsperado = 0.0;
if ($cajaAbierta) {
    $totC = run($conn, "SELECT COUNT(*) n, COALESCE(SUM(monto_efectivo),0) e, COALESCE(SUM(monto_mp),0) m, COALESCE(SUM(monto_tarjeta),0) t, COALESCE(SUM(total_venta),0) g
        FROM ventas WHERE id_cierre=? AND estado='CONFIRMADA'", 'i', [$cajaAbierta['id_cierre']])->fetch_assoc();
    $efectivoEsperado = (float)$cajaAbierta['monto_inicial'] + (float)$totC['e'];
}
$histCierres = run($conn, 'SELECT id_cierre, fecha_apertura, fecha_cierre, monto_inicial, total_efectivo, total_mp, total_tarjeta, total_general, efectivo_declarado, estado, observaciones
    FROM cierres_caja WHERE id_sucursal=? ORDER BY id_cierre DESC LIMIT 8', 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
?>
<?php if ($cajaAbierta): ?>
    <div class="panel">
        <h3>Cierre de caja — Totales del turno (HU3 / RF01)</h3>
        <p class="nota">Totales calculados sobre <?= (int)$totC['n']; ?> venta(s). El efectivo esperado incluye el monto inicial más las ventas en efectivo; no es ingreso por ventas.</p>
        <div class="cierre-grid">
            <div class="tarjeta-total"><p class="etiqueta">Monto inicial</p><p class="monto"><?= fmon($cajaAbierta['monto_inicial']); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Ventas en efectivo</p><p class="monto"><?= fmon($totC['e']); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Efectivo esperado en caja</p><p class="monto"><?= fmon($efectivoEsperado); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Total Billetera virtual</p><p class="monto"><?= fmon($totC['m']); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Total Tarjeta</p><p class="monto"><?= fmon($totC['t']); ?></p></div>
            <div class="tarjeta-total"><p class="etiqueta">Total ventas del turno</p><p class="monto"><?= fmon($totC['g']); ?></p></div>
        </div>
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
        <div class="aviso-caja-cerrada">Caja cerrada. Para volver a vender, abrí un nuevo turno (HU3).</div>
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
    <table class="tabla"><thead><tr><th>#</th><th>Apertura</th><th>Cierre</th><th>Monto inicial</th><th>Ventas efectivo</th><th>Efectivo esperado</th><th>Contado</th><th>Diferencia</th><th>Billetera</th><th>Tarjeta</th><th>Total ventas</th><th>Estado</th><th>Observ.</th></tr></thead><tbody>
    <?php foreach ($histCierres as $c): ?>
        <?php
        $efectivoEsperadoCierre = (float)$c['monto_inicial'] + (float)$c['total_efectivo'];
        $diferenciaEfectivo = $c['efectivo_declarado'] !== null
            ? (float)$c['efectivo_declarado'] - $efectivoEsperadoCierre
            : null;
        ?>
        <tr><td><?= $c['id_cierre']; ?></td><td><?= h($c['fecha_apertura']); ?></td><td><?= h($c['fecha_cierre'] ?? '—'); ?></td>
        <td class="num"><?= fmon($c['monto_inicial']); ?></td><td class="num"><?= fmon($c['total_efectivo']); ?></td>
        <td class="num"><?= fmon($efectivoEsperadoCierre); ?></td>
        <td class="num"><?= $c['efectivo_declarado'] !== null ? fmon($c['efectivo_declarado']) : '—'; ?></td>
        <td class="num"><?= $diferenciaEfectivo !== null ? fmon($diferenciaEfectivo) : '—'; ?></td>
        <td class="num"><?= fmon($c['total_mp']); ?></td><td class="num"><?= fmon($c['total_tarjeta']); ?></td>
        <td class="num"><strong><?= fmon($c['total_general']); ?></strong></td>
        <td><span class="badge-caja <?= $c['estado'] === 'ABIERTA' ? 'badge-abierta' : 'badge-cerrada'; ?>"><?= h($c['estado']); ?></span></td>
        <td><?= h($c['observaciones'] ?? '—'); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>