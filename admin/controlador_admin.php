<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/helpers.php';

$rootUrl = '..';

session_start();
if (($_SESSION['rol'] ?? '') !== 'ADMIN') { header('Location: ' . $rootUrl . '/index.php'); exit; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

$conn = db_connect();
function ir($sec, $msg, $err = false){
    global $rootUrl;
    header('Location: controlador_admin.php?sec='.$sec.'&'.($err?'err':'msg').'='.urlencode($msg));
    exit;
}

/* ================= ACCIONES POST ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) ir('panel', 'Sesión expirada.', true);
    $acc = $_POST['accion'] ?? '';
    $acciones = [
        'guardar_producto' => 'productos.php',
        'toggle_producto' => 'productos.php',
        'guardar_ajuste' => 'stock.php',
        'nueva_forma_pago' => 'pagos.php',
        'guardar_forma_pago' => 'pagos.php',
        'toggle_forma_pago' => 'pagos.php',
        'nueva_sucursal' => 'sucursales.php',
        'guardar_sucursal' => 'sucursales.php',
        'toggle_sucursal' => 'sucursales.php',
        'solicitar_traslado' => 'panel.php',
    ];
    if (!is_string($acc) || !isset($acciones[$acc])) ir('panel', 'Acción no reconocida.', true);
    require __DIR__ . '/acciones/' . $acciones[$acc];
}

/* ================= DATOS POR SECCIÓN ================= */
$sec = $_GET['sec'] ?? 'panel';
$msg = $_GET['msg'] ?? null; $err = $_GET['err'] ?? null;

$pantallas = ['panel', 'productos', 'stock', 'cierres', 'rentabilidad', 'traslados', 'pagos', 'sucursales'];
if (!is_string($sec) || !in_array($sec, $pantallas, true)) {
    $sec = 'panel';
}

$titulos = ['panel'=>'Panel de Control','productos'=>'Productos y Precios','stock'=>'Stock y Ajustes',
    'cierres'=>'Cierres de Caja','rentabilidad'=>'Rentabilidad','traslados'=>'Traslados',
    'pagos'=>'Formas de Pago','sucursales'=>'Sucursales'];

$iconosNav = [
    'panel' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 18V8.5A1.5 1.5 0 0 1 5.5 7H9v9H5.5A1.5 1.5 0 0 1 4 14.5zm7-9h7.5A1.5 1.5 0 0 1 20 10.5V18h-9V9zm0 0V18m-7 0h16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'productos' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7.5 12 3l8 4.5v9L12 21l-8-4.5zm8 4.5v9m-8-9 8 4.5 8-4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'stock' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 9.5 12 4l9 5.5-9 5.5-9-5.5zm9 5.5v5m-9-5 9 5 9-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'cierres' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5h10a2 2 0 0 1 2 2V17a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6.5a2 2 0 0 1 2-2zm0 4h10M8 12h8m-8 4h5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'rentabilidad' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 17.5V12m7 5.5V6m7 11.5v-8M4 19.5h16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'traslados' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8h11l3 4v5H4zm2-4h9l3 4H6zm0 0v12m13-5h-6m0 0 2-2m-2 2 2 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'pagos' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8.5A2.5 2.5 0 0 1 6.5 6h11A2.5 2.5 0 0 1 20 8.5v7A2.5 2.5 0 0 1 17.5 18h-11A2.5 2.5 0 0 1 4 15.5zm0 0h16M8 12h8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    'sucursales' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V8.5A2.5 2.5 0 0 1 6.5 6H10v14m4-14h3.5A2.5 2.5 0 0 1 20 8.5V20M8 10h2m6 0h2M8 14h2m6 0h2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>'
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Panel Administrador | Forrajería los Primos</title>
<link rel="stylesheet" href="../styles/admin.css?v=3">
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
                <a class="nav-item <?= $sec === $k ? 'activo' : ''; ?>" href="?sec=<?= $k; ?>">
                    <span class="nav-icon"><?= $iconosNav[$k] ?? ''; ?></span>
                    <span><?= $t; ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-sesion">
            <p><span class="nav-icon small"><?php echo $iconosNav['sucursales']; ?></span> <strong>Administrador General</strong></p>
            <p>Usuario: <?= h($_SESSION['usuario']); ?></p>
            <a class="btn-salir" href="<?= h($rootUrl); ?>/index.php?logout=1">Cerrar sesión</a>
        </div>
    </aside>

    <div class="contenido">
        <header class="topbar">
            <h2><span class="nav-icon"><?= $iconosNav[$sec] ?? $iconosNav['panel']; ?></span> <?= $titulos[$sec] ?? 'Panel'; ?></h2>
            <div class="topbar-derecha">
                <span class="badge-caja badge-abierta"><span class="nav-icon small"><?= $iconosNav['sucursales']; ?></span> Vista global 3 locales</span>
            </div>
        </header>
        <main>

        <?php require __DIR__ . '/pantallas/' . $sec . '.php'; ?>
        </main>
    </div>
</div>

<script>
function abrirFormaPago(f) {
    document.getElementById('fpNombre').textContent = f.nombre;
    document.getElementById('fpNombreInput').value = f.nombre;
    document.getElementById('fpNombreInput').setCustomValidity('');
    document.getElementById('fpId').value = f.id_forma_pago;
    document.getElementById('fpRecargo').value = f.comision_añadida;
    document.getElementById('fpDescuento').value = f.descuento;
    document.querySelectorAll('#modalFormaPago [name="cuotas[]"]').forEach(function (checkbox) {
        checkbox.checked = f.cuotas.indexOf(Number(checkbox.value)) !== -1;
    });
    actualizarExclusionPorcentajes('editar');
    document.getElementById('modalFormaPago').hidden = false;
}

function abrirProducto(p) {
    var esEdicion = p && p.id_producto;
    document.getElementById('tituloModalProducto').textContent = esEdicion ? 'Editar producto' : 'Nuevo producto';
    document.getElementById('prodId').value = esEdicion ? p.id_producto : 0;
    document.getElementById('prodNombre').value = esEdicion ? p.nombre : '';
    document.getElementById('prodCodigo').value = esEdicion ? (p.codigo || 'Sin código asignado') : '';
    // CAMBIO: el selector trabaja con la clave foránea de unidades_medida.
    document.getElementById('prodUnidad').value = esEdicion ? p.id_unidad : document.getElementById('prodUnidad').options[0].value;
    document.getElementById('prodCosto').value = esEdicion ? p.precio_costo : '';
    document.getElementById('prodVenta').value = esEdicion ? p.precio_venta : '';
    document.getElementById('prodMin').value = esEdicion ? p.stock_minimo : 5;
    document.getElementById('modalProducto').hidden = false;
}
function abrirSucursal(s) {
    document.getElementById('sucursalId').value = s.id_sucursal;
    document.getElementById('sucursalNombre').value = s.nombre;
    document.getElementById('sucursalNombre').setCustomValidity('');
    document.getElementById('sucursalDireccion').value = s.direccion || '';
    document.getElementById('sucursalTelefono').value = s.telefono || '';
    document.getElementById('sucursalPassword').value = '';
    establecerContrasenaSucursalVisible(false);

    var usuarios = s.usuarios || [];
    var selector = document.getElementById('selectorUsuarioSucursal');
    selector.replaceChildren();
    usuarios.forEach(function (usuario) {
        var opcion = document.createElement('option');
        opcion.value = usuario.id_usuario;
        opcion.textContent = usuario.usuario + ' — ' + usuario.nombre_completo;
        opcion.dataset.usuario = usuario.usuario;
        opcion.dataset.nombre = usuario.nombre_completo;
        selector.appendChild(opcion);
    });

    var hayUsuarios = usuarios.length > 0;
    document.getElementById('sucursalUsuarioId').value = hayUsuarios ? usuarios[0].id_usuario : '';
    document.getElementById('selectorUsuarioSucursalBloque').hidden = usuarios.length < 2;
    document.getElementById('crearUsuarioSucursalBloque').hidden = hayUsuarios;
    document.getElementById('chkCrearUsuarioSucursal').checked = !hayUsuarios;
    if (hayUsuarios) seleccionarUsuarioSucursal();
    else {
        document.getElementById('sucursalUsuario').value = '';
        document.getElementById('sucursalNombreEncargado').value = '';
    }
    actualizarFormularioUsuarioSucursal();
    document.getElementById('modalEditarSucursal').hidden = false;
}
function seleccionarUsuarioSucursal() {
    var selector = document.getElementById('selectorUsuarioSucursal');
    var opcion = selector.options[selector.selectedIndex];
    document.getElementById('sucursalUsuarioId').value = opcion ? opcion.value : '';
    document.getElementById('sucursalUsuario').value = opcion ? opcion.dataset.usuario : '';
    document.getElementById('sucursalUsuario').setCustomValidity('');
    document.getElementById('sucursalNombreEncargado').value = opcion ? opcion.dataset.nombre : '';
    document.getElementById('sucursalPassword').value = '';
    establecerContrasenaSucursalVisible(false);
    actualizarFormularioUsuarioSucursal();
}
function alternarVisibilidadContrasenaSucursal() {
    var password = document.getElementById('sucursalPassword');
    establecerContrasenaSucursalVisible(password.type === 'password');
}
function establecerContrasenaSucursalVisible(visible) {
    var password = document.getElementById('sucursalPassword');
    var boton = document.getElementById('sucursalTogglePassword');
    password.type = visible ? 'text' : 'password';
    boton.textContent = visible ? 'Ocultar' : 'Mostrar';
    boton.setAttribute('aria-label', visible ? 'Ocultar contraseña' : 'Mostrar contraseña');
    boton.setAttribute('aria-pressed', visible ? 'true' : 'false');
}
function actualizarFormularioUsuarioSucursal() {
    var usuarioId = document.getElementById('sucursalUsuarioId').value;
    var crearUsuario = document.getElementById('chkCrearUsuarioSucursal').checked;
    var habilitado = usuarioId !== '' || crearUsuario;
    var esNuevo = usuarioId === '';
    var bloque = document.getElementById('datosUsuarioSucursal');
    var nombreUsuario = document.getElementById('sucursalUsuario');
    var nombreCompleto = document.getElementById('sucursalNombreEncargado');
    var password = document.getElementById('sucursalPassword');

    bloque.hidden = !habilitado;
    nombreUsuario.disabled = !habilitado;
    nombreCompleto.disabled = !habilitado;
    password.disabled = !habilitado;
    nombreUsuario.required = habilitado;
    nombreCompleto.required = habilitado;
    password.required = habilitado && esNuevo;
    document.getElementById('sucursalPasswordLabel').textContent = esNuevo
        ? 'Contraseña provisoria *'
        : 'Nueva contraseña (opcional)';
    password.placeholder = esNuevo ? '' : 'Dejar en blanco para conservar la actual';
}
var chkUsuario = document.getElementById('chkUsuario');
if (chkUsuario) {
    chkUsuario.addEventListener('change', function (e) {
        document.getElementById('bloqueUsuario').hidden = !e.target.checked;
    });
}
/* mostrar y quitar notificaciones temporales*/
(function () {
    var b = document.body;
    var texto = b.dataset.msg || b.dataset.err;
    if (texto) {
        var t = document.createElement('div');
        t.className = 'toast ' + (b.dataset.err ? 'error' : 'ok');
        t.textContent = texto;
        document.body.appendChild(t);
        setTimeout(function () { t.remove(); }, 3500);
        history.replaceState(null, '', 'controlador_admin.php?sec=<?= h($sec); ?>');
    }
})();
</script>
<script src="../js/tabla-ordenable.js"></script>
</body>
</html>