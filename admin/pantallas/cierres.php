<?php
$sucursales = run($conn, 'SELECT * FROM sucursales ORDER BY id_sucursal')->fetch_all(MYSQLI_ASSOC);
$fSuc = (int)($_GET['fsuc'] ?? 0);
$desde = $_GET['desde'] ?? '';
$hasta = $_GET['hasta'] ?? '';
$sql = "SELECT c.*, s.nombre suc, u.usuario FROM cierres_caja c
        JOIN sucursales s ON s.id_sucursal=c.id_sucursal JOIN usuarios u ON u.id_usuario=c.id_usuario WHERE 1=1";
$types = '';
$params = [];
if ($fSuc) { $sql .= ' AND c.id_sucursal=?'; $types .= 'i'; $params[] = $fSuc; }
if ($desde) { $sql .= ' AND DATE(c.fecha_apertura) >= ?'; $types .= 's'; $params[] = $desde; }
if ($hasta) { $sql .= ' AND DATE(c.fecha_apertura) <= ?'; $types .= 's'; $params[] = $hasta; }
$cierres = run($conn, $sql . ' ORDER BY c.id_cierre DESC', $types, $params)->fetch_all(MYSQLI_ASSOC);
?>
<form class="filtros" method="GET">
    <input type="hidden" name="sec" value="cierres">
    <div class="campo-mini"><label>Sucursal</label><select name="fsuc"><option value="0">Todas</option>
        <?php foreach ($sucursales as $s): ?><option value="<?= $s['id_sucursal']; ?>" <?= $fSuc == $s['id_sucursal'] ? 'selected' : ''; ?>><?= h($s['nombre']); ?></option><?php endforeach; ?>
    </select></div>
    <div class="campo-mini"><label>Desde</label><input type="date" name="desde" value="<?= h($desde); ?>"></div>
    <div class="campo-mini"><label>Hasta</label><input type="date" name="hasta" value="<?= h($hasta); ?>"></div>
    <button class="btn-primario auto">Filtrar</button>
</form>
<div class="panel">
    <table class="tabla"><thead><tr><th>#</th><th>Sucursal</th><th>Usuario</th><th>Apertura</th><th>Cierre</th><th>Estado</th><th>Inicial</th><th>Efectivo</th><th>MP</th><th>Tarjeta</th><th>Total</th><th>Observ.</th></tr></thead>
    <tbody>
    <?php foreach ($cierres as $c): ?>
        <tr><td><?= $c['id_cierre']; ?></td><td><?= h($c['suc']); ?></td><td><?= h($c['usuario']); ?></td>
        <td><?= h($c['fecha_apertura']); ?></td><td><?= h($c['fecha_cierre'] ?? '—'); ?></td>
        <td><span class="badge-caja <?= $c['estado'] === 'ABIERTA' ? 'badge-abierta' : 'badge-cerrada'; ?>"><?= h($c['estado']); ?></span></td>
        <td class="num"><?= fmon($c['monto_inicial']); ?></td><td class="num"><?= fmon($c['total_efectivo']); ?></td>
        <td class="num"><?= fmon($c['total_mp']); ?></td><td class="num"><?= fmon($c['total_tarjeta']); ?></td>
        <td class="num"><strong><?= fmon($c['total_general']); ?></strong></td><td><?= h($c['observaciones'] ?? '—'); ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>