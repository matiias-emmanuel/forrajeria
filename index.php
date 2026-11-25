<?php
/* ============================================================
   FORRAJERÍA LOS PRIMOS — Pantalla de Inicio de Sesión (HU1 / RF03)
   Archivo único: PHP + HTML + CSS + JS
   BD: forrajeria_db — script "Forrajería V1.sql"
   ============================================================ */

require_once __DIR__ . '/config/database.php';
/* SETUP de un solo uso: ponelo en true, abrí la página UNA vez
   (genera los hashes bcrypt reales de admin123/local123 y corrige
   el typo 'local_ sur' del script V1), y volvelo a poner en false. */
const SETUP_HASHES = false;

/* RF03: sesión abierta durante el horario comercial (12 hs) */
session_set_cookie_params(['lifetime' => 43200, 'httponly' => true, 'samesite' => 'Lax']);
ini_set('session.gc_maxlifetime', '43200');
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

/* ---------------- CONEXIÓN ---------------- */
$conn = db_connect();
/* ---------------- SETUP de un solo uso ---------------- */
if (SETUP_HASHES) {
    $conn->query("UPDATE usuarios SET usuario = 'local_sur' WHERE usuario = 'local_ sur'");
    // CAMBIO: credenciales y tabla de roles coinciden con el esquema normalizado.
    $stmt = $conn->prepare('UPDATE usuarios SET `contraseña` = ? WHERE usuario = ?');
    foreach ([
        ['admin',        'admin123'],
        ['local_centro', 'local123'],
        ['local_norte',  'local123'],
        ['local_sur',    'local123'],
    ] as [$u, $p]) {
        $h = password_hash($p, PASSWORD_DEFAULT);
        $stmt->bind_param('ss', $h, $u);
        $stmt->execute();
    }
    $stmt->close();
    die('✅ Hashes generados y usuario local_sur corregido. Poné SETUP_HASHES en false y recargá.');
}

/* ---------------- LOGOUT ---------------- */
if (isset($_GET['logout'])) {
    session_unset();
    session_destroy();
    header('Location: index.php');
    exit;
}

$error = '';

/* ---------------- LOGIN (HU1 / RF03) ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        $error = 'Sesión expirada. Volvé a intentar.';
    } else {
        $usuario = trim($_POST['usuario'] ?? '');
        $stmt = $conn->prepare(
            'SELECT u.id_usuario, u.usuario, u.`contraseña` AS password_hash, u.nombre_completo,
                    u.activo, u.id_sucursal,
                    CASE WHEN r.id_rol=1 THEN \'ADMIN\' ELSE \'LOCAL\' END AS rol,
                    s.nombre AS sucursal
             FROM usuarios u
             JOIN rol r              ON r.id_rol = u.id_rol
             LEFT JOIN sucursales s ON s.id_sucursal = u.id_sucursal
             WHERE u.usuario = ?'
        );
        $stmt->bind_param('s', $usuario);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($u && (int)$u['activo'] === 1 && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['id_usuario']  = (int)$u['id_usuario'];
            $_SESSION['usuario']     = $u['usuario'];
            $_SESSION['nombre']      = $u['nombre_completo'];
            $_SESSION['rol']         = $u['rol'];  // 'ADMIN' | 'LOCAL'
            $_SESSION['id_sucursal'] = $u['id_sucursal'] !== null ? (int)$u['id_sucursal'] : null;
            $_SESSION['sucursal']    = $u['sucursal'];

            /* HU1: redirección por rol */
            header('Location: ' . (strtoupper($u['rol']) === 'ADMIN' ? 'admin/controlador_admin.php' : 'local/controlador_local.php'));
            exit;
        }
        $error = 'Usuario o contraseña incorrectos';  // mensaje exacto HU1
    }
}
$conn->close();
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Ingreso | Forrajería los Primos</title>
<link rel="stylesheet" href="styles/login.css?v=2">
</head>
<body>

<div class="fondo-decorativo" aria-hidden="true">
    <span class="huella huella-1">🐾</span>
    <span class="huella huella-2">🐾</span>
    <span class="huella huella-3">🐾</span>
</div>

