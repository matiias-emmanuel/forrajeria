<?php
// CAMBIO: productos y estados se leen con sus lookups/FK normalizadas.
$productos = run($conn, 'SELECT p.id_producto, p.codigo_barra AS codigo, p.nombre, um.simbolo AS unidad_medida,
    p.precio_venta, COALESCE(st.cantidad,0) stock
    FROM productos p JOIN unidades_medida um ON um.id_unidad=p.id_unidad
    LEFT JOIN stock st ON st.id_producto=p.id_producto AND st.id_sucursal=?
    WHERE p.activo=1 ORDER BY p.nombre', 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
$destinos = run($conn, 'SELECT id_sucursal, nombre FROM sucursales WHERE activa=1 AND id_sucursal<>? ORDER BY id_sucursal', 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
$solicitudes = run($conn, 'SELECT st.id_solicitud, st.id_producto, st.id_sucursal_destino, st.cantidad,
        st.fecha_solicitud, p.nombre producto, um.simbolo unidad, s.nombre sucursal_solicitante, u.usuario usuario_solicita
    FROM solicitudes_traslado st
    JOIN productos p ON p.id_producto=st.id_producto
    JOIN unidades_medida um ON um.id_unidad=p.id_unidad
    JOIN sucursales s ON s.id_sucursal=st.id_sucursal_destino
    JOIN usuarios u ON u.id_usuario=st.id_usuario_solicita
    WHERE st.id_sucursal_origen=? AND st.id_traslado IS NULL AND st.fecha_atencion IS NULL
    ORDER BY st.fecha_solicitud, st.id_solicitud', 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
$entrantes = run($conn, "SELECT t.id_traslado, s.nombre origen, t.fecha_envio,
    (SELECT GROUP_CONCAT(CONCAT(CAST(d.cantidad AS DECIMAL(12,2)),' × ',p.nombre) SEPARATOR ' · ')
     FROM detalle_traslados d JOIN productos p ON p.id_producto=d.id_producto WHERE d.id_traslado=t.id_traslado) dets
    FROM traslados t JOIN sucursales s ON s.id_sucursal=t.id_sucursal_origen
    JOIN estados_traslado et ON et.id_estado=t.id_estado
    WHERE t.id_sucursal_destino=? AND et.nombre='EN_TRANSITO' ORDER BY t.fecha_envio", 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
$enviados = run($conn, "SELECT t.id_traslado, s.nombre destino, et.nombre estado, t.fecha_envio,
    (SELECT GROUP_CONCAT(CONCAT(CAST(d.cantidad AS DECIMAL(12,2)),' × ',p.nombre) SEPARATOR ' · ')
     FROM detalle_traslados d JOIN productos p ON p.id_producto=d.id_producto WHERE d.id_traslado=t.id_traslado) dets
    FROM traslados t JOIN sucursales s ON s.id_sucursal=t.id_sucursal_destino
    JOIN estados_traslado et ON et.id_estado=t.id_estado
    WHERE t.id_sucursal_origen=? ORDER BY t.id_traslado DESC LIMIT 10", 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
?>
<?php if (count($solicitudes)): ?>
    <h3 class="titulo-bloque">Solicitudes de traslado de stock</h3>
    <?php foreach ($solicitudes as $solicitud): ?>
        <div class="panel solicitud-traslado">
            <div>
                <strong>Solicitud de <?= h($solicitud['sucursal_solicitante']); ?></strong>
                <p><?= fcant($solicitud['cantidad']); ?> <?= h($solicitud['unidad']); ?> de <?= h($solicitud['producto']); ?></p>
                <small>Solicitada por <?= h($solicitud['usuario_solicita']); ?> · <?= h($solicitud['fecha_solicitud']); ?></small>
            </div>
            <div class="acciones-solicitud">
                <form method="POST">
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
                    <input type="hidden" name="accion" value="aceptar_solicitud_traslado">
                    <input type="hidden" name="id_solicitud" value="<?= (int)$solicitud['id_solicitud']; ?>">
                    <button class="btn-primario auto">Aceptar y enviar</button>
                </form>
                <form method="POST">
                    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
                    <input type="hidden" name="accion" value="rechazar_solicitud_traslado">
                    <input type="hidden" name="id_solicitud" value="<?= (int)$solicitud['id_solicitud']; ?>">
                    <button class="btn-mini btn-rechazar" onclick="return confirm('¿Rechazar esta solicitud de traslado?')">Rechazar</button>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<div class="panel">
    <h3>Enviar productos a otra sucursal</h3>
    <p class="nota">El envío descuenta stock de este local al instante, queda "EN_TRANSITO" y NO suma a la caja del día.</p>
    <form method="POST" class="form-traslado">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
        <input type="hidden" name="accion" value="enviar_traslado">
        <div class="campo-mini"><label>Sucursal destino</label>
            <select name="destino" required>
                <option value="">-- Seleccionar --</option>
                <?php foreach ($destinos as $s): ?><option value="<?= $s['id_sucursal']; ?>"><?= h($s['nombre']); ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="campo-mini"><label>Producto</label>
            <select name="producto" required>
                <?php foreach ($productos as $p): if ((float)$p['stock'] > 0): ?>
                    <option value="<?= $p['id_producto']; ?>"><?= h($p['nombre']); ?> (stock: <?= fcant($p['stock']); ?>)</option>
                <?php endif; endforeach; ?>
            </select>
        </div>
        <div class="campo-mini"><label>Cantidad</label><input type="number" step="0.01" min="0.01" name="cantidad" required></div>
        <button class="btn-primario auto">Confirmar envío</button>
        <div class="campo-mini form-observacion"><label>Observación</label><input type="text" name="obs" placeholder="Opcional"></div>
    </form>
</div>

<h3 class="titulo-bloque">Recepciones pendientes</h3>
<div class="panel">
    <table class="tabla"><thead><tr><th>#</th><th>Origen</th><th>Productos</th><th>Fecha envío</th><th>Acción</th></tr></thead><tbody>
    <?php foreach ($entrantes as $t): ?>
        <tr><td><?= $t['id_traslado']; ?></td><td><?= h($t['origen']); ?></td><td><?= h($t['dets']); ?></td><td><?= h($t['fecha_envio']); ?></td>
        <td><form method="POST"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
            <input type="hidden" name="accion" value="recibir_traslado"><input type="hidden" name="id" value="<?= $t['id_traslado']; ?>">
            <button class="btn-mini">Confirmar recepción</button></form></td></tr>
    <?php endforeach; ?>
    <?php if (!count($entrantes)): ?><tr><td colspan="5" class="carrito-vacio">No hay traslados entrantes.</td></tr><?php endif; ?>
    </tbody></table>
</div>

<h3 class="titulo-bloque">Últimos envíos realizados</h3>
<div class="panel">
    <table class="tabla"><thead><tr><th>#</th><th>Destino</th><th>Productos</th><th>Fecha</th><th>Estado</th></tr></thead><tbody>
    <?php foreach ($enviados as $t): ?>
        <tr><td><?= $t['id_traslado']; ?></td><td><?= h($t['destino']); ?></td><td><?= h($t['dets']); ?></td><td><?= h($t['fecha_envio']); ?></td>
        <td><span class="estado <?= $t['estado'] === 'RECIBIDO' ? 'estado-recibido' : 'estado-transito'; ?>"><?= h($t['estado']); ?></span></td></tr>
    <?php endforeach; ?>
    <?php if (!count($enviados)): ?><tr><td colspan="5" class="carrito-vacio">Todavía no enviaste traslados.</td></tr><?php endif; ?>
    </tbody></table>
</div>