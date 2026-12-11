<?php
$q = trim($_GET['q'] ?? '');
// CAMBIO: la búsqueda une el catálogo de unidades y usa el código de barras normalizado.
$productos = run($conn, 'SELECT p.*, p.codigo_barra AS codigo, um.simbolo AS unidad_medida
    FROM productos p JOIN unidades_medida um ON um.id_unidad=p.id_unidad
    ORDER BY p.nombre')->fetch_all(MYSQLI_ASSOC);
$nombresProductos = run($conn, 'SELECT id_producto, nombre FROM productos')->fetch_all(MYSQLI_ASSOC);
$unidades = run($conn, 'SELECT id_unidad, nombre, simbolo FROM unidades_medida ORDER BY nombre')->fetch_all(MYSQLI_ASSOC);
?>
<form class="toolbar toolbar-productos" method="GET" action="">
    <input type="hidden" name="sec" value="productos">
    <div class="busqueda-productos">
        <div class="campo-busqueda-productos">
            <label for="buscarProductos">Buscar por nombre o código</label>
            <input type="search" id="buscarProductos" name="q" value="<?= h($_GET['q'] ?? ''); ?>" placeholder="Escribí para buscar...">
        </div>
        <button type="submit" class="btn-mini">Buscar</button>
    </div>
    <button type="button" class="btn-primario auto" onclick="abrirProducto(0)">Nuevo producto</button>
</form>
<div class="panel">
    <table class="tabla" id="tablaProductos"><thead><tr><th>Código</th><th>Producto</th><th>Unidad</th><th>P. Costo</th><th>P. Venta</th><th>Margen</th><th>Stock mín.</th><th>Estado</th><th>Acciones</th></tr></thead>
    <tbody>
    <?php foreach ($productos as $p):
        $m = $p['precio_costo'] > 0 ? (($p['precio_venta'] - $p['precio_costo']) / $p['precio_costo']) * 100 : 0;
        $cm = $m >= 25 ? 'margen-alto' : ($m >= 10 ? 'margen-med' : 'margen-bajo'); ?>
        <tr data-busqueda="<?= h((string)$p['nombre'] . ' ' . (string)($p['codigo'] ?? '')); ?>">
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
        <form method="POST" id="formProducto" novalidate onsubmit="return validarFormularioProducto(this)">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="guardar_producto">
            <input type="hidden" name="id" id="prodId" value="0">
            <div class="form-grid">
                <div class="campo-mini full"><label>Nombre *</label><input type="text" name="nombre" id="prodNombre" required></div>
                <div class="campo-mini"><label>Código (automático)</label><input type="text" id="prodCodigo" readonly placeholder="Se asigna al guardar"></div>
                <div class="campo-mini"><label>Unidad</label><select name="unidad" id="prodUnidad" required>
                    <?php foreach ($unidades as $unidad): ?><option value="<?= (int)$unidad['id_unidad']; ?>"><?= h($unidad['nombre'] . ' (' . $unidad['simbolo'] . ')'); ?></option><?php endforeach; ?>
                </select></div>
                <div class="campo-mini"><label>Precio costo *</label><input type="number" step="1" min="0" name="costo" id="prodCosto" required onkeydown="if (event.key === '-') event.preventDefault()" oninput="limpiarValorNegativoProducto(this)"></div>
                <div class="campo-mini"><label>Precio venta *</label><input type="number" step="1" min="0" name="venta" id="prodVenta" required onkeydown="if (event.key === '-') event.preventDefault()" oninput="limpiarValorNegativoProducto(this)"></div>
                <div class="campo-mini"><label>Stock mínimo</label><input type="number" step="1" min="0" name="stock_min" id="prodMin" value="5" onkeydown="if (event.key === '-') event.preventDefault()" oninput="limpiarValorNegativoProducto(this)"></div>
            </div>
            <div class="modal-botones">
                <button type="button" class="btn-secundario" onclick="document.getElementById('modalProducto').hidden=true">Cancelar</button>
                <button class="btn-primario">Guardar</button>
            </div>
        </form>
    </div>
</div>
<script>
function limpiarValorNegativoProducto(input) {
    if (input.value.startsWith('-')) input.value = '';
    input.setCustomValidity('');
}

function validarFormularioProducto(form) {
    const nombre = document.getElementById('prodNombre');
    const idProducto = Number(document.getElementById('prodId').value);
    const nombreNormalizado = nombre.value.trim().toLocaleLowerCase();
    const nombreDuplicado = <?= json_encode($nombresProductos, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>.some(function (producto) {
        return Number(producto.id_producto) !== idProducto
            && producto.nombre.trim().toLocaleLowerCase() === nombreNormalizado;
    });
    nombre.setCustomValidity(nombreDuplicado ? 'Ya existe un producto con ese nombre.' : '');

    for (const campo of form.elements) {
        if (!campo.willValidate) continue;

        if (['costo', 'venta', 'stock_min'].includes(campo.name)) {
            const valor = campo.valueAsNumber;
            if (campo.value !== '' && (!Number.isFinite(valor) || valor < 0)) {
                campo.setCustomValidity('Ingresá un valor mayor o igual a cero.');
            } else {
                campo.setCustomValidity('');
            }
        }

        if (!campo.checkValidity()) {
            const estado = campo.validity;
            const soloPasoInvalido = ['costo', 'venta', 'stock_min'].includes(campo.name)
                && estado.stepMismatch
                && !estado.badInput
                && !estado.rangeOverflow
                && !estado.rangeUnderflow
                && !estado.valueMissing
                && !estado.typeMismatch
                && !estado.customError;
            if (soloPasoInvalido) continue;

            campo.reportValidity();
            return false;
        }
    }

    return true;
}

document.addEventListener('DOMContentLoaded', function () {
    const buscador = document.getElementById('buscarProductos');
    const filas = document.querySelectorAll('#tablaProductos tbody tr');
    if (!buscador) return;

    function normalizar(texto) {
        return texto.toLocaleLowerCase('es').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function aplicarBusqueda() {
        const consulta = normalizar(buscador.value.trim());
        filas.forEach(function (fila) {
            fila.hidden = !normalizar(fila.dataset.busqueda).includes(consulta);
        });
    }

    buscador.addEventListener('input', aplicarBusqueda);
    aplicarBusqueda();
});
</script>