<?php
$sucursales = run($conn, 'SELECT * FROM sucursales ORDER BY id_sucursal')->fetch_all(MYSQLI_ASSOC);
$productos = run($conn, 'SELECT id_producto, nombre FROM productos ORDER BY nombre')->fetch_all(MYSQLI_ASSOC);
$per = $_GET['per'] ?? '7d';
$fSuc = (int)($_GET['rsuc'] ?? 0);
$fProd = (int)($_GET['rprod'] ?? 0);
$hoy = date('Y-m-d');
$desde = match($per) {
    'hoy' => $hoy,
    'ayer' => date('Y-m-d', strtotime('-1 day')),
    '7d' => date('Y-m-d', strtotime('-6 days')),
    default => '2000-01-01'
};
// CAMBIO: el filtro temporal usa fecha_hora y ventas no tiene ENUM de estado.
$where = "DATE(v.fecha_hora) BETWEEN ? AND ?" . ($fSuc ? ' AND v.id_sucursal=?' : '');
$tp = ['ss', $desde, $hoy];
if ($fSuc) { $tp[0] .= 'i'; $tp[] = $fSuc; }
$whereDetalle = $where . ($fProd ? ' AND d.id_producto=?' : '');
$tpDetalle = $tp;
if ($fProd) { $tpDetalle[0] .= 'i'; $tpDetalle[] = $fProd; }
$ing = $fProd
    ? run($conn, "SELECT v.id_sucursal, SUM(d.subtotal) i
        FROM detalle_ventas d JOIN ventas v ON v.id_venta=d.id_venta
        WHERE $whereDetalle GROUP BY v.id_sucursal", $tpDetalle[0], array_slice($tpDetalle, 1))->fetch_all(MYSQLI_ASSOC)
    : run($conn, "SELECT v.id_sucursal, SUM(v.total_venta) i FROM ventas v WHERE $where GROUP BY v.id_sucursal", $tp[0], array_slice($tp, 1))->fetch_all(MYSQLI_ASSOC);
$cos = run($conn, "SELECT v.id_sucursal, SUM(d.cantidad * p.precio_costo) c
    FROM detalle_ventas d JOIN ventas v ON v.id_venta=d.id_venta JOIN productos p ON p.id_producto=d.id_producto
    WHERE $whereDetalle GROUP BY v.id_sucursal", $tpDetalle[0], array_slice($tpDetalle, 1))->fetch_all(MYSQLI_ASSOC);
$mapI = array_column($ing, 'i', 'id_sucursal');
$mapC = array_column($cos, 'c', 'id_sucursal');
$top = run($conn, "SELECT p.nombre, SUM(d.cantidad) cant, SUM(d.subtotal) ingreso,
    SUM(d.cantidad * (d.precio_unitario - p.precio_costo)) gan
    FROM detalle_ventas d JOIN ventas v ON v.id_venta=d.id_venta JOIN productos p ON p.id_producto=d.id_producto
    WHERE $whereDetalle GROUP BY p.id_producto ORDER BY gan DESC LIMIT 5", $tpDetalle[0], array_slice($tpDetalle, 1))->fetch_all(MYSQLI_ASSOC);
$tI = array_sum($mapI);
$tC = array_sum($mapC);
?>
<form class="filtros" method="GET">
    <input type="hidden" name="sec" value="rentabilidad">
    <div class="campo-mini"><label>Período</label><select name="per">
        <option value="hoy" <?= $per === 'hoy' ? 'selected' : ''; ?>>Hoy</option><option value="ayer" <?= $per === 'ayer' ? 'selected' : ''; ?>>Ayer</option>
        <option value="7d" <?= $per === '7d' ? 'selected' : ''; ?>>Últimos 7 días</option><option value="todo" <?= $per === 'todo' ? 'selected' : ''; ?>>Todo</option>
    </select></div>
    <div class="campo-mini"><label>Sucursal</label><select name="rsuc"><option value="0">Consolidado 3 locales</option>
        <?php foreach ($sucursales as $s): ?><option value="<?= $s['id_sucursal']; ?>" <?= $fSuc == $s['id_sucursal'] ? 'selected' : ''; ?>><?= h($s['nombre']); ?></option><?php endforeach; ?>
    </select></div>
    <div class="campo-mini"><label>Producto</label><select name="rprod"><option value="0">Todos los productos</option>
        <?php foreach ($productos as $p): ?><option value="<?= $p['id_producto']; ?>" <?= $fProd == $p['id_producto'] ? 'selected' : ''; ?>><?= h($p['nombre']); ?></option><?php endforeach; ?>
    </select></div>
    <button class="btn-primario auto">Calcular</button>
</form>
<div class="kpi-grid">
    <div class="kpi verde"><p class="kpi-titulo">Ingresos</p><p class="kpi-valor"><?= fmon($tI); ?></p></div>
    <div class="kpi amarillo"><p class="kpi-titulo">Costo</p><p class="kpi-valor"><?= fmon($tC); ?></p></div>
    <div class="kpi"><p class="kpi-titulo">Ganancia</p><p class="kpi-valor"><?= fmon($tI - $tC); ?></p></div>
</div>
<div class="panel">
    <table class="tabla"><thead><tr><th>Sucursal</th><th>Ingresos</th><th>Costo</th><th>Ganancia</th><th>Margen</th></tr></thead><tbody>
    <?php foreach (($fSuc ? array_filter($sucursales, fn($s) => $s['id_sucursal'] == $fSuc) : $sucursales) as $s):
        $i = (float)($mapI[$s['id_sucursal']] ?? 0); $c = (float)($mapC[$s['id_sucursal']] ?? 0); $g = $i - $c; ?>
        <tr><td><?= h($s['nombre']); ?></td><td class="num"><?= fmon($i); ?></td><td class="num"><?= fmon($c); ?></td>
        <td class="num margen-alto"><strong><?= fmon($g); ?></strong></td><td class="num"><?= $i > 0 ? number_format($g / $i * 100, 1) : '0'; ?>%</td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<h3 class="titulo-bloque">Top productos por ganancia</h3>
<div class="panel">
    <table class="tabla"><thead><tr><th>Producto</th><th>Cant.</th><th>Ingreso</th><th>Ganancia</th></tr></thead><tbody>
    <?php foreach ($top as $t): ?>
        <tr><td><?= h($t['nombre']); ?></td><td class="num"><?= $t['cant']; ?></td><td class="num"><?= fmon($t['ingreso']); ?></td><td class="num margen-alto"><strong><?= fmon($t['gan']); ?></strong></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>