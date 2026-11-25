<?php
$sucursales = run($conn, 'SELECT * FROM sucursales ORDER BY id_sucursal')->fetch_all(MYSQLI_ASSOC);
$productos = run($conn, 'SELECT * FROM productos WHERE activo=1 ORDER BY nombre')->fetch_all(MYSQLI_ASSOC);
// CAMBIO: leer stock físico permite usar la pantalla aunque todavía no estén instaladas las vistas 3FN.
$stk = run($conn, 'SELECT id_sucursal, id_producto, cantidad FROM stock')->fetch_all(MYSQLI_ASSOC);
$mapStk = [];
foreach ($stk as $r) {
    $mapStk[$r['id_producto']][$r['id_sucursal']] = (float)$r['cantidad'];
}
// CAMBIO: consultar el ledger directamente evita depender de v_movimientos_stock_completo.
$movsSql = "SELECT m.fecha, s.nombre suc, p.nombre prod, tm.nombre tipo, m.cantidad,
        u.usuario, m.observacion AS motivo
    FROM movimientos_stock m
    JOIN sucursales s ON s.id_sucursal=m.id_sucursal
    JOIN productos p ON p.id_producto=m.id_producto
    JOIN tipo_movimiento tm ON tm.id_tipo_movimiento=m.id_tipo_movimiento
    JOIN usuarios u ON u.id_usuario=m.id_usuario";
