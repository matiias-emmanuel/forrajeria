<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/helpers.php';

session_start();
if (!in_array($_SESSION['rol'] ?? '', ['ADMIN', 'LOCAL'], true)) {
    header('Location: ../index.php');
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$conn = db_try_connect();
$csrfToken = $_SESSION['csrf'];
$userRole = $_SESSION['rol'];
$canSync = $userRole === 'ADMIN';
$canSyncSales = $userRole === 'LOCAL';
$serverOnline = isOnline($conn);
require __DIR__ . '/pantallas/dashboard.php';
if ($conn) {
    $conn->close();
}