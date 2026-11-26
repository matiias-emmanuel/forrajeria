(function () {
    'use strict';

    var statusTimer;
    var snapshotTimer;

    async function refreshLivePosSnapshot(manager) {
        if (!navigator.onLine || !window.OFFLINE_CONFIG.posDataUrl) return;
        try {
            var response = await fetch(window.OFFLINE_CONFIG.posDataUrl, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
                cache: 'no-store'
            });
            if (!response.ok) return;
            var snapshot = await response.json();
            window.OFFLINE_POS_BOOTSTRAP = snapshot;
            window.OFFLINE_CONFIG.csrf = snapshot.csrf;
            window.PRODUCTOS = snapshot.products;
            window.FORMAS = snapshot.paymentMethods;
            window.CAJA_ABIERTA = Boolean(snapshot.cashRegisterId);
            await manager.cacheData('pos_snapshot', snapshot);
            await manager.cacheData('csrf', snapshot.csrf);
            await manager.cacheData('canSyncSales', true);
            var cashBadge = document.querySelector('.badge-caja');
            if (cashBadge) {
                cashBadge.className = 'badge-caja ' + (snapshot.cashRegisterId ? 'badge-abierta' : 'badge-cerrada');
                cashBadge.textContent = snapshot.cashRegisterId ? 'Caja abierta' : 'Caja cerrada';
            }
            await updateQueueStatus(manager);
        } catch (error) {
            var target = document.getElementById('offlinePosStatus');
            if (target) {
                target.textContent = 'No se pudo actualizar el catálogo para el modo offline: ' + error.message;
                target.hidden = false;
            }
        }
    }

    async function updateQueueStatus(manager) {
        var target = document.getElementById('offlinePosStatus');
        if (!target) return;
        var sales = await manager.db.pending_sales.toArray();
        var pending = sales.filter(function (sale) { return sale.status === 'pending'; }).length;
        var failed = sales.filter(function (sale) { return sale.status === 'failed'; }).length;
        var reserved = {};
        sales.filter(function (sale) { return sale.status !== 'synced'; }).forEach(function (sale) {
            sale.sale.lines.forEach(function (line) {
                reserved[line.id] = (reserved[line.id] || 0) + Number(line.quantity);
            });
        });
        if (window.OFFLINE_POS_BOOTSTRAP) {
            window.PRODUCTOS = window.OFFLINE_POS_BOOTSTRAP.products.map(function (product) {
                var copy = Object.assign({}, product);
                copy.stock = Math.max(0, Number(product.stock) - (reserved[product.id_producto] || 0));
                return copy;
            });
            if (typeof window.renderProductos === 'function') {
                var search = document.getElementById('buscador');
                window.renderProductos(search ? search.value : '');
            }
        }
        if (!pending && !failed) {
            target.hidden = true;
            return;
        }
        target.textContent = pending + ' venta(s) provisionales; ' + failed +
            ' requieren revisión. Abrí el POS offline para ver el detalle.';
        target.hidden = false;
    }

    try {
        var manager = new window.OfflineManager();
        window.offlineSalesManager = manager;
        manager.dbReady.then(async function () {
            await manager.cacheData('pos_snapshot', window.OFFLINE_POS_BOOTSTRAP);
            await manager.cacheData('csrf', window.OFFLINE_POS_BOOTSTRAP.csrf);
            await manager.cacheData('canSyncSales', true);
            await updateQueueStatus(manager);
        }).catch(function (error) {
            var target = document.getElementById('offlinePosStatus');
            if (target) {
                target.textContent = 'No se pudieron guardar los datos para el modo offline: ' + error.message;
                target.hidden = false;
            }
        });
        window.addEventListener('offline-queue-changed', function () {
            window.clearTimeout(statusTimer);
            statusTimer = window.setTimeout(function () { updateQueueStatus(manager); }, 100);
            if (navigator.onLine) {
                window.clearTimeout(snapshotTimer);
                snapshotTimer = window.setTimeout(function () { refreshLivePosSnapshot(manager); }, 1200);
            }
        });
    } catch (error) {
        var target = document.getElementById('offlinePosStatus');
        if (target) {
            target.textContent = error.message || 'No se pudo iniciar el almacenamiento offline.';
            target.hidden = false;
        }
    }
})();
