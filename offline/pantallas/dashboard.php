<?php
// Expone al JavaScript del modulo las rutas y permisos proporcionados por el controlador.
$offlineConfig = [
    'syncUrl' => 'acciones/sync.php',
    'salesSyncUrl' => 'acciones/sync-sales.php',
    'posDataUrl' => 'acciones/pos-data.php',
    'queueUrl' => 'acciones/queue.php',
    'serviceWorkerUrl' => '../sw.js',
    'serviceWorkerScope' => '../',
    'csrf' => $csrfToken,
    'canSync' => $canSync,
    'canSyncSales' => $canSyncSales,
    'serverOnline' => $serverOnline,
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Modo sin conexión | Forrajería los Primos</title>
<link rel="stylesheet" href="../styles/offline.css?v=2">
<script>window.OFFLINE_CONFIG = <?= json_encode($offlineConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<script defer src="https://cdn.jsdelivr.net/npm/dexie@4.0.8/dist/dexie.min.js"></script>
<script defer src="js/offline-manager.js"></script>
<script defer src="js/queue-ui.js"></script>
</head>
<body>
<main class="offline-shell">
    <header class="offline-header">
        <div>
            <a class="back-link" href="<?= $userRole === 'ADMIN' ? '../admin/controlador_admin.php' : '../local/controlador_local.php'; ?>">Volver al sistema</a>
            <h1>Operación sin conexión</h1>
        </div>
        <span id="connectionBadge" class="connection-badge" role="status" aria-live="polite">
            <span class="connection-dot" aria-hidden="true"></span><span id="connectionText">Comprobando conexión</span>
        </span>
    </header>

    <section class="summary-row" aria-label="Resumen de sincronización">
        <div class="summary-item"><span class="summary-label">Pendientes</span><strong id="pendingCount">0</strong></div>
        <div class="summary-item"><span class="summary-label">Con error</span><strong id="failedCount">0</strong></div>
        <button id="syncNow" class="sync-button" type="button" <?= ($canSync || $canSyncSales) ? '' : 'disabled title="La sincronización de escritura no está habilitada para este rol."'; ?>>
            <span aria-hidden="true">↻</span> Sincronizar ahora
        </button>
    </section>

    <!-- Aclara que permisos de sincronizacion tiene el rol de esta sesion. -->
    <?php if (!$canSync && !$canSyncSales): ?>
    <p class="notice">La cola local está disponible en este navegador, pero este rol no puede sincronizar operaciones.</p>
    <?php elseif (!$canSync): ?>
    <p class="notice">Las ventas offline se sincronizan desde el POS. La sincronización del catálogo sigue habilitada únicamente para administradores.</p>
    <?php endif; ?>

    <div id="offlineNotice" class="offline-notice" hidden>Sin conexión. Los cambios compatibles se guardarán en este dispositivo.</div>
    <p id="moduleError" class="module-error" role="alert" hidden></p>

    <section class="content-section">
        <div class="section-heading"><div><p class="eyebrow">Este dispositivo</p><h2>Cola de operaciones</h2></div></div>
        <div id="queueList" class="queue-list" aria-live="polite"><p class="empty-state">Cargando cola local…</p></div>
    </section>

    <!-- El historial remoto complementa la cola local que se muestra arriba. -->
    <section class="content-section history-section">
        <div class="section-heading"><div><p class="eyebrow">Servidor</p><h2>Últimas sincronizaciones</h2></div></div>
        <div id="syncHistory" class="history-list"><p class="empty-state">Cargando historial…</p></div>
    </section>
    <footer class="offline-footer">Los datos pendientes permanecen en este navegador hasta sincronizarse o eliminarlos.</footer>
</main>
</body>
</html>