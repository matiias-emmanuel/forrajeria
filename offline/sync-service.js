'use strict';

var CACHE_NAME = 'forrajeria-offline-v4';
var PRECACHE_URLS = ['../styles/offline.css', './js/offline-manager.js', './js/queue-ui.js', './offline.html', './pos.html', './js/pos-app.js'];
var DB_NAME = 'OfflineDB';

self.addEventListener('install', function (event) {
    event.waitUntil(caches.open(CACHE_NAME).then(function (cache) {
        return Promise.all([
            cache.addAll(PRECACHE_URLS).catch(function () { return undefined; }),
            cache.add('https://cdn.jsdelivr.net/npm/dexie@4.0.8/dist/dexie.min.js').catch(function () { return undefined; })
        ]);
    }).then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (event) {
    event.waitUntil(caches.keys().then(function (keys) {
        return Promise.all(keys.filter(function (key) { return key.indexOf('forrajeria-offline-') === 0 && key !== CACHE_NAME; }).map(function (key) { return caches.delete(key); }));
    }).then(function () { return self.clients.claim(); }));
});

self.addEventListener('fetch', function (event) {
    var requestUrl = new URL(event.request.url);
    if (event.request.method !== 'GET') return;
    var isNavigation = event.request.mode === 'navigate';
    var isStaticAsset = /\.(?:css|js|png|jpe?g|webp|svg|woff2?)$/i.test(requestUrl.pathname) || requestUrl.pathname.endsWith('/offline.html');
    if (requestUrl.origin !== self.location.origin && requestUrl.hostname !== 'cdn.jsdelivr.net') return;
    if (requestUrl.origin === self.location.origin && !isNavigation && !isStaticAsset) return;
    if (isNavigation) {
        event.respondWith(fetch(event.request).catch(function () {
            return caches.match(event.request).then(function (page) {
                if (page) return page;
                return caches.match(new URL('offline.html', self.registration.scope).toString()).then(function (fallback) {
                    return fallback || Response.error();
                });
            });
        }));
        return;
    }
    event.respondWith(caches.match(event.request).then(function (cached) {
        if (cached) return cached;
        return fetch(event.request).then(function (response) {
            if (response && response.ok && (requestUrl.origin === self.location.origin || response.type === 'cors')) {
                var copy = response.clone();
                caches.open(CACHE_NAME).then(function (cache) { cache.put(event.request, copy); });
            }
            return response;
        });
    }).catch(function () { return Response.error(); }));
});

self.addEventListener('sync', function (event) {
    if (event.tag === 'offline-operations') event.waitUntil(syncFromDatabase());
});

function openOfflineDatabase() {
    return new Promise(function (resolve, reject) {
        var request = indexedDB.open(DB_NAME);
        request.onupgradeneeded = function () {
            var database = request.result;
            if (!database.objectStoreNames.contains('pending_operations')) {
                var operations = database.createObjectStore('pending_operations', { keyPath: 'id', autoIncrement: true });
                operations.createIndex('uuid', 'uuid', { unique: true });
                operations.createIndex('status', 'status');
                operations.createIndex('createdAt', 'createdAt');
                operations.createIndex('type', 'type');
                operations.createIndex('table', 'table');
                operations.createIndex('attempts', 'attempts');
            }
            if (!database.objectStoreNames.contains('cached_data')) {
                var cached = database.createObjectStore('cached_data', { keyPath: 'key' });
                cached.createIndex('updatedAt', 'updatedAt');
            }
            if (!database.objectStoreNames.contains('pending_sales')) {
                var sales = database.createObjectStore('pending_sales', { keyPath: 'id', autoIncrement: true });
                sales.createIndex('uuid', 'uuid', { unique: true });
                sales.createIndex('status', 'status');
                sales.createIndex('createdAt', 'createdAt');
                sales.createIndex('attempts', 'attempts');
            }
        };
        request.onsuccess = function () { resolve(request.result); };
        request.onerror = function () { reject(request.error); };
    });
}

function readQueuedOperations(database) {
    return new Promise(function (resolve, reject) {
        var stores = ['pending_operations', 'cached_data'];
        var hasSalesStore = database.objectStoreNames.contains('pending_sales');
        if (hasSalesStore) stores.push('pending_sales');
        var transaction = database.transaction(stores, 'readonly');
        var operationsRequest = transaction.objectStore('pending_operations').getAll();
        var salesRequest = hasSalesStore ? transaction.objectStore('pending_sales').getAll() : null;
        var tokenRequest = transaction.objectStore('cached_data').get('csrf');
        var salesPermissionRequest = transaction.objectStore('cached_data').get('canSyncSales');
        transaction.oncomplete = function () {
            resolve({
                operations: operationsRequest.result,
                sales: salesRequest ? salesRequest.result : [],
                token: tokenRequest.result && tokenRequest.result.value,
                canSyncSales: salesPermissionRequest.result && salesPermissionRequest.result.value
            });
        };
        transaction.onerror = function () { reject(transaction.error); };
    });
}

function markBackgroundResults(database, operations, results) {
    return new Promise(function (resolve, reject) {
        var transaction = database.transaction('pending_operations', 'readwrite');
        var store = transaction.objectStore('pending_operations');
        var resultMap = new Map(results.map(function (result) { return [result.uuid, result]; }));
        operations.forEach(function (operation) {
            var result = resultMap.get(operation.uuid);
            if (result && result.status === 'synced') {
                operation.status = 'synced';
                operation.syncedAt = Date.now();
                operation.lastError = '';
                store.put(operation);
            } else {
                var attempts = operation.attempts + 1;
                operation.attempts = attempts;
                operation.status = result && result.retryable === false || attempts >= 3 ? 'failed' : 'pending';
                operation.lastError = result && result.error || 'Sincronización en segundo plano pendiente.';
                store.put(operation);
            }
        });
        var completedRequest = store.index('status').getAll('synced');
        completedRequest.onsuccess = function () {
            var completed = completedRequest.result.sort(function (a, b) { return b.syncedAt - a.syncedAt; });
            completed.slice(100).forEach(function (operation) { store.delete(operation.id); });
        };
        transaction.oncomplete = resolve;
        transaction.onerror = function () { reject(transaction.error); };
    });
}

function markBackgroundSalesResults(database, sales, results) {
    return new Promise(function (resolve, reject) {
        var transaction = database.transaction('pending_sales', 'readwrite');
        var store = transaction.objectStore('pending_sales');
        var resultMap = new Map(results.map(function (result) { return [result.uuid, result]; }));
        sales.forEach(function (sale) {
            var result = resultMap.get(sale.uuid);
            if (result && result.status === 'synced') {
                sale.status = 'synced';
                sale.syncedAt = Date.now();
                sale.serverSaleId = result.sale_id;
                sale.lastError = '';
            } else {
                var attempts = sale.attempts + 1;
                sale.attempts = attempts;
                var canRetry = result && result.retryable !== false && attempts < 3;
                sale.status = canRetry ? 'pending' : 'failed';
                sale.lastError = result && result.error || 'La venta requiere revisión.';
            }
            store.put(sale);
        });
        transaction.oncomplete = resolve;
        transaction.onerror = function () { reject(transaction.error); };
    });
}

async function syncFromDatabase() {
    var database = await openOfflineDatabase();
    try {
        var queue = await readQueuedOperations(database);
        if (!queue.token) throw new Error('Falta el token de sesión para sincronizar.');
        var pending = queue.operations.filter(function (operation) { return operation.status === 'pending' && operation.attempts < 3; }).sort(function (a, b) { return a.createdAt - b.createdAt; });
        for (var offset = 0; offset < pending.length; offset += 50) {
            var batch = pending.slice(offset, offset + 50);
            var response = await fetch(new URL('acciones/sync.php', self.registration.scope), {
                method: 'POST', credentials: 'include',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': queue.token },
                body: JSON.stringify({ operations: batch })
            });
            if (!response.ok) throw new Error('El servidor rechazó la sincronización.');
            var payload = await response.json();
            await markBackgroundResults(database, batch, payload.results || []);
        }
        var pendingSales = queue.sales.filter(function (sale) {
            return sale.status === 'pending' && sale.attempts < 3;
        }).sort(function (a, b) { return a.createdAt - b.createdAt; });
        if (queue.canSyncSales && pendingSales.length) {
            for (var salesOffset = 0; salesOffset < pendingSales.length; salesOffset += 20) {
                var salesBatch = pendingSales.slice(salesOffset, salesOffset + 20);
                var salesResponse = await fetch(new URL('acciones/sync-sales.php', self.registration.scope), {
                    method: 'POST',
                    credentials: 'include',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': queue.token },
                    body: JSON.stringify({ sales: salesBatch })
                });
                if (!salesResponse.ok) throw new Error('El servidor rechazó la sincronización de ventas.');
                var salesPayload = await salesResponse.json();
                await markBackgroundSalesResults(database, salesBatch, salesPayload.results || []);
            }
        }
    } finally {
        database.close();
    }
}