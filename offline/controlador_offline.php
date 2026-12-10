<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/helpers.php';

// Valida que el usuario tenga un rol permitido para consultar la cola local.
session_start();
if (!in_array($_SESSION['rol'] ?? '', ['ADMIN', 'LOCAL'], true)) {
    header('Location: ../index.php');
    exit;
}
// Crea un token CSRF para proteger las solicitudes de sincronizacion.
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$conn = db_try_connect();
$csrfToken = $_SESSION['csrf'];
$userRole = $_SESSION['rol'];
// Habilita cada tipo de sincronizacion segun el rol de la sesion.
$canSync = $userRole === 'ADMIN';
$canSyncSales = $userRole === 'LOCAL';
$serverOnline = isOnline($conn);
// Renderiza la interfaz con las rutas, permisos y estado calculados para esta sesion.
require __DIR__ . '/pantallas/dashboard.php';
if ($conn) {
    $conn->close();
}