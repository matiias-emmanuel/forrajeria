<?php
// CAMBIO: el POS obtiene unidad y código mediante sus campos normalizados.
$productos = run($conn, 'SELECT p.id_producto, p.codigo_barra AS codigo, p.nombre, um.simbolo AS unidad_medida,
    p.precio_venta, COALESCE(s.cantidad,0) stock
    FROM productos p JOIN unidades_medida um ON um.id_unidad=p.id_unidad
    LEFT JOIN stock s ON s.id_producto=p.id_producto AND s.id_sucursal=?
    WHERE p.activo=1 ORDER BY p.nombre', 'i', [$SUC])->fetch_all(MYSQLI_ASSOC);
$formas = run($conn, "SELECT fp.id_forma_pago, fp.nombre, fp.comision_añadida, fp.descuento,
    COALESCE((SELECT GROUP_CONCAT(fpc.cantidad_cuotas ORDER BY fpc.cantidad_cuotas)
        FROM formas_pago_cuotas fpc WHERE fpc.id_forma_pago=fp.id_forma_pago), '') AS cuotas_configuradas
    FROM formas_pago fp WHERE fp.activa=1 ORDER BY fp.id_forma_pago")->fetch_all(MYSQLI_ASSOC);
foreach ($formas as &$forma) {
    $forma['cuotas'] = $forma['cuotas_configuradas'] === ''
        ? [] : array_map('intval', explode(',', $forma['cuotas_configuradas']));
    unset($forma['cuotas_configuradas']);
}
unset($forma);
?>
<?php if (!$cajaAbierta): ?>
    <div class="aviso-caja-cerrada">La caja está cerrada: no es posible realizar ventas hasta abrir un nuevo turno desde "Cierre de caja".</div>
<?php endif; ?>
<div class="offline-pos-entry">
    <a class="btn-mini" href="../offline/pos.html" target="_blank" rel="noopener noreferrer">Preparar / abrir POS offline</a>
    <span>Usá este dispositivo para guardar ventas provisionales si se corta la conexión.</span>
    <p id="offlinePosStatus" hidden role="status"></p>
</div>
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
<form id="formVenta" method="POST" hidden>
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']); ?>">
    <input type="hidden" name="accion" value="confirmar_venta">
    <input type="hidden" name="items" id="inpItems">
    <input type="hidden" name="pagos" id="inpPagos">
</form>