<?php
$formas = run($conn, 'SELECT * FROM formas_pago ORDER BY id_forma_pago')->fetch_all(MYSQLI_ASSOC);
$formasParaValidar = array_map(function ($forma) {
    return ['id' => (int)$forma['id_forma_pago'], 'nombre' => $forma['nombre']];
}, $formas);
?>
<div class="panel">

    <form method="POST" class="toolbar toolbar-fin" onsubmit="return validarNuevaFormaPago(this)">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
        <input type="hidden" name="accion" value="nueva_forma_pago">
        <div class="campo-pago-form-field campo-pago-form-nombre"><label for="nuevaFormaPago">Nueva forma de pago</label>
            <input type="text" class="campo-pago-nombre" id="nuevaFormaPago" name="nombre" placeholder="Ej: Transferencia" maxlength="50" required oninput="limpiarNombreFormaPago(this)">
        </div>
        <div class="campo-pago-form-field campo-pago-form-recargo"><label for="nuevoRecargo">Recargo %</label>
            <input type="number" class="campo-pago-porcentaje recargo" id="nuevoRecargo" step="0.01" min="0" max="100" name="recargo" value="0" oninput="actualizarExclusionPorcentajes('nuevo', this)">
        </div>
        <div class="campo-pago-form-field campo-pago-form-descuento"><label for="nuevoDescuento">Descuento %</label>
            <input type="number" class="campo-pago-porcentaje descuento" id="nuevoDescuento" step="0.01" min="0" max="100" name="descuento" value="0" oninput="actualizarExclusionPorcentajes('nuevo', this)">
        </div>
        <button class="btn-primario auto">Agregar forma de pago</button>
    </form>
    <table class="tabla"><thead><tr><th>Medio de pago</th><th>Recargo %</th><th>Descuento %</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>
    <?php foreach ($formas as $f): ?>
        <tr>
            <td><strong><?= h($f['nombre']); ?></strong></td><td class="num"><?= h($f['comision_añadida']); ?></td>
            <td class="num"><?= h($f['descuento']); ?></td><td><?= $f['activa'] ? 'Activa' : 'Inactiva'; ?></td>
            <td>
                <button class="btn-mini" onclick='abrirFormaPago(<?= json_encode($f, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>Editar %</button>
                <form method="POST" class="form-inline"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
                    <input type="hidden" name="accion" value="toggle_forma_pago"><input type="hidden" name="id" value="<?= $f['id_forma_pago']; ?>">
                    <button class="btn-mini gris"><?= $f['activa'] ? 'Desactivar' : 'Activar'; ?></button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<div class="modal-overlay" id="modalFormaPago" hidden>
    <div class="modal">
        <h3>Editar forma de pago: <span id="fpNombre"></span></h3>
        <form method="POST" onsubmit="return validarEdicionFormaPago(this)">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="guardar_forma_pago">
            <input type="hidden" name="id" id="fpId">
            <div class="form-grid">
                <div class="campo-mini full"><label for="fpNombreInput">Nombre</label><input type="text" name="nombre" id="fpNombreInput" maxlength="50" required oninput="limpiarNombreFormaPago(this)"></div>
                <div class="campo-mini"><label>Recargo % (comisión añadida)</label><input type="number" step="0.01" min="0" max="100" name="recargo" id="fpRecargo" oninput="actualizarExclusionPorcentajes('editar', this)"></div>
                <div class="campo-mini"><label>Descuento %</label><input type="number" step="0.01" min="0" max="100" name="descuento" id="fpDescuento" oninput="actualizarExclusionPorcentajes('editar', this)"></div>
            </div>
            <p class="nota">Ej: Efectivo 10% dto. · Mercado Pago 1,5% recargo · Tarjeta 5% recargo.</p>
            <div class="modal-botones">
                <button type="button" class="btn-secundario" onclick="document.getElementById('modalFormaPago').hidden=true">Cancelar</button>
                <button class="btn-primario">Guardar</button>
            </div>
        </form>
    </div>
</div>
<script>
const formasPagoRegistradas = <?= json_encode($formasParaValidar, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function limpiarNombreFormaPago(input) {
    input.value = input.value.replace(/[^\p{L}\p{M}\p{N}\p{Zs}]/gu, '');
    input.setCustomValidity('');
}

function validarNombreFormaPago(input, idActual) {
    const nombreIngresado = input.value.trim();
    const formaActual = formasPagoRegistradas.find(function (forma) {
        return Number(forma.id) === idActual;
    });
    const nombreSinCambios = formaActual && formaActual.nombre.trim() === nombreIngresado;
    const nombreValido = /^[\p{L}\p{M}\p{N}\p{Zs}]+$/u.test(nombreIngresado)
        && Array.from(nombreIngresado).length <= 50;
    const nombreNormalizado = input.value.trim().normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es');
    const duplicado = formasPagoRegistradas.some(function (forma) {
        const nombreExistente = forma.nombre.trim().normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es');
        return Number(forma.id) !== idActual && nombreExistente === nombreNormalizado;
    });
    input.setCustomValidity(!nombreValido && !nombreSinCambios
        ? 'El nombre solo puede contener letras, números y espacios.'
        : duplicado
            ? 'Ya existe una forma de pago con ese nombre.'
            : '');
    if (!input.checkValidity()) {
        input.reportValidity();
        return false;
    }
    return true;
}

function validarNuevaFormaPago(form) {
    return validarNombreFormaPago(form.querySelector('[name="nombre"]'), 0);
}

function validarEdicionFormaPago(form) {
    return validarNombreFormaPago(form.querySelector('[name="nombre"]'), Number(form.querySelector('[name="id"]').value));
}

function actualizarExclusionPorcentajes(prefijo, editado = null) {
    const recargo = document.getElementById(prefijo === 'nuevo' ? 'nuevoRecargo' : 'fpRecargo');
    const descuento = document.getElementById(prefijo === 'nuevo' ? 'nuevoDescuento' : 'fpDescuento');

    if (editado && Number(editado.value) > 0) {
        (editado === recargo ? descuento : recargo).value = '';
    }

    const hayRecargo = Number(recargo.value) > 0;
    const hayDescuento = Number(descuento.value) > 0;
    recargo.disabled = hayDescuento && !hayRecargo;
    descuento.disabled = hayRecargo && !hayDescuento;
}

actualizarExclusionPorcentajes('nuevo');
</script>