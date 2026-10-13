<?php
$q = trim($_GET['q'] ?? '');
$like = "%$q%";
$productos = run($conn, 'SELECT * FROM productos WHERE nombre LIKE ? OR codigo LIKE ? ORDER BY nombre', 'ss', [$like, $like])->fetch_all(MYSQLI_ASSOC);
?>
<form class="toolbar" method="GET" action="">
    <input type="hidden" name="sec" value="productos">
    <input type="search" name="q" value="<?= h($_GET['q'] ?? ''); ?>" placeholder="Buscar por nombre o código...">
    <button type="button" class="btn-primario auto" onclick="abrirProducto(0)">Nuevo producto</button>
    <button type="submit" class="btn-mini">Buscar</button>
</form>
<div class="panel">
    <table class="tabla"><thead><tr><th>Código</th><th>Producto</th><th>Unidad</th><th>P. Costo</th><th>P. Venta</th><th>Margen</th><th>Stock mín.</th><th>Estado</th><th>Acciones</th></tr></thead>
    <tbody>
    <?php foreach ($productos as $p):
        $m = $p['precio_costo'] > 0 ? (($p['precio_venta'] - $p['precio_costo']) / $p['precio_costo']) * 100 : 0;
        $cm = $m >= 25 ? 'margen-alto' : ($m >= 10 ? 'margen-med' : 'margen-bajo'); ?>
        <tr>
            <td><?= h($p['codigo'] ?? 'S/C'); ?></td><td><?= h($p['nombre']); ?></td><td><?= h($p['unidad_medida']); ?></td>
            <td class="num"><?= fmon($p['precio_costo']); ?></td><td class="num"><strong><?= fmon($p['precio_venta']); ?></strong></td>
            <td class="num <?= $cm; ?>"><?= number_format($m, 0); ?>%</td><td class="num"><?= fcant($p['stock_minimo']); ?></td>
            <td><?= $p['activo'] ? 'Activo' : 'Inactivo'; ?></td>
            <td>
                <button class="btn-mini" onclick='abrirProducto(<?= json_encode($p, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>Editar</button>
                <form method="POST" class="form-inline"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
                    <input type="hidden" name="accion" value="toggle_producto"><input type="hidden" name="id" value="<?= $p['id_producto']; ?>">
                    <button class="btn-mini gris"><?= $p['activo'] ? 'Desactivar' : 'Activar'; ?></button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<div class="modal-overlay" id="modalProducto" hidden>
    <div class="modal">
        <h3 id="tituloModalProducto">Nuevo producto</h3>
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="guardar_producto">
            <input type="hidden" name="id" id="prodId" value="0">
            <div class="form-grid">
                <div class="campo-mini full"><label>Nombre *</label><input type="text" name="nombre" id="prodNombre" required></div>
                <div class="campo-mini"><label>Código</label><input type="text" name="codigo" id="prodCodigo"></div>
                <div class="campo-mini"><label>Unidad</label><select name="unidad" id="prodUnidad"><option>UNIDAD</option><option>KG</option><option>LITRO</option></select></div>
                <div class="campo-mini"><label>Precio costo *</label><input type="number" step="0.01" min="0" name="costo" id="prodCosto" required></div>
                <div class="campo-mini"><label>Precio venta *</label><input type="number" step="0.01" min="0" name="venta" id="prodVenta" required></div>
                <div class="campo-mini"><label>Stock mínimo</label><input type="number" step="0.01" min="0" name="stock_min" id="prodMin" value="5"></div>
            </div>
            <div class="modal-botones">
                <button type="button" class="btn-secundario" onclick="document.getElementById('modalProducto').hidden=true">Cancelar</button>
                <button class="btn-primario">Guardar</button>
            </div>
        </form>
    </div>
</div>