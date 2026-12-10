<?php
$sucursales = run($conn, 'SELECT * FROM sucursales ORDER BY id_sucursal')->fetch_all(MYSQLI_ASSOC);
$fSuc = (int)($_GET['fsuc'] ?? 0);
$fCaja = (int)($_GET['fcaja'] ?? 0);
// CAMBIO: los cierres obtienen estado y totales de las tablas normalizadas.
$cajasDisponibles = run($conn, "SELECT c.id_cierre, c.fecha_inicio AS fecha_apertura, s.nombre suc
    FROM cierre_caja c JOIN sucursales s ON s.id_sucursal=c.id_sucursal
    ORDER BY c.id_cierre DESC")->fetch_all(MYSQLI_ASSOC);
$sql = "SELECT c.*, c.fecha_inicio AS fecha_apertura, c.fecha_fin AS fecha_cierre,
        c.rendicion_real AS efectivo_declarado, c.rendicion_sugerida AS efectivo_esperado,
        ec.nombre estado, s.nombre suc, u.usuario,
        COALESCE((SELECT SUM(v.total_venta) FROM ventas v WHERE v.id_cierre=c.id_cierre),0) total_general,
        COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) LIKE '%efectivo%' THEN vp.monto ELSE 0 END)
            FROM ventas v JOIN venta_pagos vp ON vp.id_venta=v.id_venta
            JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE v.id_cierre=c.id_cierre),0) total_efectivo,
        COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) LIKE '%mercado%' OR LOWER(fp.nombre) LIKE '%billetera%' OR LOWER(fp.nombre) LIKE '%qr%' THEN vp.monto ELSE 0 END)
            FROM ventas v JOIN venta_pagos vp ON vp.id_venta=v.id_venta
            JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE v.id_cierre=c.id_cierre),0) total_mp,
        COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) NOT LIKE '%efectivo%' AND LOWER(fp.nombre) NOT LIKE '%mercado%'
            AND LOWER(fp.nombre) NOT LIKE '%billetera%' AND LOWER(fp.nombre) NOT LIKE '%qr%' THEN vp.monto ELSE 0 END)
            FROM ventas v JOIN venta_pagos vp ON vp.id_venta=v.id_venta
            JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE v.id_cierre=c.id_cierre),0) total_tarjeta
        FROM cierre_caja c JOIN estados_cierre ec ON ec.id_estado=c.id_estado
        JOIN sucursales s ON s.id_sucursal=c.id_sucursal
        JOIN usuarios u ON u.id_usuario=c.id_usuario WHERE 1=1";
