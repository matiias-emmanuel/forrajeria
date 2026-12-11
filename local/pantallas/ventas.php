<?php
// CAMBIO: el POS obtiene unidad y código mediante sus campos normalizados.
$productos = run($conn, 'SELECT p.id_producto, p.codigo_barra AS codigo, p.nombre, um.simbolo AS unidad_medida,
    p.precio_costo, p.precio_venta, COALESCE(s.cantidad,0) stock
    FROM productos p JOIN unidades_medida um ON um.id_unidad=p.id_unidad
    LEFT JOIN stock s ON s.id_producto=p.id_producto AND s.id_sucursal=?
    WHERE p.activo=1 ORDER BY p.nombre', 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
$formas = run($conn, 'SELECT id_forma_pago, nombre FROM formas_pago
    WHERE activa=1 ORDER BY id_forma_pago')->fetch_all(MYSQLI_ASSOC);
$planesPorForma = [];
$planesConfigurados = run($conn, 'SELECT fpc.id_forma_pago, fpc.cantidad_cuotas, fpc.recargo, fpc.descuento
    FROM formas_pago_cuotas fpc JOIN formas_pago fp ON fp.id_forma_pago=fpc.id_forma_pago
    WHERE fp.activa=1 ORDER BY fpc.id_forma_pago, fpc.cantidad_cuotas')->fetch_all(MYSQLI_ASSOC);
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
?>
<?php if (!$cajaAbierta): ?>
    <div class="aviso-caja-cerrada">La caja está cerrada: no es posible realizar ventas hasta abrir un nuevo turno desde "Cierre de caja".</div>
<?php endif; ?>
<div id="offlineNotice" class="offline-notice" hidden role="status">
    Sin conexión. Las ventas se guardan en este dispositivo y se sincronizan automáticamente al recuperar internet.
</div>
<p id="offlinePreparationStatus" class="offline-preparation" role="status" aria-live="polite">
    Preparando automáticamente este POS para trabajar sin conexión…
</p>
<div class="pos-grid">
    <div class="panel">
        <div class="buscador">
            <label for="buscador">Buscar producto por nombre o código</label>
            <input type="search" id="buscador" placeholder="Escribí para buscar...">
        </div>
        <div class="productos-grid" id="productosGrid"></div>
    </div>
    <div class="panel carrito">
        <h3>Venta actual</h3>
        <div id="carritoItems"></div>
        <div class="formas-pago" id="botonesPago"></div>
        <div id="listaPagos"></div>
        <div class="pago-resumen">
            <span>Subtotal: <strong id="pSubtotal"></strong></span>
            <span>Restante: <strong id="pRestante"></strong></span>
        </div>
        <div class="totales">
            <div class="fila"><span>Subtotal</span><span id="tSubtotal"></span></div>
            <div class="fila" id="filaDesc" hidden><span>Descuentos</span><span id="tDesc"></span></div>
            <div class="fila" id="filaCom" hidden><span>Recargos</span><span id="tCom"></span></div>
            <div class="fila total-final"><span>TOTAL</span><span id="tTotal"></span></div>
        </div>
        <button class="btn-primario btn-confirmar" id="btnConfirmar" <?= $cajaAbierta ? '' : 'disabled'; ?>>Confirmar venta</button>
    </div>
</div>
<!-- Estos elementos los actualiza pos-cache.js para informar y mostrar ventas offline. -->
<p id="offlinePosStatus" class="offline-pos-status" hidden role="status" aria-live="polite"></p>
<section id="offlineSalesQueue" class="offline-sales-queue" aria-label="Ventas pendientes de sincronización" hidden></section>
<form id="formVenta" method="POST" hidden>
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
    <input type="hidden" name="accion" value="confirmar_venta">
    <input type="hidden" name="items" id="inpItems">
    <input type="hidden" name="pagos" id="inpPagos">
</form>