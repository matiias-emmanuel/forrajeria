<?php
$formas = run($conn, 'SELECT * FROM formas_pago ORDER BY id_forma_pago')->fetch_all(MYSQLI_ASSOC);
$planesPorForma = [];
$planesConfigurados = run($conn, 'SELECT id_forma_pago, cantidad_cuotas, recargo, descuento
    FROM formas_pago_cuotas ORDER BY id_forma_pago, cantidad_cuotas')->fetch_all(MYSQLI_ASSOC);
foreach ($planesConfigurados as $plan) {
    $planesPorForma[(int)$plan['id_forma_pago']][] = [
        'cantidad_cuotas' => (int)$plan['cantidad_cuotas'],
        'recargo' => (float)$plan['recargo'],
        'descuento' => (float)$plan['descuento'],
    ];
}
foreach ($formas as &$forma) {
    $forma['planes'] = $planesPorForma[(int)$forma['id_forma_pago']] ?? [];
}
unset($forma);
$formasParaValidar = array_map(function ($forma) {
    return ['id' => (int)$forma['id_forma_pago'], 'nombre' => $forma['nombre']];
}, $formas);

function resumenPlanesPago(array $planes): string
{
    $resumen = [];
    foreach ($planes as $plan) {
        $etiqueta = (int)$plan['cantidad_cuotas'] === 1
            ? '1 pago' : (int)$plan['cantidad_cuotas'] . ' cuotas';
        if ((float)$plan['recargo'] > 0) $etiqueta .= ' (+' . number_format((float)$plan['recargo'], 2) . '%)';
        elseif ((float)$plan['descuento'] > 0) $etiqueta .= ' (-' . number_format((float)$plan['descuento'], 2) . '%)';
        $resumen[] = $etiqueta;
    }
    return implode(' · ', $resumen);
}
?>
<div class="panel">
    <form method="POST" class="forma-pago-editor" onsubmit="return validarNuevaFormaPago(this)">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
        <input type="hidden" name="accion" value="nueva_forma_pago">
        <div class="forma-pago-editor-cabecera">
            <div class="campo-pago-form-field campo-pago-form-nombre">
                <label for="nuevaFormaPago">Nueva forma de pago</label>
                <input type="text" class="campo-pago-nombre" id="nuevaFormaPago" name="nombre" placeholder="Ej: Transferencia" maxlength="50" required oninput="limpiarNombreFormaPago(this)">
            </div>
            <div class="agregar-plan">
                <label for="nuevoPlanCantidad">Agregar plan</label>
                <input type="number" id="nuevoPlanCantidad" min="2" max="24" step="1" value="3" aria-label="Cantidad de cuotas del nuevo plan">
                <button type="button" class="btn-mini" onclick="agregarPlanDesdeCampo('planesNuevo', 'nuevoPlanCantidad')">Agregar cuotas</button>
            </div>
            <button type="submit" class="btn-primario auto">Agregar forma de pago</button>
        </div>
        <p class="nota">Configurá tasas por cantidad. Los planes no cargados se podrán registrar en el POS sin recargo ni descuento.</p>
        <div class="planes-configurados" id="planesNuevo"></div>
    </form>

    <table class="tabla"><thead><tr><th>Medio de pago</th><th>Planes y tasas</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>
    <?php foreach ($formas as $f): ?>
        <tr>
            <td><strong><?= h($f['nombre']); ?></strong></td>
            <td><?= h(resumenPlanesPago($f['planes'])); ?></td>
            <td><?= $f['activa'] ? 'Activa' : 'Inactiva'; ?></td>
            <td>
                <button type="button" class="btn-mini" onclick='abrirFormaPago(<?= json_encode($f, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Editar</button>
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
    <div class="modal modal-forma-pago">
        <h3>Editar forma de pago: <span id="fpNombre"></span></h3>
        <form method="POST" onsubmit="return validarEdicionFormaPago(this)">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="guardar_forma_pago">
            <input type="hidden" name="id" id="fpId">
            <div class="modal-forma-pago-contenido">
                <div class="form-grid">
                    <div class="campo-mini full"><label for="fpNombreInput">Nombre</label><input type="text" name="nombre" id="fpNombreInput" maxlength="50" required oninput="limpiarNombreFormaPago(this)"></div>
                    <div class="agregar-plan full">
                        <label for="editarPlanCantidad">Agregar plan (1 a 24 cuotas)</label>
                        <input type="number" id="editarPlanCantidad" min="2" max="24" step="1" value="3">
                        <button type="button" class="btn-mini" onclick="agregarPlanDesdeCampo('planesEditar', 'editarPlanCantidad')">Agregar cuotas</button>
                    </div>
                    <div class="planes-configurados full" id="planesEditar"></div>
                </div>
                <p class="nota">Las cuotas siguen siendo informativas: el cobro se registra una sola vez y la financiación la gestiona el banco. Un plan no configurado se registra al 0%.</p>
            </div>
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

function agregarFilaPlan(container, cantidad, recargo, descuento) {
    if (container.querySelector('[data-cantidad="' + cantidad + '"]')) return false;
    const fila = document.createElement('div');
    fila.className = 'plan-cuota-fila';
    fila.dataset.cantidad = cantidad;
    const etiqueta = document.createElement('strong');
    etiqueta.textContent = cantidad === 1 ? '1 pago' : cantidad + ' cuotas';
    fila.appendChild(etiqueta);
    [['recargo', 'Recargo %', recargo], ['descuento', 'Descuento %', descuento]].forEach(function (campo) {
        const envoltorio = document.createElement('label');
        envoltorio.textContent = campo[1];
        const entrada = document.createElement('input');
        entrada.type = 'number';
        entrada.name = 'planes[' + cantidad + '][' + campo[0] + ']';
        entrada.min = '0';
        entrada.max = '100';
        entrada.step = '0.01';
        entrada.value = Number(campo[2] || 0).toFixed(2);
        entrada.required = true;
        entrada.addEventListener('input', function () {
            if (Number(entrada.value) > 0) {
                fila.querySelector('[name="planes[' + cantidad + ']['
                    + (campo[0] === 'recargo' ? 'descuento' : 'recargo') + ']"]').value = '0.00';
            }
        });
        envoltorio.appendChild(entrada);
        fila.appendChild(envoltorio);
    });
    if (cantidad !== 1) {
        const quitar = document.createElement('button');
        quitar.type = 'button';
        quitar.className = 'btn-mini gris';
        quitar.textContent = 'Quitar';
        quitar.setAttribute('aria-label', 'Quitar plan de ' + cantidad + ' cuotas');
        quitar.addEventListener('click', function () { fila.remove(); });
        fila.appendChild(quitar);
    }
    container.appendChild(fila);
    return true;
}

function agregarPlanDesdeCampo(containerId, inputId) {
    const entrada = document.getElementById(inputId);
    const cantidad = Number(entrada.value);
    entrada.setCustomValidity(Number.isInteger(cantidad) && cantidad >= 2 && cantidad <= 24
        ? '' : 'Ingresá una cantidad de cuotas entre 2 y 24.');
    if (!entrada.checkValidity()) {
        entrada.reportValidity();
        return;
    }
    if (!agregarFilaPlan(document.getElementById(containerId), cantidad, 0, 0)) {
        entrada.setCustomValidity('Ese plan ya está agregado.');
        entrada.reportValidity();
        return;
    }
    entrada.value = '';
}

function planesValidos(form) {
    const planes = form.querySelectorAll('.plan-cuota-fila');
    if (!Array.from(planes).some(function (fila) { return Number(fila.dataset.cantidad) === 1; })) {
        window.alert('Debe estar configurado el plan de 1 pago.');
        return false;
    }
    return true;
}

function validarNuevaFormaPago(form) {
    return validarNombreFormaPago(form.querySelector('[name="nombre"]'), 0) && planesValidos(form);
}

function validarEdicionFormaPago(form) {
    return validarNombreFormaPago(form.querySelector('[name="nombre"]'), Number(form.querySelector('[name="id"]').value))
        && planesValidos(form);
}

function abrirFormaPago(forma) {
    document.getElementById('fpNombre').textContent = forma.nombre;
    document.getElementById('fpNombreInput').value = forma.nombre;
    document.getElementById('fpNombreInput').setCustomValidity('');
    document.getElementById('fpId').value = forma.id_forma_pago;
    const container = document.getElementById('planesEditar');
    container.replaceChildren();
    forma.planes.forEach(function (plan) {
        agregarFilaPlan(container, Number(plan.cantidad_cuotas), plan.recargo, plan.descuento);
    });
    if (!container.querySelector('[data-cantidad="1"]')) agregarFilaPlan(container, 1, 0, 0);
    document.getElementById('modalFormaPago').hidden = false;
}

agregarFilaPlan(document.getElementById('planesNuevo'), 1, 0, 0);
</script>