$types = '';
$params = [];
if ($fSuc) { $sql .= ' AND c.id_sucursal=?'; $types .= 'i'; $params[] = $fSuc; }
if ($fCaja) { $sql .= ' AND c.id_cierre=?'; $types .= 'i'; $params[] = $fCaja; }
$cierres = run($conn, $sql . ' ORDER BY c.id_cierre DESC', $types, $params)->fetch_all(MYSQLI_ASSOC);
$cierreDetalle = null;
$ventasDetalle = [];
if ($fCaja > 0) {
    $cierreDetalle = run($conn, "SELECT c.id_cierre, c.fecha_inicio AS fecha_apertura, c.fecha_fin AS fecha_cierre, ec.nombre AS estado,
        s.nombre sucursal, u.usuario
        FROM cierre_caja c JOIN estados_cierre ec ON ec.id_estado=c.id_estado
        JOIN sucursales s ON s.id_sucursal=c.id_sucursal
        JOIN usuarios u ON u.id_usuario=c.id_usuario WHERE c.id_cierre=?", 'i', [$fCaja])->fetch_assoc();
    if ($cierreDetalle) {
        $ventasDetalle = run($conn, "SELECT v.id_venta, v.fecha_hora AS fecha, v.total_venta,
            COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) LIKE '%efectivo%' THEN vp.monto ELSE 0 END)
                FROM venta_pagos vp JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE vp.id_venta=v.id_venta),0) monto_efectivo,
            COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) LIKE '%mercado%' OR LOWER(fp.nombre) LIKE '%billetera%' OR LOWER(fp.nombre) LIKE '%qr%' THEN vp.monto ELSE 0 END)
                FROM venta_pagos vp JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE vp.id_venta=v.id_venta),0) monto_mp,
            COALESCE((SELECT SUM(CASE WHEN LOWER(fp.nombre) NOT LIKE '%efectivo%' AND LOWER(fp.nombre) NOT LIKE '%mercado%'
                AND LOWER(fp.nombre) NOT LIKE '%billetera%' AND LOWER(fp.nombre) NOT LIKE '%qr%' THEN vp.monto ELSE 0 END)
                FROM venta_pagos vp JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago WHERE vp.id_venta=v.id_venta),0) monto_tarjeta,
            u.usuario
            FROM ventas v JOIN usuarios u ON u.id_usuario=v.id_usuario
            WHERE v.id_cierre=? ORDER BY v.fecha_hora, v.id_venta", 'i', [$fCaja])->fetch_all(MYSQLI_ASSOC);
        $idsVentasDetalle = array_map('intval', array_column($ventasDetalle, 'id_venta'));
        $posicionesDetalle = [];
        foreach ($ventasDetalle as $indice => $venta) {
            $ventasDetalle[$indice]['productos'] = [];
            $posicionesDetalle[$venta['id_venta']] = $indice;
        }
        if ($idsVentasDetalle) {
            $marcadoresDetalle = implode(',', array_fill(0, count($idsVentasDetalle), '?'));
            $detallesVenta = run($conn, "SELECT d.id_venta, p.nombre, d.cantidad, um.simbolo AS unidad_medida,
                d.precio_unitario, d.subtotal
                FROM detalle_ventas d JOIN productos p ON p.id_producto=d.id_producto
                JOIN unidades_medida um ON um.id_unidad=p.id_unidad
                WHERE d.id_venta IN ($marcadoresDetalle) ORDER BY d.id_venta, p.nombre",
                str_repeat('i', count($idsVentasDetalle)), $idsVentasDetalle)->fetch_all(MYSQLI_ASSOC);
            foreach ($detallesVenta as $producto) {
                $indice = $posicionesDetalle[$producto['id_venta']] ?? null;
                if ($indice !== null) {
                    $ventasDetalle[$indice]['productos'][] = $producto;
                }
            }
        }
    }
}
?>
<form class="filtros" method="GET">
    <input type="hidden" name="sec" value="cierres">
    <div class="campo-mini"><label>Sucursal</label><select name="fsuc"><option value="0">Todas</option>
        <?php foreach ($sucursales as $s): ?><option value="<?= $s['id_sucursal']; ?>" <?= $fSuc == $s['id_sucursal'] ? 'selected' : ''; ?>><?= h($s['nombre']); ?></option><?php endforeach; ?>
    </select></div>
    <div class="campo-mini"><label>Número de caja</label><select name="fcaja">
        <option value="0">Todas las cajas</option>
        <?php foreach ($cajasDisponibles as $caja): ?>
            <option value="<?= (int)$caja['id_cierre']; ?>" <?= $fCaja === (int)$caja['id_cierre'] ? 'selected' : ''; ?>>
                Caja #<?= (int)$caja['id_cierre']; ?> — <?= h($caja['suc']); ?> · <?= h(date('d/m/Y', strtotime($caja['fecha_apertura']))); ?>
            </option>
        <?php endforeach; ?>
    </select></div>
    <button class="btn-primario auto">Filtrar</button>
