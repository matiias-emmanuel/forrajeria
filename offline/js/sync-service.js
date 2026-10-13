'use strict';

var CACHE_NAME = 'forrajeria-offline-v1';
var PRECACHE_URLS = ['../../styles/offline.css', './offline-manager.js', './queue-ui.js', './offline.html'];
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
            return caches.match(new URL('offline.html', self.registration.scope).toString()).then(function (page) { return page || Response.error(); });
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
        var request = indexedDB.open(DB_NAME, 1);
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
        };
        request.onsuccess = function () { resolve(request.result); };
        request.onerror = function () { reject(request.error); };
    });
}

function readQueuedOperations(database) {
    return new Promise(function (resolve, reject) {
        var transaction = database.transaction(['pending_operations', 'cached_data'], 'readonly');
        var operationsRequest = transaction.objectStore('pending_operations').getAll();
        var tokenRequest = transaction.objectStore('cached_data').get('csrf');
        transaction.oncomplete = function () { resolve({ operations: operationsRequest.result, token: tokenRequest.result && tokenRequest.result.value }); };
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
    } finally {
        database.close();
    }
}