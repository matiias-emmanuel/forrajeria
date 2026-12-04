<?php
// CAMBIO: el total diario usa el nuevo campo fecha_hora.
$listSuc = run($conn, "SELECT s.*,
    (SELECT COUNT(*) FROM usuarios u WHERE u.id_sucursal=s.id_sucursal) n_usu,
    (SELECT COALESCE(SUM(v.total_venta),0) FROM ventas v WHERE v.id_sucursal=s.id_sucursal AND DATE(v.fecha_hora)=CURDATE()) venta_hoy
    FROM sucursales s ORDER BY s.id_sucursal")->fetch_all(MYSQLI_ASSOC);
$usuariosPorSucursal = [];
$usuariosSucursal = run($conn, 'SELECT id_usuario, id_sucursal, usuario, nombre_completo
    FROM usuarios WHERE id_rol=2 AND id_sucursal IS NOT NULL ORDER BY id_sucursal, usuario')->fetch_all(MYSQLI_ASSOC);
foreach ($usuariosSucursal as $usuarioSucursal) {
    $usuariosPorSucursal[(int)$usuarioSucursal['id_sucursal']][] = [
        'id_usuario' => (int)$usuarioSucursal['id_usuario'],
        'usuario' => $usuarioSucursal['usuario'],
        'nombre_completo' => $usuarioSucursal['nombre_completo'],
    ];
}
$sucursalesExistentes = array_map(function ($sucursal) {
    return ['id' => (int)$sucursal['id_sucursal'], 'nombre' => $sucursal['nombre']];
}, $listSuc);
$usuariosExistentes = run($conn, 'SELECT id_usuario, usuario FROM usuarios')->fetch_all(MYSQLI_ASSOC);
?>
<div class="toolbar">
    <h3>Gestión de sucursales</h3>
    <button class="btn-primario auto" onclick="document.getElementById('modalSucursal').hidden=false">Nueva sucursal</button>
</div>
<div class="panel">
    <table class="tabla"><thead><tr><th>#</th><th>Sucursal</th><th>Dirección</th><th>Teléfono</th><th>Usuarios</th><th>Ventas hoy</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>
    <?php foreach ($listSuc as $s): ?>
        <?php $s['usuarios'] = $usuariosPorSucursal[(int)$s['id_sucursal']] ?? []; ?>
        <tr class="<?= $s['activa'] ? '' : 'suc-inactiva'; ?>">
            <td><?= $s['id_sucursal']; ?></td><td><strong><?= h($s['nombre']); ?></strong></td>
            <td><?= h($s['direccion'] ?? '—'); ?></td><td><?= h($s['telefono'] ?? '—'); ?></td>
            <td class="num"><?= $s['n_usu']; ?></td><td class="num"><?= fmon($s['venta_hoy']); ?></td>
            <td><span class="badge-caja <?= $s['activa'] ? 'badge-abierta' : 'badge-cerrada'; ?>"><?= $s['activa'] ? 'Activa' : 'Inactiva'; ?></span></td>
            <td>
                <button type="button" class="btn-mini" onclick='abrirSucursal(<?= json_encode($s, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Modificar</button>
                <form method="POST" class="form-inline"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
                <input type="hidden" name="accion" value="toggle_sucursal"><input type="hidden" name="id" value="<?= $s['id_sucursal']; ?>">
                <input type="hidden" name="activar" value="<?= $s['activa'] ? 0 : 1; ?>">
                <button class="btn-mini <?= $s['activa'] ? 'gris' : ''; ?>" <?= $s['activa'] ? 'onclick="return confirm(\'Se desactivará la sucursal y sus usuarios. ¿Continuar?\')"' : ''; ?>>
                    <?= $s['activa'] ? 'Desactivar' : 'Reactivar'; ?></button></form></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<div class="modal-overlay" id="modalSucursal" hidden>
    <div class="modal">
        <h3>Nueva sucursal</h3>
        <form method="POST" onsubmit="return validarNuevaSucursal(this)">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="nueva_sucursal">
            <div class="form-grid">
                <div class="campo-mini full"><label>Nombre *</label><input type="text" name="nombre" maxlength="100" required oninput="limpiarNombreSucursal(this)"></div>
                <div class="campo-mini"><label>Dirección</label><input type="text" name="direccion"></div>
                <div class="campo-mini"><label>Teléfono</label><input type="tel" name="telefono" inputmode="tel" maxlength="50" title="Usá números y, si hace falta, +, espacios, guiones o paréntesis." oninput="limpiarTelefonoSucursal(this)"></div>
            </div>
            <div class="check-bloque"><label><input type="checkbox" name="crear_usuario" id="chkUsuario" checked> Crear usuario encargado (rol LOCAL)</label></div>
            <div class="form-grid" id="bloqueUsuario">
                <div class="campo-mini"><label>Usuario *</label><input type="text" name="usuario" placeholder="local_oeste" oninput="this.setCustomValidity('')"></div>
                <div class="campo-mini"><label>Nombre completo *</label><input type="text" name="nombre_enc"></div>
                <div class="campo-mini full"><label>Contraseña provisoria *</label><input type="text" name="password" value="local123"></div>
            </div>
            <div class="modal-botones">
                <button type="button" class="btn-secundario" onclick="document.getElementById('modalSucursal').hidden=true">Cancelar</button>
                <button class="btn-primario">Registrar sucursal</button>
            </div>
        </form>
    </div>
</div>
<div class="modal-overlay" id="modalEditarSucursal" hidden>
    <div class="modal">
        <h3>Modificar sucursal</h3>
        <form method="POST" onsubmit="return validarSucursalEditada(this)">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="guardar_sucursal">
            <input type="hidden" name="id" id="sucursalId">
            <input type="hidden" name="usuario_id" id="sucursalUsuarioId">
            <div class="form-grid">
                <div class="campo-mini full"><label for="sucursalNombre">Nombre *</label><input type="text" name="nombre" id="sucursalNombre" maxlength="100" required oninput="limpiarNombreSucursal(this)"></div>
                <div class="campo-mini"><label for="sucursalDireccion">Dirección</label><input type="text" name="direccion" id="sucursalDireccion"></div>
                <div class="campo-mini"><label for="sucursalTelefono">Teléfono</label><input type="tel" name="telefono" id="sucursalTelefono" inputmode="tel" maxlength="50" title="Usá números y, si hace falta, +, espacios, guiones o paréntesis." oninput="limpiarTelefonoSucursal(this)"></div>
            </div>
            <div class="check-bloque" id="selectorUsuarioSucursalBloque" hidden>
                <label for="selectorUsuarioSucursal">Usuario de la sucursal</label>
                <select id="selectorUsuarioSucursal" onchange="seleccionarUsuarioSucursal()"></select>
            </div>
            <div class="check-bloque" id="crearUsuarioSucursalBloque" hidden>
                <label><input type="checkbox" name="crear_usuario" id="chkCrearUsuarioSucursal" checked onchange="actualizarFormularioUsuarioSucursal()"> Crear usuario encargado (rol LOCAL)</label>
            </div>
            <div class="form-grid" id="datosUsuarioSucursal">
                <div class="campo-mini"><label for="sucursalUsuario">Usuario *</label><input type="text" name="usuario" id="sucursalUsuario" oninput="this.setCustomValidity('')"></div>
                <div class="campo-mini"><label for="sucursalNombreEncargado">Nombre completo *</label><input type="text" name="nombre_enc" id="sucursalNombreEncargado"></div>
                <div class="campo-mini full">
                    <label for="sucursalPassword" id="sucursalPasswordLabel">Contraseña provisoria *</label>
                    <div class="campo-password-controles">
                        <input type="password" name="password" id="sucursalPassword" autocomplete="new-password">
                        <button type="button" class="btn-mini gris" id="sucursalTogglePassword" aria-label="Mostrar contraseña" aria-pressed="false" onclick="alternarVisibilidadContrasenaSucursal()">Mostrar</button>
                    </div>
                </div>
            </div>
            <div class="modal-botones">
                <button type="button" class="btn-secundario" onclick="document.getElementById('modalEditarSucursal').hidden=true">Cancelar</button>
                <button class="btn-primario">Guardar cambios</button>
            </div>
        </form>
    </div>
</div>
<script>
const sucursalesRegistradas = <?= json_encode($sucursalesExistentes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const usuariosRegistrados = <?= json_encode($usuariosExistentes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function limpiarNombreSucursal(input) {
    input.value = input.value.replace(/[^\p{L}\p{M}\p{N}\p{Zs}]/gu, '');
    input.setCustomValidity('');
}

function limpiarTelefonoSucursal(input) {
    input.value = input.value.replace(/[^0-9+() -]/g, '');
    input.setCustomValidity('');
}

function normalizarDatoUnico(valor) {
    return valor.trim().normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es');
}

function existeSucursalConNombre(nombre, idExcluir) {
    const nombreNormalizado = normalizarDatoUnico(nombre);
    return sucursalesRegistradas.some(function (sucursal) {
        return Number(sucursal.id) !== idExcluir
            && normalizarDatoUnico(sucursal.nombre) === nombreNormalizado;
    });
}

function existeUsuarioConNombre(nombre, idExcluir) {
    const nombreNormalizado = normalizarDatoUnico(nombre);
    return usuariosRegistrados.some(function (usuario) {
        return Number(usuario.id_usuario) !== idExcluir
            && normalizarDatoUnico(usuario.usuario) === nombreNormalizado;
    });
}

function validarCamposSucursal(form, idSucursal, idUsuario, verificarUsuario) {
    const nombre = form.querySelector('[name="nombre"]');
    const usuario = form.querySelector('[name="usuario"]');
    const telefono = form.querySelector('[name="telefono"]');
    const nombreNormalizado = nombre.value.trim();
    const valorTelefono = telefono.value.trim();
    const nombreValido = nombreNormalizado === ''
        || /^[\p{L}\p{M}\p{N}\p{Zs}]+$/u.test(nombreNormalizado);
    nombre.setCustomValidity(!nombreValido
        ? 'El nombre solo puede contener letras, números y espacios.'
        : existeSucursalConNombre(nombre.value, idSucursal)
            ? 'Ya existe una sucursal con ese nombre.'
            : '');
    telefono.setCustomValidity(valorTelefono !== ''
        && (!/^[0-9+() -]+$/.test(valorTelefono) || !/[0-9]/.test(valorTelefono))
        ? 'El teléfono solo puede contener números y símbolos telefónicos.'
        : '');
    if (verificarUsuario) {
        usuario.setCustomValidity(existeUsuarioConNombre(usuario.value, idUsuario)
            ? 'Ese nombre de usuario ya está en uso.'
            : '');
    } else {
        usuario.setCustomValidity('');
    }

    for (const campo of [nombre, usuario, telefono]) {
        if (campo.disabled || (!verificarUsuario && campo === usuario)) continue;
        if (!campo.checkValidity()) {
            campo.reportValidity();
            return false;
        }
    }
    return true;
}

function validarNuevaSucursal(form) {
    const crearUsuario = document.getElementById('chkUsuario').checked;
    return validarCamposSucursal(form, 0, 0, crearUsuario);
}

function validarSucursalEditada(form) {
    const idSucursal = Number(document.getElementById('sucursalId').value);
    const idUsuario = Number(document.getElementById('sucursalUsuarioId').value);
    const crearUsuario = document.getElementById('chkCrearUsuarioSucursal').checked;
    return validarCamposSucursal(form, idSucursal, idUsuario, idUsuario > 0 || crearUsuario);
}
</script>