</form>
<div class="panel">
    <table class="tabla"><thead><tr><th>#</th><th>Sucursal</th><th>Usuario</th><th>Apertura</th><th>Cierre</th><th>Estado</th><th>Monto inicial</th><th>Ventas efectivo</th><th>Efectivo esperado</th><th>Contado</th><th>Diferencia</th><th>MP</th><th>Tarjeta</th><th>Total ventas</th><?php if ($fCaja <= 0): ?><th>Ventas</th><?php endif; ?><th>Observ.</th><th>Informe</th></tr></thead>
    <tbody>
    <?php foreach ($cierres as $c): ?>
        <?php
        $efectivoEsperado = $c['estado'] === 'ABIERTA'
            ? (float)$c['monto_inicial'] + (float)$c['total_efectivo']
            : (float)$c['efectivo_esperado'];
        $diferenciaEfectivo = $c['efectivo_declarado'] !== null
            ? (float)$c['efectivo_declarado'] - $efectivoEsperado
            : null;
        ?>
        <tr><td><?= $c['id_cierre']; ?></td><td><?= h($c['suc']); ?></td><td><?= h($c['usuario']); ?></td>
        <td><?= h($c['fecha_apertura']); ?></td><td><?= h($c['fecha_cierre'] ?? '—'); ?></td>
        <td><span class="badge-caja <?= $c['estado'] === 'ABIERTA' ? 'badge-abierta' : 'badge-cerrada'; ?>"><?= h($c['estado']); ?></span></td>
        <td class="num"><?= fmon($c['monto_inicial']); ?></td><td class="num"><?= fmon($c['total_efectivo']); ?></td>
        <td class="num"><?= fmon($efectivoEsperado); ?></td>
        <td class="num"><?= $c['efectivo_declarado'] !== null ? fmon($c['efectivo_declarado']) : '—'; ?></td>
        <td class="num"><?= $diferenciaEfectivo !== null ? fmon($diferenciaEfectivo) : '—'; ?></td>
        <td class="num"><?= fmon($c['total_mp']); ?></td><td class="num"><?= fmon($c['total_tarjeta']); ?></td>
        <td class="num"><strong><?= fmon($c['total_general']); ?></strong></td>
        <?php if ($fCaja <= 0): ?>
            <td><a class="btn-primario auto" href="?<?= h(http_build_query([
                'sec' => 'cierres',
                'fsuc' => $fSuc,
                'fcaja' => $c['id_cierre']
            ])); ?>#detalle-caja">Detalles</a></td>
        <?php endif; ?>
        <td><?= h($c['observaciones'] ?? '—'); ?></td>
        <td><a class="btn-mini" href="../informes/cierre-pdf.php?id=<?= (int)$c['id_cierre']; ?>" target="_blank" rel="noopener">PDF</a></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</div>
<?php if ($fCaja > 0): ?>
    <h3 class="titulo-bloque" id="detalle-caja">Ventas de Caja #<?= $fCaja; ?></h3>
    <div class="panel">
        <?php if (!$cierreDetalle): ?>
            <p class="nota">No se encontró esa caja.</p>
        <?php else: ?>
            <p class="nota"><?= h($cierreDetalle['sucursal']); ?> · <?= h($cierreDetalle['usuario']); ?> ·
                Apertura <?= h($cierreDetalle['fecha_apertura']); ?> ·
                Cierre <?= h($cierreDetalle['fecha_cierre'] ?? 'Abierta'); ?></p>
            <?php if (!$ventasDetalle): ?>
                <p class="nota">Esta caja no tiene ventas confirmadas.</p>
            <?php else: ?>
                <div class="tabla-wrap"><table class="tabla">
                    <thead><tr><th>Venta</th><th>Fecha y hora</th><th>Vendedor</th><th>Productos</th><th>Efectivo</th><th>MP</th><th>Tarjeta</th><th>Total</th></tr></thead>
                    <tbody>
                    <?php foreach ($ventasDetalle as $indice => $venta): ?>
                        <tr>
                            <td><?= $indice + 1; ?></td>
                            <td><?= h($venta['fecha']); ?></td>
                            <td><?= h($venta['usuario']); ?></td>
                            <td><?php if ($venta['productos']): ?>
                                <?php foreach ($venta['productos'] as $producto): ?>
                                    <div><?= h($producto['nombre']); ?> — <?= fcant($producto['cantidad']); ?> <?= h($producto['unidad_medida']); ?>
                                        × <?= fmon($producto['precio_unitario']); ?> = <?= fmon($producto['subtotal']); ?></div>
                                <?php endforeach; ?>
                            <?php else: ?><span class="texto-suave">Detalle no disponible</span><?php endif; ?></td>
                            <td class="num"><?= fmon($venta['monto_efectivo']); ?></td>
                            <td class="num"><?= fmon($venta['monto_mp']); ?></td>
                            <td class="num"><?= fmon($venta['monto_tarjeta']); ?></td>
                            <td class="num"><strong><?= fmon($venta['total_venta']); ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>