$legacyAdjustments = run($conn, "SELECT COUNT(*) existe FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ajuste_stock'")->fetch_assoc();
if ((int)$legacyAdjustments['existe'] === 1) {
    $movsSql = "SELECT fecha, suc, prod, tipo, cantidad, usuario, motivo FROM (
        SELECT m.fecha, s.nombre suc, p.nombre prod, tm.nombre tipo, m.cantidad,
            u.usuario, m.observacion motivo
        FROM movimientos_stock m
        JOIN sucursales s ON s.id_sucursal=m.id_sucursal
        JOIN productos p ON p.id_producto=m.id_producto
        JOIN tipo_movimiento tm ON tm.id_tipo_movimiento=m.id_tipo_movimiento
        JOIN usuarios u ON u.id_usuario=m.id_usuario
        UNION ALL
        SELECT a.fecha, s.nombre suc, p.nombre prod, a.tipo,
            CASE WHEN a.tipo IN ('ROTURA','PÉRDIDA','VENCIMIENTO') THEN -ABS(a.cantidad) ELSE ABS(a.cantidad) END,
            u.usuario, a.observacion
        FROM ajuste_stock a
        JOIN sucursales s ON s.id_sucursal=a.id_sucursal
        JOIN productos p ON p.id_producto=a.id_producto
        JOIN usuarios u ON u.id_usuario=a.id_usuario
    ) movimientos";
}
$movs = run($conn, $movsSql . ' ORDER BY fecha DESC LIMIT 12')->fetch_all(MYSQLI_ASSOC);
$triggersStock = (int)run($conn, "SELECT COUNT(*) total FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='movimientos_stock'
    AND TRIGGER_NAME IN ('trg_movimientos_stock_insert','trg_movimientos_stock_update','trg_movimientos_stock_delete')")
    ->fetch_assoc()['total'];
?>
<div class="toolbar">
    <h3>Stock centralizado por sucursal</h3>
    <button class="btn-primario auto" <?= $triggersStock === 3 ? 'onclick="document.getElementById(\'modalAjuste\').hidden=false"' : 'disabled'; ?>>
        Registrar compra / ajuste
    </button>
</div>
<?php if ($triggersStock !== 3): ?>
    <div class="panel aviso-caja-cerrada">
        Los triggers de movimientos de stock no están instalados. Ejecutá MIGRACION_3FN.sql antes de registrar ajustes; así el stock se actualizará automáticamente y no quedará desincronizado.
    </div>
<?php endif; ?>
<div class="panel">
    <table class="tabla"><thead><tr><th>Producto</th><?php foreach ($sucursales as $s): ?><th><?= h($s['nombre']); ?></th><?php endforeach; ?><th>Total</th></tr></thead>
    <tbody>
    <?php foreach ($productos as $p): $tot = 0; ?>
        <tr><td><?= h($p['nombre']); ?></td>
        <?php foreach ($sucursales as $s): $c = $mapStk[$p['id_producto']][$s['id_sucursal']] ?? 0; $tot += $c; ?>
            <td class="num <?= $c <= $p['stock_minimo'] ? 'bajo' : ''; ?>"><?= fcant($c); ?></td>
        <?php endforeach; ?>
        <td class="num"><strong><?= fcant($tot); ?></strong></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<h3 class="titulo-bloque">Últimos movimientos (auditoría)</h3>
<div class="panel">
    <table class="tabla"><thead><tr><th>Fecha</th><th>Sucursal</th><th>Producto</th><th>Tipo</th><th>Cantidad</th><th>Usuario</th><th>Motivo</th></tr></thead>
    <tbody>
    <?php foreach ($movs as $m): ?>
        <tr><td><?= h($m['fecha']); ?></td><td><?= h($m['suc']); ?></td><td><?= h($m['prod']); ?></td>
        <td><?= h($m['tipo']); ?></td><td class="num"><?= fcant($m['cantidad']); ?></td><td><?= h($m['usuario']); ?></td><td><?= h($m['motivo'] ?? '—'); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<div class="modal-overlay" id="modalAjuste" hidden>
    <div class="modal">
        <h3>Registrar compra / ajuste de stock</h3>
        <form method="POST" id="formAjusteStock" novalidate onsubmit="return validarCantidadAjusteStock(this)">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="guardar_ajuste">
            <div class="form-grid">
                <div class="campo-mini"><label>Sucursal</label><select name="sucursal" required>
                    <?php foreach ($sucursales as $s): ?><option value="<?= $s['id_sucursal']; ?>"><?= h($s['nombre']); ?></option><?php endforeach; ?>
                </select></div>
                <div class="campo-mini"><label>Producto</label><select name="producto" required>
                    <?php foreach ($productos as $p): ?><option value="<?= $p['id_producto']; ?>"><?= h($p['nombre']); ?></option><?php endforeach; ?>
                </select></div>
                <div class="campo-mini full"><label>Tipo</label><select name="tipo" id="tipoMovimientoStock" onchange="actualizarDireccionCorreccionStock()">
                    <option value="1">Compra Proveedor (entrada +)</option>
                    <option value="2">Ajuste positivo (entrada +)</option>
                    <option value="5">Merma / Rotura (salida −)</option>
                    <option value="7">Pérdida (salida −)</option>
                    <option value="8">Vencimiento (salida −)</option>
                    <option value="9">Corrección de conteo</option>
                </select></div>
                <div class="campo-mini full" id="direccionCorreccionStock" hidden><label>Dirección de la corrección</label><select name="direccion_correccion">
                    <option value="entrada">Aumentar stock</option>
                    <option value="salida">Disminuir stock</option>
                </select></div>
                <div class="campo-mini"><label>Cantidad</label><input type="number" step="1" min="0" name="cantidad" required onkeydown="if (event.key === '-') event.preventDefault()" oninput="if (this.value.startsWith('-')) this.value = ''; this.setCustomValidity('')"></div>
                <div class="campo-mini full"><label>Motivo</label><input type="text" name="motivo" placeholder="Ej: Compra factura 0001-234"></div>
            </div>
            <div class="modal-botones">
                <button type="button" class="btn-secundario" onclick="document.getElementById('modalAjuste').hidden=true">Cancelar</button>
                <button class="btn-primario">Registrar</button>
            </div>
        </form>
    </div>
</div>
<script>
function actualizarDireccionCorreccionStock() {
    const tipo = document.getElementById('tipoMovimientoStock');
    const direccion = document.getElementById('direccionCorreccionStock');
    const selector = direccion.querySelector('select');
    const esCorreccion = tipo.value === '9';
    direccion.hidden = !esCorreccion;
    selector.required = esCorreccion;
}

function validarCantidadAjusteStock(form) {
    const cantidad = form.elements.cantidad;
    const valor = cantidad.valueAsNumber;
    cantidad.setCustomValidity('');

    // CAMBIO: step=1 hace que las flechas avancen de a uno; la validación propia conserva decimales manuales.
    if (!Number.isFinite(valor) || valor <= 0) {
        cantidad.setCustomValidity('Ingresá una cantidad mayor que cero.');
        cantidad.reportValidity();
        return false;
    }

    for (const campo of form.elements) {
        if (campo !== cantidad && campo.willValidate && !campo.checkValidity()) {
            campo.reportValidity();
            return false;
        }
    }

    return true;
}
</script>