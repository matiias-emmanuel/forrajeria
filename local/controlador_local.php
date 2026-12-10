<?php
declare(strict_types=1);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/helpers.php';

$rootUrl = '..';

session_start();
if (($_SESSION['rol'] ?? '') !== 'LOCAL') { header('Location: ' . $rootUrl . '/index.php'); exit; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

$conn = db_connect();
// Redirige a la seccion indicada y muestra un mensaje de exito o error.
function ir($sec, $msg, $err = false){
    global $rootUrl;
    header('Location: controlador_local.php?sec='.$sec.'&'.($err?'err':'msg').'='.urlencode($msg));
    exit;
}

$SUC = (int)$_SESSION['id_sucursal'];
$SUC_NOMBRE = $_SESSION['sucursal'] ?? 'Local';

/* ================= ACCIONES POST ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) ir('ventas', 'Sesión expirada.', true);
    $acc = $_POST['accion'] ?? '';
    $acciones = [
        'confirmar_venta' => 'ventas.php',
        'enviar_traslado' => 'movimientos.php',
        'recibir_traslado' => 'movimientos.php',
        'aceptar_solicitud_traslado' => 'movimientos.php',
        'rechazar_solicitud_traslado' => 'movimientos.php',
        'cerrar_caja' => 'caja.php',
        'abrir_caja' => 'caja.php',
    ];
    if (!is_string($acc) || !isset($acciones[$acc])) ir('ventas', 'Acción no reconocida.', true);
    require __DIR__ . '/acciones/' . $acciones[$acc];
}

/* ================= DATOS DE PANTALLA ================= */
$sec = $_GET['sec'] ?? 'ventas';
$msg = $_GET['msg'] ?? null; $err = $_GET['err'] ?? null;

if (!is_string($sec) || !in_array($sec, ['ventas', 'movimientos', 'cierre', 'historial'], true)) {
    $sec = 'ventas';
}

// CAMBIO: recordar por sucursal el mayor traslado pendiente visto en esta sesión.
$claveTrasladosVistos = 'traslados_vistos_hasta_' . $SUC;
$maxTrasladoPendiente = (int)run($conn, "SELECT COALESCE(MAX(t.id_traslado), 0) ultimo
    FROM traslados t JOIN estados_traslado et ON et.id_estado=t.id_estado
    WHERE t.id_sucursal_destino=? AND et.nombre='EN_TRANSITO'", 'i', [$SUC])->fetch_assoc()['ultimo'];
$maxSolicitudPendiente = (int)run($conn, 'SELECT COALESCE(MAX(id_solicitud), 0) ultimo
    FROM solicitudes_traslado
    WHERE id_sucursal_origen=? AND id_traslado IS NULL AND fecha_atencion IS NULL', 'i', [$SUC])->fetch_assoc()['ultimo'];
if ($sec === 'movimientos') {
    $_SESSION[$claveTrasladosVistos] = max((int)($_SESSION[$claveTrasladosVistos] ?? 0), $maxTrasladoPendiente);
    $_SESSION['solicitudes_traslado_vistas_hasta_' . $SUC] = max(
        (int)($_SESSION['solicitudes_traslado_vistas_hasta_' . $SUC] ?? 0),
        $maxSolicitudPendiente
    );
}
$hayTrasladosSinVer = $maxTrasladoPendiente > (int)($_SESSION[$claveTrasladosVistos] ?? 0)
    || $maxSolicitudPendiente > (int)($_SESSION['solicitudes_traslado_vistas_hasta_' . $SUC] ?? 0);

// CAMBIO: el cierre usa tabla singular y lookup de estados, sin ENUM.
$cajaAbierta = run($conn, "SELECT c.* FROM cierre_caja c
    JOIN estados_cierre ec ON ec.id_estado=c.id_estado
    WHERE c.id_sucursal=? AND ec.nombre='ABIERTA'", 'i', [$SUC])->fetch_assoc();
$productos = [];
$formas = [];

$titulos = ['ventas'=>'Ventas — Punto de Venta', 'historial'=>'Historial de ventas', 'movimientos'=>'Movimientos internos', 'cierre'=>'Cierre de caja'];

$iconosNav = [
    'ventas' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8.5 12 4l8 4.5v7L12 20l-8-4.5zm8 2.5v9m-8-7 8 4.5 8-4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'movimientos' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h11l3 4v5H4zm2-4h9l3 4H6zm0 0v12m13-5h-6m0 0 2-2m-2 2 2 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'cierre' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5h10a2 2 0 0 1 2 2V17a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6.5a2 2 0 0 1 2-2zm0 4h10M8 12h8m-8 4h5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'historial' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 1 0 2.3-5.7L4 8.5M4 4v4.5h4.5M12 7v5l3 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>'
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>POS | <?= h($SUC_NOMBRE); ?> | Forrajería los Primos</title>
<link rel="stylesheet" href="../styles/local.css?v=7">
</head>
<body data-msg="<?= h($msg ?? ''); ?>" data-err="<?= h($err ?? ''); ?>">
<div class="layout">
    <aside class="sidebar">
        <div class="sidebar-marca">
            <div class="logo-mini" title="Logo Enercop">
                <img src="<?= h($rootUrl); ?>/img/enercop.jpeg" alt="Logo Enercop">
            </div>
            <h2>Forrajería<br>los Primos</h2>
        </div>
        <nav>
            <?php foreach ($titulos as $k => $t): ?>
                <a class="nav-item <?= $sec === $k ? 'activo' : ''; ?> <?= $k === 'movimientos' && $hayTrasladosSinVer ? 'tiene-notificacion' : ''; ?>" href="?sec=<?= $k; ?>" <?= $k === 'movimientos' && $hayTrasladosSinVer ? 'aria-label="Movimientos internos: hay recepciones nuevas sin ver"' : ''; ?>>
                    <span class="nav-icon"><?= $iconosNav[$k] ?? ''; ?></span>
                    <span><?= $t; ?></span>
                    <?php if ($k === 'movimientos' && $hayTrasladosSinVer): ?><span class="nav-notificacion" aria-hidden="true">NUEVO</span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-sesion">
            <p><span class="nav-icon small"><?= $iconosNav['ventas']; ?></span> <strong><?= h($SUC_NOMBRE); ?></strong></p>
            <p>Usuario: <?= h($_SESSION['usuario']); ?></p>
            <p>Rol: Encargado de Sucursal</p>
            <a class="btn-salir" href="<?= h($rootUrl); ?>/index.php?logout=1">Cerrar sesión</a>
        </div>
    </aside>

    <div class="contenido">
        <header class="topbar">
            <h2><span class="nav-icon"><?= $iconosNav[$sec] ?? $iconosNav['ventas']; ?></span> <?= $titulos[$sec] ?? ''; ?></h2>
            <div class="topbar-derecha">
                <span class="badge-caja <?= $cajaAbierta ? 'badge-abierta' : 'badge-cerrada'; ?>"><?= $cajaAbierta ? 'Caja abierta' : 'Caja cerrada'; ?></span>
                <?php if ($sec === 'ventas'): ?>
                    <span id="connectionBadge" class="connection-badge is-offline" role="status" aria-live="polite">
                        <span class="connection-dot" aria-hidden="true"></span><span id="connectionText">Comprobando conexión</span>
                    </span>
                <?php endif; ?>
            </div>
        </header>
        <main>

        <?php require __DIR__ . '/pantallas/' . $sec . '.php'; ?>
        </main>
    </div>
</div>

<?php if ($sec === 'ventas'): ?>
<script>
// Configura los endpoints y permisos que usan el POS y el gestor offline.
window.OFFLINE_CONFIG = {
    syncUrl: '../offline/acciones/sync.php',
    salesSyncUrl: '../offline/acciones/sync-sales.php',
    posDataUrl: '../offline/acciones/pos-data.php',
    queueUrl: '../offline/acciones/queue.php',
    serviceWorkerUrl: '../sw.js',
    serviceWorkerScope: '../',
    csrf: <?= json_encode($_SESSION['csrf']); ?>,
    canSync: false,
    canSyncSales: true
};
// Proporciona los datos iniciales del POS para renderizarlo y preparar la copia local.
window.OFFLINE_POS_BOOTSTRAP = <?= json_encode([
    'csrf' => $_SESSION['csrf'],
    'branchId' => $SUC,
    'branchName' => $SUC_NOMBRE,
    'userId' => (int)$_SESSION['id_usuario'],
    'userName' => (string)$_SESSION['usuario'],
    'cashRegisterId' => $cajaAbierta ? (int)$cajaAbierta['id_cierre'] : null,
    'products' => $productos,
    'paymentMethods' => $formas,
    'fetchedAt' => gmdate(DATE_ATOM),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<script defer src="https://cdn.jsdelivr.net/npm/dexie@4.0.8/dist/dexie.min.js"></script>
<script defer src="../offline/js/offline-manager.js"></script>
<script defer src="../offline/js/pos-cache.js"></script>
<script>
var PRODUCTOS = <?= json_encode($productos, JSON_UNESCAPED_UNICODE); ?>;
var FORMAS = <?= json_encode($formas, JSON_UNESCAPED_UNICODE); ?>;
var CAJA_ABIERTA = <?= $cajaAbierta ? 'true' : 'false'; ?>;
var carrito = [], pagos = [];
// Busca un elemento de la pantalla por su ID.
function $(id){ return document.getElementById(id); }
// Formatea importes en pesos argentinos.
function fmon(n){ return '$ ' + Number(n).toLocaleString('es-AR', {minimumFractionDigits:2, maximumFractionDigits:2}); }
// Formatea cantidades con dos decimales para mostrarlas en el POS.
function fcant(n){ return Number(n).toLocaleString('es-AR', {minimumFractionDigits:2, maximumFractionDigits:2}); }
// Identifica las unidades de medida que admiten cantidades fraccionarias.
function frac(p){ return ['KG', 'G', 'LT'].indexOf(p.unidad_medida) !== -1; }
// Muestra un aviso temporal de exito o error.
function toast(t, tipo){ var d = document.createElement('div'); d.className = 'toast ' + (tipo || 'ok'); d.textContent = t; document.body.appendChild(d); setTimeout(function(){ d.remove(); }, 3500); }

// Filtra y muestra las tarjetas de productos que coinciden con la busqueda.
function renderProductos(f){
    f = (f || '').toLowerCase();
    var lista = PRODUCTOS.filter(function(p){ return p.nombre.toLowerCase().indexOf(f) > -1 || (p.codigo || '').toLowerCase().indexOf(f) > -1; });
    $('productosGrid').innerHTML = lista.length ? lista.map(function(p){
        return '<div class="producto-card" onclick="agregar(' + p.id_producto + ')">' +
            '<h4>' + p.nombre + '</h4><p class="codigo">Cód: ' + (p.codigo || 'S/C') + ' · ' + p.unidad_medida + '</p>' +
            '<p class="precio">' + fmon(p.precio_venta) + '</p>' +
            '<p class="stock' + (p.stock <= 5 ? ' stock-bajo' : '') + '">Stock: ' + fcant(p.stock) + '</p></div>';
    }).join('') : '<p class="carrito-vacio">Sin resultados.</p>';
}
// Agrega una unidad del producto al carrito si hay caja abierta y stock suficiente.
function agregar(id){
    if (!CAJA_ABIERTA) return toast('La caja está cerrada: no se puede vender.', 'error');
    var p = PRODUCTOS.find(function(x){ return x.id_producto === id; });
    var it = carrito.find(function(i){ return i.id === id; });
    var act = it ? it.cant : 0;
    if (act + (frac(p) ? 1 : 1) > p.stock) return toast('Stock insuficiente para agregar más.', 'error');
    if (it) it.cant += 1; else carrito.push({ id: id, cant: 1 });
    renderCarrito();
}
// Cambia la cantidad de un producto y la limita al stock disponible.
function cambiarCant(id, val){
    var p = PRODUCTOS.find(function(x){ return x.id_producto === id; });
    var it = carrito.find(function(i){ return i.id === id; });
    var v = parseFloat(val);
    if (isNaN(v) || v <= 0) v = 1;
    if (!frac(p)) v = Math.floor(v);
    v = Math.round(v * 100) / 100;
    if (v > p.stock) {
        v = Math.floor(Number(p.stock) * 100) / 100;
        toast('Limitado al stock disponible.', 'error');
    }
    it.cant = v; renderCarrito();
}
// Quita un producto del carrito y vuelve a actualizar sus totales.
function quitar(id){ carrito = carrito.filter(function(i){ return i.id !== id; }); renderCarrito(); }
// Calcula el subtotal de los productos del carrito.
function subtotal(){ return carrito.reduce(function(s, i){ var p = PRODUCTOS.find(function(x){ return x.id_producto === i.id; }); return s + i.cant * p.precio_venta; }, 0); }
// Dibuja el carrito y actualiza la seccion de pagos.
function renderCarrito(){
    $('carritoItems').innerHTML = carrito.length ? carrito.map(function(i){
        var p = PRODUCTOS.find(function(x){ return x.id_producto === i.id; });
        return '<div class="carrito-item"><div class="info"><strong>' + p.nombre + '</strong><br><small>' + fmon(p.precio_venta) + ' / ' + p.unidad_medida + '</small></div>' +
            '<input type="number" min="0.01" step="' + (frac(p) ? '0.01' : '1') + '" value="' + Number(i.cant).toFixed(2) + '" onchange="cambiarCant(' + i.id + ', this.value)">' +
            '<span class="item-subtotal">' + fmon(i.cant * p.precio_venta) + '</span>' +
            '<button class="btn-quitar" onclick="quitar(' + i.id + ')">✕</button></div>';
    }).join('') : '<p class="carrito-vacio">Carrito vacío.<br>Hacé clic en un producto.</p>';
    renderPagos();
}
// Agrega un medio de pago y le asigna el saldo pendiente de la venta.
function agregarPago(fid){
    if (!carrito.length) return toast('Agregá productos antes de asignar el pago.', 'error');
    if (pagos.some(function(p){ return p.fp === fid; })) return toast('Ese medio ya está en la venta.', 'error');
    var rest = subtotal() - pagos.reduce(function(s,p){ return s + p.base; }, 0);
    if (rest <= 0.009) return toast('Pago ya asignado por completo: reducí un monto para liberar restante.', 'error');
    pagos.push({ fp: fid, base: Math.round(rest * 100) / 100, cantidad_cuotas: 1 });
    renderPagos();
}
// Cambia el importe base de un medio de pago sin superar el total restante.
function cambiarBase(fid, val){
    var p = pagos.find(function(x){ return x.fp === fid; });
    var otros = pagos.reduce(function(s,x){ return s + (x.fp === fid ? 0 : x.base); }, 0);
    var v = parseFloat(val); if (isNaN(v) || v < 0) v = 0;
    var max = subtotal() - otros;
    if (v > max) { v = max; toast('No puede superar el restante.', 'error'); }
    p.base = Math.round(v * 100) / 100; renderPagos();
}
// Cambia la cantidad de cuotas de un pago y valida las opciones personalizadas.
function cambiarCuotas(fid, cantidad){
    var pago = pagos.find(function(x){ return x.fp === fid; });
    if (!pago) return;
    if (cantidad === 'otra') {
        var metodo = FORMAS.find(function(x){ return x.id_forma_pago === fid; });
        var configuradas = planesDe(metodo).map(function(plan){ return Number(plan.cantidad_cuotas); });
        var libre = 2;
        while (libre <= 24 && configuradas.indexOf(libre) !== -1) libre++;
        if (libre > 24) {
            toast('No hay otra cantidad disponible: el máximo es 24 cuotas.', 'error');
            return renderPagos();
        }
        pago.cantidad_cuotas = libre;
    } else {
        pago.cantidad_cuotas = Number(cantidad);
    }
    renderPagos();
}
// Quita un medio de pago y actualiza los importes de la venta.
function quitarPago(fid){ pagos = pagos.filter(function(x){ return x.fp !== fid; }); renderPagos(); }
// Obtiene los planes de cuotas, adaptando tambien la configuracion de formatos anteriores.
function planesDe(forma){
    if (Array.isArray(forma.planes)) return forma.planes;
    return [{cantidad_cuotas:1, recargo:Number(forma.comision_añadida) || 0, descuento:Number(forma.descuento) || 0}]
        .concat((forma.cuotas || []).map(function(cantidad){
            return {cantidad_cuotas:Number(cantidad), recargo:Number(forma.comision_añadida) || 0, descuento:Number(forma.descuento) || 0};
        }));
}
// Busca la tasa de una cantidad de cuotas o devuelve una tasa neutral si no hay configuracion.
function tasaCuota(forma, cantidad){
    return planesDe(forma).find(function(plan){ return Number(plan.cantidad_cuotas) === Number(cantidad); })
        || {cantidad_cuotas:Number(cantidad), recargo:0, descuento:0};
}
// Genera el texto del recargo o descuento porcentual aplicado.
function tasaEtiqueta(tasa){
    var recargo = Number(tasa.recargo) || 0, descuento = Number(tasa.descuento) || 0;
    var formato = function(valor){ return Number(valor).toLocaleString('es-AR', {maximumFractionDigits:2}); };
    if (recargo > 0) return '+' + formato(recargo) + '% recargo';
    if (descuento > 0) return '-' + formato(descuento) + '% descuento';
    return '0%';
}
// Devuelve la etiqueta adecuada para un pago unico o un plan de cuotas.
function nombrePlan(cantidad){
    return Number(cantidad) === 1 ? '1 pago' : Number(cantidad) + ' cuotas';
}
// Valida y aplica una cantidad de cuotas ingresada manualmente.
function cambiarCuotaPersonalizada(fid, cantidad){
    var valor = Number(cantidad);
    if (!Number.isInteger(valor) || valor < 1 || valor > 24) {
        toast('Ingresá una cantidad entera entre 1 y 24 cuotas.', 'error');
        return renderPagos();
    }
    var pago = pagos.find(function(x){ return x.fp === fid; });
    if (pago) pago.cantidad_cuotas = valor;
    renderPagos();
}
// Calcula subtotal, descuentos, recargos, totales por medio de pago y saldo pendiente.
function calc(){
    var sub = subtotal(), desc = 0, com = 0, porForma = {};
    pagos.forEach(function(pg){
        var f = FORMAS.find(function(x){ return x.id_forma_pago === pg.fp; });
        var tasa = tasaCuota(f, pg.cantidad_cuotas);
        var d = pg.base * tasa.descuento / 100, c = pg.base * tasa.recargo / 100;
        desc += d; com += c; porForma[pg.fp] = pg.base - d + c;
    });
    return { sub: sub, desc: desc, com: com, total: sub - desc + com, porForma: porForma, rest: sub - pagos.reduce(function(s,p){ return s + p.base; }, 0) };
}
// Dibuja los medios de pago, planes de cuotas y resumen de importes.
function renderPagos(){
    $('botonesPago').innerHTML = FORMAS.map(function(f){
        var planes = planesDe(f);
        var cantidades = planes.map(function(plan){ return Number(plan.cantidad_cuotas); });
        var tasas = planes.map(function(plan){
            return '<span>' + nombrePlan(plan.cantidad_cuotas) + ': ' + tasaEtiqueta(plan) + '</span>';
        }).join('');
        var usada = pagos.some(function(p){ return p.fp === f.id_forma_pago; });
        return '<div class="fp-opcion"><button type="button" class="fp-btn" ' + (usada ? 'disabled' : '') +
            ' onclick="agregarPago(' + f.id_forma_pago + ')">' + f.nombre + '<small>Planes: ' + cantidades.join(', ') +
            '</small></button><details class="fp-tasas"><summary>Ver tasas por cuotas</summary>' +
            '<div class="fp-tasas-list">' + tasas + '</div></details></div>';
    }).join('');
    $('listaPagos').innerHTML = pagos.map(function(pg){
        var f = FORMAS.find(function(x){ return x.id_forma_pago === pg.fp; });
        var t = calc();
        var planes = planesDe(f);
        var configurado = planes.some(function(plan){ return Number(plan.cantidad_cuotas) === Number(pg.cantidad_cuotas); });
        var opciones = planes.map(function(plan){
            var cantidad = Number(plan.cantidad_cuotas);
            return '<option value="' + cantidad + '"' + (configurado && Number(pg.cantidad_cuotas) === cantidad ? ' selected' : '') + '>' +
                cantidad + (cantidad === 1 ? ' pago' : ' cuotas') + '</option>';
        }).join('');
        var selectorCuotas = '<label class="pago-cuotas">Cuotas <select aria-label="Cuotas para ' + f.nombre + '" onchange="cambiarCuotas(' + pg.fp + ', this.value)">' +
            opciones + '<option value="otra"' + (configurado ? '' : ' selected') + '>Otra cantidad…</option></select>' +
            (!configurado ? '<input type="number" min="1" max="24" step="1" value="' + pg.cantidad_cuotas +
                '" aria-label="Cantidad de cuotas personalizada" onchange="cambiarCuotaPersonalizada(' + pg.fp + ', this.value)">' : '') +
            '</label>' + (!configurado ? '<small class="pago-nota-cuotas">Sin tasa configurada: se aplicará 0%. Confirmá el total con el cliente.</small>' : '');
        var totalPago = t.porForma[pg.fp];
        var detalleTotal = totalPago / Number(pg.cantidad_cuotas);
        var tasaAplicada = tasaCuota(f, pg.cantidad_cuotas);
        return '<div class="pago-item"><span class="pago-nombre">' + f.nombre + '</span>' + selectorCuotas +
            '<input type="number" step="0.01" min="0" value="' + pg.base + '" onchange="cambiarBase(' + pg.fp + ', this.value)">' +
            '<span class="pago-final">= ' + fmon(totalPago) + ' · ' + fmon(detalleTotal) + '/cuota<small>' +
            tasaEtiqueta(tasaAplicada) + ' aplicado</small></span>' +
            '<button class="btn-quitar" onclick="quitarPago(' + pg.fp + ')">✕</button></div>';
    }).join('');
    var t = calc();
    $('pSubtotal').textContent = fmon(t.sub);
    var el = $('pRestante'); el.textContent = fmon(Math.max(0, t.rest)); el.classList.toggle('ok', t.rest <= 0.009);
    $('tSubtotal').textContent = fmon(t.sub);
    $('filaDesc').hidden = t.desc <= 0; $('tDesc').textContent = '- ' + fmon(t.desc);
    $('filaCom').hidden = t.com <= 0;  $('tCom').textContent = '+ ' + fmon(t.com);
    $('tTotal').textContent = fmon(t.total);
}
// Valida el carrito y el pago; sin conexion guarda la venta en IndexedDB en vez de enviarla al formulario.
function confirmar(){
    if (!CAJA_ABIERTA) return toast('La caja está cerrada. Abrí un nuevo turno.', 'error');
    if (!carrito.length) return toast('El carrito está vacío.', 'error');
    if (!pagos.length) return toast('Debés seleccionar al menos un medio de pago.', 'error');
    var t = calc();
    if (t.rest > 0.009) return toast('Falta asignar ' + fmon(t.rest) + ' al pago.', 'error');
    // Construye y encola una venta provisional; con conexion conserva el envio normal del POS.
    if (!navigator.onLine && window.offlineSalesManager) {
        var sale = {
            branchId: <?= $SUC; ?>,
            cashRegisterId: <?= $cajaAbierta ? (int)$cajaAbierta['id_cierre'] : 'null'; ?>,
            lines: carrito.map(function(i){
                var product = PRODUCTOS.find(function(p){ return p.id_producto === i.id; });
                return {
                    id: i.id,
                    name: product.nombre,
                    unit: product.unidad_medida,
                    quantity: i.cant,
                    unitPrice: Number(product.precio_venta)
                };
            }),
            payments: pagos.map(function(payment){
                var method = FORMAS.find(function(item){ return item.id_forma_pago === payment.fp; });
                var rate = tasaCuota(method, payment.cantidad_cuotas);
                return {
                    id: payment.fp, name: method.nombre, base: payment.base,
                    cantidad_cuotas: payment.cantidad_cuotas,
                    recargo_porcentaje: Number(rate.recargo),
                    descuento_porcentaje: Number(rate.descuento)
                };
            })
        };
        var confirmButton = $('btnConfirmar');
        confirmButton.disabled = true;
        window.offlineSalesManager.queueSale(sale).then(function(){
            carrito = [];
            pagos = [];
            renderCarrito();
            toast('Venta guardada como provisional. Se sincronizará cuando haya conexión.', 'ok');
        }).catch(function(error){
            toast(error.message || 'No se pudo guardar la venta en este dispositivo.', 'error');
        }).finally(function(){ confirmButton.disabled = false; });
        return;
    }
    if (!navigator.onLine) {
        return toast('No se pudo preparar el guardado local. Revisá el aviso de preparación antes de continuar.', 'error');
    }
    $('inpItems').value = JSON.stringify(carrito.map(function(i){ return { id: i.id, cant: i.cant }; }));
    $('inpPagos').value = JSON.stringify(pagos);
    $('formVenta').hidden = false;
    $('formVenta').submit();
}
// Prepara la interfaz del POS y conecta sus controles con las funciones de venta.
document.addEventListener('DOMContentLoaded', function(){
    renderProductos();
    renderCarrito();
    $('buscador').addEventListener('input', function(e){ renderProductos(e.target.value); });
    var bc = $('btnConfirmar'); if (bc) bc.addEventListener('click', confirmar);
    var b = document.body, texto = b.dataset.msg || b.dataset.err;
    if (texto) { toast(texto, b.dataset.err ? 'error' : 'ok'); history.replaceState(null, '', 'controlador_local.php?sec=<?= h($sec); ?>'); }
});
</script>
<?php else: ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Muestra los mensajes flash de las secciones locales que no son Ventas.
    var body = document.body;
    var texto = body.dataset.msg || body.dataset.err;
    if (!texto) return;

    var toast = document.createElement('div');
    toast.className = 'toast ' + (body.dataset.err ? 'error' : 'ok');
    toast.textContent = texto;
    document.body.appendChild(toast);
    setTimeout(function () { toast.remove(); }, 3500);
    history.replaceState(null, '', 'controlador_local.php?sec=<?= h($sec); ?>');
});
</script>
<?php endif; ?>
<script src="../js/tabla-ordenable.js"></script>
</body>
</html>