<?php
// CAMBIO: el estado visible se resuelve con estados_traslado.
$traslados = run($conn, "SELECT t.*, et.nombre estado, so.nombre origen, sd.nombre destino, u.usuario envio,
    (SELECT GROUP_CONCAT(CONCAT(CAST(d.cantidad AS DECIMAL(12,2)),' × ',p.nombre) SEPARATOR ' · ')
     FROM detalle_traslados d JOIN productos p ON p.id_producto=d.id_producto WHERE d.id_traslado=t.id_traslado) dets
    FROM traslados t JOIN sucursales so ON so.id_sucursal=t.id_sucursal_origen
    JOIN sucursales sd ON sd.id_sucursal=t.id_sucursal_destino
    JOIN estados_traslado et ON et.id_estado=t.id_estado
    JOIN usuarios u ON u.id_usuario=t.id_usuario_envia ORDER BY t.id_traslado DESC")->fetch_all(MYSQLI_ASSOC);
?>
<div class="panel">
    <table class="tabla"><thead><tr><th>#</th><th>Origen</th><th>Destino</th><th>Productos</th><th>Envió</th><th>Estado</th><th>Envío</th><th>Recepción</th></tr></thead><tbody>
    <?php foreach ($traslados as $t): ?>
        <tr><td><?= $t['id_traslado']; ?></td><td><?= h($t['origen']); ?></td><td><?= h($t['destino']); ?></td><td><?= h($t['dets']); ?></td>
        <td><?= h($t['envio']); ?></td>
        <td><span class="estado <?= $t['estado'] === 'RECIBIDO' ? 'estado-recibido' : 'estado-transito'; ?>"><?= h($t['estado']); ?></span></td>
        <td><?= h($t['fecha_envio']); ?></td><td><?= h($t['fecha_recepcion'] ?? '—'); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>