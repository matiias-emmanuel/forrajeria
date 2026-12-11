<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/helpers.php';

// Se ejecuta al entrar a la pantalla offline; permite solo sesiones ADMIN o LOCAL y redirige al login
// general si el usuario no tiene alguno de esos roles.
session_start();
if (!in_array($_SESSION['rol'] ?? '', ['ADMIN', 'LOCAL'], true)) {
    header('Location: ../index.php');
    exit;
}
// Se ejecuta al cargar el controlador si la sesion aun no tiene token; genera una clave aleatoria
// para validar las solicitudes POST mientras dure esa sesion.
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$conn = db_try_connect();
$csrfToken = $_SESSION['csrf'];
$userRole = $_SESSION['rol'];
// Se calcula despues de validar la sesion; ADMIN puede sincronizar operaciones del catalogo y LOCAL
// puede sincronizar ventas, mientras que otros permisos quedan deshabilitados por defecto.
$canSync = $userRole === 'ADMIN';
$canSyncSales = $userRole === 'LOCAL';
$serverOnline = isOnline($conn);
// Renderiza la interfaz con las rutas, permisos y estado calculados para esta sesion.
require __DIR__ . '/pantallas/dashboard.php';
if ($conn) {
    $conn->close();
}