// Conecta la pantalla de operaciones pendientes con OfflineManager y su historial.
(function () {
    'use strict';

    // Se usa al renderizar datos externos de IndexedDB o del servidor; evita mostrar "null" y convierte
    // cualquier otro valor a texto antes de asignarlo a un elemento HTML.
    function escapeText(value) {
        return String(value == null ? '' : value);
    }

    // Se llama cada vez que la cola o el historial muestran createdAt/synced_at; convierte el valor
    // a una fecha legible con el formato regional de Argentina.
    function formatDate(value) {
        return new Date(value).toLocaleString('es-AR');
    }

    // Se ejecuta al abrir la pantalla, al cambiar IndexedDB y al volver a visible la pestana; excluye las
    // operaciones synced, cuenta pendientes y errores, y agrega botones de reintentar o eliminar segun el estado.
    function renderQueue(manager) {
        manager.db.pending_operations.toArray().then(function (operations) {
            var list = document.getElementById('queueList');
            var pendingCount = document.getElementById('pendingCount');
            var failedCount = document.getElementById('failedCount');
            operations = operations.filter(function (operation) { return operation.status !== 'synced'; });
            var pending = operations.filter(function (operation) { return operation.status === 'pending'; }).length;
            var failed = operations.filter(function (operation) { return operation.status === 'failed'; }).length;
            pendingCount.textContent = pending;
            failedCount.textContent = failed;
            if (!operations.length) {
                list.innerHTML = '<p class="empty-state">No hay operaciones pendientes.</p>';
                return;
            }
            list.replaceChildren();
            operations.sort(function (a, b) { return a.createdAt - b.createdAt; }).forEach(function (operation) {
                var row = document.createElement('article');
                row.className = 'queue-item';
                var main = document.createElement('div');
                main.className = 'queue-main';
                var title = document.createElement('strong');
                title.textContent = operation.type + ' · ' + operation.table;
                var details = document.createElement('span');
                details.textContent = formatDate(operation.createdAt) + ' · intento ' + operation.attempts + '/3';
                var status = document.createElement('span');
                status.className = 'operation-status status-' + operation.status;
                status.textContent = operation.status === 'failed' ? 'Error' : 'Pendiente';
                main.append(title, details);
                var controls = document.createElement('div');
                controls.className = 'queue-controls';
                if (operation.status === 'failed') {
                    var retry = document.createElement('button');
                    retry.type = 'button'; retry.dataset.action = 'retry'; retry.dataset.id = operation.id;
                    retry.textContent = 'Reintentar'; controls.appendChild(retry);
                }
                var remove = document.createElement('button');
                remove.type = 'button'; remove.dataset.action = 'remove'; remove.dataset.id = operation.id;
                remove.className = 'quiet-button'; remove.textContent = 'Eliminar'; controls.append(status, remove);
                row.append(main, controls);
                if (operation.lastError) {
                    var error = document.createElement('p'); error.className = 'operation-error'; error.textContent = operation.lastError; row.appendChild(error);
                }
                list.appendChild(row);
            });
        });
    }

    // Se llama al cargar la pantalla y al recuperar conexion; consulta queue.php y reemplaza el historial
    // cuando el usuario autorizado tiene acceso al servidor.
    function loadHistory() {
        var target = document.getElementById('syncHistory');
        fetch(window.OFFLINE_CONFIG.queueUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (response) { if (!response.ok) throw new Error('Historial no disponible. Ejecutá la migración SQL.'); return response.json(); })
            .then(function (payload) {
                target.replaceChildren();
                if (!payload.history || !payload.history.length) {
                    target.innerHTML = '<p class="empty-state">Todavía no hay sincronizaciones registradas.</p>'; return;
                }
                payload.history.forEach(function (item) {
                    var row = document.createElement('div'); row.className = 'history-item';
                    var name = document.createElement('strong'); name.textContent = item.operation_type + ' · ' + item.table_name;
                    var date = document.createElement('span'); date.textContent = formatDate(item.synced_at || item.created_at);
                    var state = document.createElement('span'); state.className = 'history-status'; state.textContent = item.status;
                    row.append(name, date, state); target.appendChild(row);
                });
            }).catch(function (error) { target.textContent = error.message; });
    }

    // Se ejecuta al terminar de cargar el documento; crea OfflineManager, habilita los controles segun permisos
    // y conecta las acciones manuales, los cambios de cola y la actualizacion al recuperar foco o conexion.
    document.addEventListener('DOMContentLoaded', function () {
        var manager;
        try { manager = new window.OfflineManager(); }
        catch (error) {
            var moduleError = document.getElementById('moduleError'); moduleError.textContent = error.message; moduleError.hidden = false; return;
        }
        var syncButton = document.getElementById('syncNow');
        syncButton.addEventListener('click', function () { manager.syncPending(); });
        document.getElementById('queueList').addEventListener('click', function (event) {
            var action = event.target.dataset.action;
            var id = Number(event.target.dataset.id);
            if (!id) return;
            if (action === 'retry') manager.retry(id);
            if (action === 'remove') manager.remove(id);
        });
        window.addEventListener('offline-queue-changed', function () { renderQueue(manager); });
        window.addEventListener('online', loadHistory);
        manager.dbReady.then(function () {
            manager.db.cached_data.put({ key: 'csrf', value: window.OFFLINE_CONFIG.csrf, updatedAt: Date.now() });
            manager.db.cached_data.put({ key: 'canSync', value: window.OFFLINE_CONFIG.canSync, updatedAt: Date.now() });
            manager.db.cached_data.put({ key: 'canSyncSales', value: window.OFFLINE_CONFIG.canSyncSales, updatedAt: Date.now() });
            syncButton.disabled = !window.OFFLINE_CONFIG.canSync && !window.OFFLINE_CONFIG.canSyncSales;
            renderQueue(manager); loadHistory(); manager.updateConnection();
        });
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { renderQueue(manager); loadHistory(); } });
    });
})();