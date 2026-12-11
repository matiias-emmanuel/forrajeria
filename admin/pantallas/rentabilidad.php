<?php
$sucursales = run($conn, 'SELECT * FROM sucursales ORDER BY id_sucursal')->fetch_all(MYSQLI_ASSOC);
$productos = run($conn, 'SELECT id_producto, nombre FROM productos ORDER BY nombre')->fetch_all(MYSQLI_ASSOC);
$formatearCantidadProducto = static function ($cantidad, string $unidad): string {
    if (in_array($unidad, ['KG', 'G', 'LT'], true)) {
        return fcant($cantidad);
    }
    return number_format((float)$cantidad, 0, ',', '.');
};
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
$where = "DATE(v.fecha_hora) BETWEEN ? AND ?" . ($fSuc ? ' AND v.id_sucursal=?' : '');
$types = 'ss';
$params = [$desde, $hoy];
if ($fSuc) {
    $types .= 'i';
    $params[] = $fSuc;
}
$whereDetalle = $where . ($fProd ? ' AND d.id_producto=?' : '');
$detalleTypes = $types;
$detalleParams = $params;
if ($fProd) {
    $detalleTypes .= 'i';
    $detalleParams[] = $fProd;
}
$detalleCompleto = "NOT EXISTS (
    SELECT 1 FROM detalle_ventas faltante
    WHERE faltante.id_venta=v.id_venta
      AND (faltante.costo_unitario IS NULL OR faltante.ingreso_neto IS NULL)
)";
$ventasIncompletas = (int)run($conn, "SELECT COUNT(DISTINCT v.id_venta) total
    FROM ventas v JOIN detalle_ventas d ON d.id_venta=v.id_venta
    WHERE $whereDetalle AND EXISTS (
        SELECT 1 FROM detalle_ventas faltante
        WHERE faltante.id_venta=v.id_venta
          AND (faltante.costo_unitario IS NULL OR faltante.ingreso_neto IS NULL)
    )", $detalleTypes, $detalleParams)->fetch_assoc()['total'];

$totales = run($conn, "SELECT v.id_sucursal,
        SUM(d.ingreso_neto) ingresos,
        SUM(d.subtotal) subtotal_productos,
        SUM(d.cantidad * d.costo_unitario) costo
    FROM detalle_ventas d JOIN ventas v ON v.id_venta=d.id_venta
    WHERE $whereDetalle AND $detalleCompleto
    GROUP BY v.id_sucursal", $detalleTypes, $detalleParams)->fetch_all(MYSQLI_ASSOC);
$mapIngresos = array_column($totales, 'ingresos', 'id_sucursal');
$mapSubtotales = array_column($totales, 'subtotal_productos', 'id_sucursal');
$mapCostos = array_column($totales, 'costo', 'id_sucursal');
$totalIngresos = array_sum($mapIngresos);
$totalSubtotales = array_sum($mapSubtotales);
$totalCostos = array_sum($mapCostos);
$totalAjustes = $totalIngresos - $totalSubtotales;
$totalGanancia = $totalIngresos - $totalCostos;

$consultaProductos = "SELECT p.id_producto, p.nombre, um.simbolo unidad, SUM(d.cantidad) cantidad,
        SUM(d.ingreso_neto) ingresos,
        SUM(d.ingreso_neto - d.cantidad * d.costo_unitario) ganancia
    FROM detalle_ventas d JOIN ventas v ON v.id_venta=d.id_venta
    JOIN productos p ON p.id_producto=d.id_producto
    JOIN unidades_medida um ON um.id_unidad=p.id_unidad
    WHERE $whereDetalle AND $detalleCompleto
    GROUP BY p.id_producto, p.nombre, um.simbolo";
$mejoresProductos = run($conn, $consultaProductos . ' ORDER BY ganancia DESC LIMIT 5',
    $detalleTypes, $detalleParams)->fetch_all(MYSQLI_ASSOC);
$productosConPerdida = run($conn, $consultaProductos . ' HAVING ganancia < 0 ORDER BY ganancia ASC LIMIT 5',
    $detalleTypes, $detalleParams)->fetch_all(MYSQLI_ASSOC);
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
<?php if ($ventasIncompletas > 0): ?>

<?php endif; ?>
<div class="kpi-grid">
    <div class="kpi verde"><p class="kpi-titulo">Ingresos netos</p><p class="kpi-valor"><?= fmon($totalIngresos); ?></p>
        <p class="kpi-detalle">Incluyen descuentos y recargos de los pagos.</p></div>
    <div class="kpi amarillo"><p class="kpi-titulo">Costo de mercadería</p><p class="kpi-valor"><?= fmon($totalCostos); ?></p></div>
    <div class="kpi"><p class="kpi-titulo">Ajustes netos asignados</p><p class="kpi-valor"><?= fmon($totalAjustes); ?></p>
        <p class="kpi-detalle">Recargos menos descuentos; incluye redondeos de centavos.</p></div>
    <div class="kpi <?= $totalGanancia >= 0 ? 'verde' : 'rojo'; ?>">
        <p class="kpi-titulo">Ganancia bruta</p><p class="kpi-valor"><?= fmon($totalGanancia); ?></p>
        <p class="kpi-detalle">No descuenta gastos operativos.</p>
    </div>
</div>
<div class="panel">
    <table class="tabla"><thead><tr><th>Sucursal</th><th>Ingresos netos</th><th>Costo</th><th>Ganancia bruta</th><th>Margen bruto</th></tr></thead><tbody>
    <?php foreach (($fSuc ? array_filter($sucursales, fn($s) => $s['id_sucursal'] == $fSuc) : $sucursales) as $s):
        $idSucursal = (int)$s['id_sucursal'];
        $ingresos = (float)($mapIngresos[$idSucursal] ?? 0);
        $costo = (float)($mapCostos[$idSucursal] ?? 0);
        $ganancia = $ingresos - $costo; ?>
        <tr><td><?= h($s['nombre']); ?></td><td class="num"><?= fmon($ingresos); ?></td><td class="num"><?= fmon($costo); ?></td>
        <td class="num <?= $ganancia >= 0 ? 'margen-alto' : 'margen-bajo'; ?>"><strong><?= fmon($ganancia); ?></strong></td>
        <td class="num"><?= $ingresos > 0 ? number_format($ganancia / $ingresos * 100, 1) . '%' : '—'; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<h3 class="titulo-bloque">Productos con mayor ganancia bruta</h3>
<div class="panel">
    <table class="tabla"><thead><tr><th>Producto</th><th>Cantidad</th><th>Ingresos netos</th><th>Ganancia bruta</th></tr></thead><tbody>
    <?php foreach ($mejoresProductos as $producto): ?>
        <tr><td><?= h($producto['nombre']); ?></td><td class="num"><?= $formatearCantidadProducto($producto['cantidad'], $producto['unidad']); ?></td>
        <td class="num"><?= fmon($producto['ingresos']); ?></td>
        <td class="num <?= (float)$producto['ganancia'] >= 0 ? 'margen-alto' : 'margen-bajo'; ?>"><strong><?= fmon($producto['ganancia']); ?></strong></td></tr>
    <?php endforeach; ?>
    <?php if (!$mejoresProductos): ?><tr><td colspan="4" class="carrito-vacio">No hay ventas completas para esos filtros.</td></tr><?php endif; ?>
    </tbody></table>
</div>
<h3 class="titulo-bloque">Productos con mayor pérdida bruta</h3>
<div class="panel">
    <table class="tabla"><thead><tr><th>Producto</th><th>Cantidad</th><th>Ingresos netos</th><th>Pérdida bruta</th></tr></thead><tbody>
    <?php foreach ($productosConPerdida as $producto): ?>
        <tr><td><?= h($producto['nombre']); ?></td><td class="num"><?= $formatearCantidadProducto($producto['cantidad'], $producto['unidad']); ?></td>
        <td class="num"><?= fmon($producto['ingresos']); ?></td>
        <td class="num margen-bajo"><strong><?= fmon($producto['ganancia']); ?></strong></td></tr>
    <?php endforeach; ?>
    <?php if (!$productosConPerdida): ?><tr><td colspan="4" class="carrito-vacio">No hay productos con pérdida bruta para esos filtros.</td></tr><?php endif; ?>
    </tbody></table>
</div>