<main class="contenedor-login">
    <section class="tarjeta-login">
        <!-- Apartado para el ícono de Enercop: guardar logo en img/enercop.png y descomentar -->
        <div class="logo-enercop" title="logo-Enercop">
            <img src="img/enercop.jpeg" alt="enercop">
            <!-- <span class="logo-placeholder">⚡</span> -->
        </div>
        <p class="marca-enercop">Enercop</p>
        <h1>Forrajería los Primos</h1>
        <p class="subtitulo">Sistema de Gestión de Ventas y Stock</p>

        <?php if (isset($_SESSION['rol'])): ?>
            <!-- ===== Sesión iniciada (persistencia RF03) ===== -->
            <div class="sesion-caja">
                <p class="sesion-hola">Hola, <?= htmlspecialchars($_SESSION['nombre'], ENT_QUOTES); ?> 👋</p>
                <p>
                    <span class="badge-rol <?= $_SESSION['rol'] === 'ADMIN' ? 'es-admin' : 'es-local'; ?>">
                        <?= $_SESSION['rol'] === 'ADMIN'
                            ? '👑 Administrador General'
                            : '🏪 ' . htmlspecialchars($_SESSION['sucursal'] ?? 'Local', ENT_QUOTES); ?>
                    </span>
                </p>
                <p class="sesion-nota">Sesión activa (RF03). Cuando existan los dashboards en PHP,
                   el sistema redirige automático a
                   <?= $_SESSION['rol'] === 'ADMIN' ? 'Panel de Control' : 'Punto de Venta'; ?>.</p>
            </div>
            <a class="btn-ingresar" href="index.php?logout=1">Cerrar sesión</a>

        <?php else: ?>
            <!-- ===== Formulario de acceso (RF03 / HU1) ===== -->
            <form class="formulario-login" method="POST" action="index.php" id="formLogin">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES); ?>">

                <div class="campo">
                    <label for="usuario">Usuario</label>
                    <input type="text" id="usuario" name="usuario"
                           value="<?= htmlspecialchars($_POST['usuario'] ?? '', ENT_QUOTES); ?>"
                           placeholder="Ej: local_centro / admin"
                           autocomplete="username" required autofocus>
                </div>

                <div class="campo">
                    <label for="password">Contraseña</label>
                    <div class="pass-wrap">
                        <input type="password" id="password" name="password"
                               placeholder="••••••••" autocomplete="current-password" required>
                        <button type="button" class="pass-toggle" id="passToggle" title="Mostrar / ocultar" aria-label="Mostrar u ocultar contraseña">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Zm9.5 3.2A3.2 3.2 0 1 0 12 8.8a3.2 3.2 0 0 0 0 6.4Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                    </div>
                    <small class="caps-warn" id="capsWarn" hidden>⚠ Bloq Mayús activado</small>
                </div>

                <?php if ($error !== ''): ?>
                    <div class="mensaje-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES); ?></div>
                <?php endif; ?>

                <button type="submit" class="btn-ingresar">Ingresar al sistema</button>
                <p class="hint-cred">Prueba: admin / admin123 · local_centro / local123</p><!-- quitar en producción -->
            </form>
        <?php endif; ?>

        <footer class="pie-tarjeta">
            <p>© 2026 Forrajería los Primos — Desarrollo: <strong>Enercop</strong></p>
        </footer>
    </section>
</main>

<script>
(function () {
    var pass = document.getElementById('password');
    if (!pass) return; // pantalla de sesión iniciada no tiene formulario
    var toggle = document.getElementById('passToggle');
    var caps = document.getElementById('capsWarn');

    if (!toggle) return;

    toggle.addEventListener('click', function () {
        pass.type = pass.type === 'password' ? 'text' : 'password';
        var isPassword = pass.type === 'password';
        toggle.innerHTML = isPassword ? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Zm9.5 3.2A3.2 3.2 0 1 0 12 8.8a3.2 3.2 0 0 0 0 6.4Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>' : '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18M10.5 10.5A3 3 0 0 0 13.5 13.5M9.1 5.8A10.6 10.6 0 0 1 12 5c6 0 9.5 7 9.5 7a16.8 16.8 0 0 1-4.2 5.2M6.8 6.8A16.4 16.4 0 0 0 2.5 12S6 19 12 19c1.7 0 3.1-.4 4.3-1.1" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        pass.focus();
    });
    ['keydown', 'keyup'].forEach(function (ev) {
        pass.addEventListener(ev, function (e) {
            if (e.getModifierState) caps.hidden = !e.getModifierState('CapsLock');
        });
    });
})();
</script>
</body>
</html>