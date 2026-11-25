<?php
// CAMBIO: el total diario usa el nuevo campo fecha_hora.
$listSuc = run($conn, "SELECT s.*,
    (SELECT COUNT(*) FROM usuarios u WHERE u.id_sucursal=s.id_sucursal) n_usu,
    (SELECT COALESCE(SUM(v.total_venta),0) FROM ventas v WHERE v.id_sucursal=s.id_sucursal AND DATE(v.fecha_hora)=CURDATE()) venta_hoy
    FROM sucursales s ORDER BY s.id_sucursal")->fetch_all(MYSQLI_ASSOC);
?>
<div class="toolbar">
    <h3>Gestión de sucursales</h3>
    <button class="btn-primario auto" onclick="document.getElementById('modalSucursal').hidden=false">Nueva sucursal</button>
</div>
<div class="panel">
    <p class="nota">La desactivación es una baja lógica: conserva el histórico para reportes. Nunca se borra.</p>
    <table class="tabla"><thead><tr><th>#</th><th>Sucursal</th><th>Dirección</th><th>Teléfono</th><th>Usuarios</th><th>Ventas hoy</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>
    <?php foreach ($listSuc as $s): ?>
        <tr class="<?= $s['activa'] ? '' : 'suc-inactiva'; ?>">
            <td><?= $s['id_sucursal']; ?></td><td><strong><?= h($s['nombre']); ?></strong></td>
            <td><?= h($s['direccion'] ?? '—'); ?></td><td><?= h($s['telefono'] ?? '—'); ?></td>
            <td class="num"><?= $s['n_usu']; ?></td><td class="num"><?= fmon($s['venta_hoy']); ?></td>
            <td><span class="badge-caja <?= $s['activa'] ? 'badge-abierta' : 'badge-cerrada'; ?>"><?= $s['activa'] ? 'Activa' : 'Inactiva'; ?></span></td>
            <td><form method="POST"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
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
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="nueva_sucursal">
            <div class="form-grid">
                <div class="campo-mini full"><label>Nombre *</label><input type="text" name="nombre" required></div>
                <div class="campo-mini"><label>Dirección</label><input type="text" name="direccion"></div>
                <div class="campo-mini"><label>Teléfono</label><input type="text" name="telefono"></div>
            </div>
            <div class="check-bloque"><label><input type="checkbox" name="crear_usuario" id="chkUsuario" checked> Crear usuario encargado (rol LOCAL)</label></div>
            <div class="form-grid" id="bloqueUsuario">
                <div class="campo-mini"><label>Usuario *</label><input type="text" name="usuario" placeholder="local_oeste"></div>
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