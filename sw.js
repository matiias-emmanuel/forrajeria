'use strict';

var CACHE_NAME = 'forrajeria-offline-v5';
var DB_NAME = 'OfflineDB';
var APP_BASE = self.registration.scope;
var PRECACHE_URLS = [
    new URL('styles/local.css?v=7', APP_BASE).toString(),
    new URL('styles/offline.css', APP_BASE).toString(),
    new URL('styles/offline.css?v=2', APP_BASE).toString(),
    new URL('offline/js/offline-manager.js', APP_BASE).toString(),
    new URL('offline/js/pos-cache.js', APP_BASE).toString(),
    new URL('offline/js/queue-ui.js', APP_BASE).toString(),
    new URL('offline/offline.html', APP_BASE).toString(),
    new URL('js/tabla-ordenable.js', APP_BASE).toString(),
    new URL('img/enercop.jpeg', APP_BASE).toString(),
    'https://cdn.jsdelivr.net/npm/dexie@4.0.8/dist/dexie.min.js'
];
var POS_URL = new URL('local/controlador_local.php', APP_BASE);
var POS_CACHE_URL = new URL('local/controlador_local.php?sec=ventas', APP_BASE);

// Se ejecuta una sola vez al instalar una version nueva; descarga PRECACHE_URLS, reemplaza el cache
// identificado por CACHE_NAME y activa el Service Worker sin esperar a que cierren las pestañas.
self.addEventListener('install', function (event) {
    event.waitUntil(caches.open(CACHE_NAME).then(function (cache) {
        return cache.addAll(PRECACHE_URLS);
    }).then(function () { return self.skipWaiting(); }));
});

// Se ejecuta despues de instalar el nuevo Service Worker; borra solo caches antiguas de forrajeria
// y toma control de las paginas ya abiertas bajo el alcance registrado.
self.addEventListener('activate', function (event) {
    event.waitUntil(caches.keys().then(function (keys) {
        return Promise.all(keys.filter(function (key) {
            return key.indexOf('forrajeria-offline-') === 0 && key !== CACHE_NAME;
        }).map(function (key) { return caches.delete(key); }));
    }).then(function () { return self.clients.claim(); }));
});

// Se dispara ante cada solicitud GET del alcance; entrega el POS desde cache si no hay red o responde
// 500, y guarda bajo demanda los recursos locales y Dexie que aun no estaban precargados.
self.addEventListener('fetch', function (event) {
    if (event.request.method !== 'GET') return;
    var requestUrl = new URL(event.request.url);
    var isDexie = requestUrl.hostname === 'cdn.jsdelivr.net' &&
        requestUrl.pathname.endsWith('/dexie.min.js');
    var isLocalAsset = requestUrl.origin === self.location.origin &&
        /\.(?:css|js|png|jpe?g|webp|svg|woff2?)$/i.test(requestUrl.pathname);
    var isPosNavigation = event.request.mode === 'navigate' &&
        requestUrl.origin === self.location.origin &&
        requestUrl.pathname === POS_URL.pathname &&
        (!requestUrl.searchParams.has('sec') || requestUrl.searchParams.get('sec') === 'ventas');

    if (isPosNavigation) {
        // Busca una copia guardada del POS y usa la respuesta de error como ultimo recurso.
        function cachedPosPage(fallback) {
            return caches.open(CACHE_NAME).then(function (cache) {
                return cache.match(event.request).then(function (page) {
                    return page || cache.match(POS_CACHE_URL.toString()).then(function (cachedPos) {
                        return cachedPos || fallback || Response.error();
                    });
                });
            });
        }
        event.respondWith(fetch(event.request).then(function (response) {
            return response.status >= 500 ? cachedPosPage(response) : response;
        }).catch(function () { return cachedPosPage(); }));
        return;
    }

    if (!isLocalAsset && !isDexie) return;
    event.respondWith(caches.open(CACHE_NAME).then(function (cache) {
        return cache.match(event.request).then(function (cached) {
            if (cached) return cached;
            return fetch(event.request).then(function (response) {
                if (response && response.ok) {
                    cache.put(event.request, response.clone());
                }
                return response;
            });
        });
    }));
});

// Se ejecuta cuando el navegador dispara el evento sync 'offline-operations'; procesa IndexedDB solo
// si existe el registro solicitado y mantiene el trabajador ocupado hasta terminar syncFromDatabase.
self.addEventListener('sync', function (event) {
    if (event.tag === 'offline-operations') event.waitUntil(syncFromDatabase());
});

// Se llama desde syncFromDatabase antes de procesar una cola; abre IndexedDB y crea las tablas e indices
// pendientes solo cuando el navegador encuentra la base por primera vez o una version sin esos almacenes.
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

// Se ejecuta desde syncFromDatabase despues de abrir la base; obtiene operaciones, ventas, token CSRF
// y permiso de ventas en una unica lectura y acepta bases que todavia no tengan pending_sales.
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

// Se llama despues de enviar cada lote de operaciones desde el Service Worker; marca sincronizados los
// UUID confirmados, aumenta intentos en errores reintentables y conserva solo los ultimos 100 sincronizados.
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

// Se ejecuta despues de recibir la respuesta de sync-sales.php para un lote; guarda sale_id en las ventas
// confirmadas y deja pending o failed segun retryable y la cantidad de intentos acumulados.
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

// Se ejecuta desde el evento Background Sync; lee solo registros pending con menos de tres intentos,
// envia operaciones en lotes de 50 y ventas en lotes de 20, y siempre cierra la base al finalizar.
async function syncFromDatabase() {
    var database = await openOfflineDatabase();
    try {
        var queue = await readQueuedOperations(database);
        if (!queue.token) throw new Error('Falta el token de sesión para sincronizar.');
        var pending = queue.operations.filter(function (operation) {
            return operation.status === 'pending' && operation.attempts < 3;
        }).sort(function (a, b) { return a.createdAt - b.createdAt; });
        for (var offset = 0; offset < pending.length; offset += 50) {
            var batch = pending.slice(offset, offset + 50);
            var response = await fetch(new URL('offline/acciones/sync.php', self.registration.scope), {
                method: 'POST',
                credentials: 'include',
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
                var salesResponse = await fetch(new URL('offline/acciones/sync-sales.php', self.registration.scope), {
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
