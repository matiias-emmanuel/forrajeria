<?php
$sucursales = run($conn, 'SELECT * FROM sucursales ORDER BY id_sucursal')->fetch_all(MYSQLI_ASSOC);
$productos = run($conn, 'SELECT * FROM productos WHERE activo=1 ORDER BY nombre')->fetch_all(MYSQLI_ASSOC);
$stk = run($conn, 'SELECT id_sucursal, id_producto, cantidad FROM stock')->fetch_all(MYSQLI_ASSOC);
$mapStk = [];
foreach ($stk as $r) {
    $mapStk[$r['id_producto']][$r['id_sucursal']] = (float)$r['cantidad'];
}
$movs = run($conn, "SELECT a.fecha, s.nombre suc, p.nombre prod, a.tipo, a.cantidad, u.usuario, a.motivo
    FROM ajustes a JOIN sucursales s ON s.id_sucursal=a.id_sucursal JOIN productos p ON p.id_producto=a.id_producto
    JOIN usuarios u ON u.id_usuario=a.id_usuario ORDER BY a.fecha DESC LIMIT 12")->fetch_all(MYSQLI_ASSOC);
?>
<div class="toolbar">
    <h3>Stock centralizado por sucursal</h3>
    <button class="btn-primario auto" onclick="document.getElementById('modalAjuste').hidden=false">Registrar compra / ajuste</button>
</div>
<div class="panel">
    <table class="tabla"><thead><tr><th>Producto</th><?php foreach ($sucursales as $s): ?><th><?= h($s['nombre']); ?></th><?php endforeach; ?><th>Total</th></tr></thead>
    <tbody>
    <?php foreach ($productos as $p): $tot = 0; ?>
        <tr><td><?= h($p['nombre']); ?></td>
        <?php foreach ($sucursales as $s): $c = $mapStk[$p['id_producto']][$s['id_sucursal']] ?? 0; $tot += $c; ?>
            <td class="num <?= $c <= $p['stock_minimo'] ? 'bajo' : ''; ?>"><?= number_format($c, 3); ?></td>
        <?php endforeach; ?>
        <td class="num"><strong><?= number_format($tot, 3); ?></strong></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<h3 class="titulo-bloque">Últimos movimientos (auditoría)</h3>
<div class="panel">
    <table class="tabla"><thead><tr><th>Fecha</th><th>Sucursal</th><th>Producto</th><th>Tipo</th><th>Cantidad</th><th>Usuario</th><th>Motivo</th></tr></thead>
    <tbody>
    <?php foreach ($movs as $m): ?>
        <tr><td><?= h($m['fecha']); ?></td><td><?= h($m['suc']); ?></td><td><?= h($m['prod']); ?></td>
        <td><?= h($m['tipo']); ?></td><td class="num"><?= $m['cantidad']; ?></td><td><?= h($m['usuario']); ?></td><td><?= h($m['motivo'] ?? '—'); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<div class="modal-overlay" id="modalAjuste" hidden>
    <div class="modal">
        <h3>Registrar compra / ajuste de stock</h3>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="guardar_ajuste">
            <div class="form-grid">
                <div class="campo-mini"><label>Sucursal</label><select name="sucursal" required>
                    <?php foreach ($sucursales as $s): ?><option value="<?= $s['id_sucursal']; ?>"><?= h($s['nombre']); ?></option><?php endforeach; ?>
                </select></div>
                <div class="campo-mini"><label>Producto</label><select name="producto" required>
                    <?php foreach ($productos as $p): ?><option value="<?= $p['id_producto']; ?>"><?= h($p['nombre']); ?></option><?php endforeach; ?>
                </select></div>
                <div class="campo-mini full"><label>Tipo</label><select name="tipo">
                    <option value="ENTRADA">Compra Proveedor / Ajuste positivo (entrada +)</option>
                    <option value="SALIDA">Merma / Rotura / Vencimiento (salida −)</option>
                    <option value="CORRECCION">Corrección de conteo (±, admite negativo)</option>
                </select></div>
                <div class="campo-mini"><label>Cantidad</label><input type="number" step="0.001" name="cantidad" required></div>
                <div class="campo-mini full"><label>Motivo</label><input type="text" name="motivo" placeholder="Ej: Compra factura 0001-234"></div>
            </div>
            <div class="modal-botones">
                <button type="button" class="btn-secundario" onclick="document.getElementById('modalAjuste').hidden=true">Cancelar</button>
                <button class="btn-primario">Registrar</button>
            </div>
        </form>
    </div>
</div>