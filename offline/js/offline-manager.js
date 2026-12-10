// Define el gestor compartido de almacenamiento local, conectividad y sincronizacion.
(function (global) {
    'use strict';

    var config = global.OFFLINE_CONFIG || {};
    var DB_NAME = 'OfflineDB';

    // Abre OfflineDB, prepara el Service Worker y sincroniza colas al iniciar si hay conexion.
    function OfflineManager() {
        if (!global.Dexie) throw new Error('No se pudo cargar Dexie.js. Conectate y recargá el módulo.');
        this.db = new global.Dexie(DB_NAME);
        this.db.version(2).stores({
            pending_operations: '++id, &uuid, type, table, createdAt, status, attempts',
            cached_data: '&key, updatedAt',
            pending_sales: '++id, &uuid, createdAt, status, attempts'
        });
        this.syncing = false;
        this.dbReady = this.db.open().then(async function () {
            if (!config.csrf) {
                var savedToken = await this.db.cached_data.get('csrf');
                var savedPermission = await this.db.cached_data.get('canSync');
                var savedSalesPermission = await this.db.cached_data.get('canSyncSales');
                if (savedToken) config.csrf = savedToken.value;
                if (savedPermission) config.canSync = savedPermission.value;
                if (savedSalesPermission) config.canSyncSales = savedSalesPermission.value;
            }
            await this.pruneSynced();
        }.bind(this));
        this.bindNetworkEvents();
        this.registerServiceWorker();
        this.updateConnection();
        if (global.navigator.onLine && !config.deferSync) {
            this.dbReady.then(this.syncPending.bind(this)).catch(this.reportError.bind(this));
        }
    }

    // Actualiza el estado de conexion y dispara la sincronizacion cuando vuelve internet.
    OfflineManager.prototype.bindNetworkEvents = function () {
        var self = this;
        global.addEventListener('online', function () {
            self.updateConnection();
            if (!config.deferSync) self.syncPending().catch(self.reportError.bind(self));
        });
        global.addEventListener('offline', function () { self.updateConnection(); });
    };

    // Registra el Service Worker del POS, espera a que se active y limpia un registro antiguo.
    OfflineManager.prototype.registerServiceWorker = function () {
        var supported = 'serviceWorker' in navigator &&
            (location.protocol === 'https:' || location.hostname === 'localhost');
        if (!supported) {
            this.serviceWorkerReady = Promise.reject(new Error('Este navegador no permite preparar el POS para trabajar sin conexión.'));
        } else {
            this.serviceWorkerRegistration = navigator.serviceWorker.register(
                config.serviceWorkerUrl || 'sync-service.js',
                { scope: config.serviceWorkerScope || './' }
            );
            this.serviceWorkerReady = this.serviceWorkerRegistration.then(function (registration) {
                return new Promise(function (resolve, reject) {
                    var worker = registration.installing || registration.waiting || registration.active;
                    if (!worker) {
                        reject(new Error('No se pudo iniciar el service worker del POS.'));
                        return;
                    }
                    function checkState() {
                        if (worker.state === 'activated') resolve(registration);
                        else if (worker.state === 'redundant') {
                            reject(new Error('Falló la instalación del service worker del POS.'));
                        }
                    }
                    worker.addEventListener('statechange', checkState);
                    checkState();
                });
            }).then(async function (registration) {
                var legacyScope = new URL('../offline/', location.href).href;
                var legacyScript = new URL('../offline/sync-service.js', location.href).href;
                var registrations = await navigator.serviceWorker.getRegistrations();
                await Promise.all(registrations.filter(function (candidate) {
                    var worker = candidate.active || candidate.waiting || candidate.installing;
                    return candidate.scope === legacyScope && worker && worker.scriptURL === legacyScript;
                }).map(function (candidate) { return candidate.unregister(); }));
                return registration;
            });
        }
        this.serviceWorkerReady.then(function () {
            this.setPreparationStatus('POS preparado automáticamente para trabajar sin conexión.');
        }.bind(this)).catch(function (error) {
            this.setPreparationStatus('No se pudo completar la preparación automática: ' + error.message, true);
            this.reportError(error);
        }.bind(this));
    };

    // Valida y guarda una operacion CRUD generica para enviarla al servidor mas tarde.
    OfflineManager.prototype.queueOperation = async function (type, table, data) {
        await this.dbReady;
        type = String(type || '').toUpperCase();
        if (['INSERT', 'UPDATE', 'DELETE'].indexOf(type) === -1) throw new Error('Tipo de operación no válido.');
        if (!/^[a-z][a-z0-9_]{0,49}$/i.test(table)) throw new Error('Nombre de entidad no válido.');
        if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('Los datos deben ser un objeto.');
        var entry = {
            uuid: crypto.randomUUID(), type: type, table: table, data: data,
            timestamp: new Date().toISOString(), createdAt: Date.now(), status: 'pending',
            attempts: 0, lastError: ''
        };
        await this.db.pending_operations.add(entry);
        await this.requestBackgroundSync();
        this.dispatchQueueChanged();
        if (navigator.onLine) this.syncPending().catch(this.reportError.bind(this));
        return entry.uuid;
    };

    // Envia en lotes las operaciones y ventas pendientes, y actualiza sus estados locales.
    OfflineManager.prototype.syncPending = async function () {
        if (this.syncing || !navigator.onLine || (!config.canSync && !config.canSyncSales)) return;
        await this.dbReady;
        this.syncing = true;
        this.updateConnection(true);
        try {
            if (config.canSync) {
                var queue = await this.db.pending_operations.where('status').equals('pending').sortBy('createdAt');
                for (var offset = 0; offset < queue.length; offset += 50) {
                    var retryBatch = queue.slice(offset, offset + 50).filter(function (operation) { return operation.attempts < 3; });
                    while (retryBatch.length) {
                        var response;
                        try {
                            response = await fetch(config.syncUrl, {
                                method: 'POST', credentials: 'same-origin',
                                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': config.csrf },
                                body: JSON.stringify({ operations: retryBatch })
                            });
                        } catch (networkError) {
                            retryBatch = await this.recordBatchFailure(retryBatch, networkError.message, true);
                            if (retryBatch.length) await new Promise(function (resolve) { setTimeout(resolve, 500); });
                            continue;
                        }
                        if (!response.ok) {
                            retryBatch = await this.recordBatchFailure(retryBatch, 'HTTP ' + response.status, response.status >= 500 || response.status === 429);
                            if (!response.status || (response.status < 500 && response.status !== 429)) break;
                            if (retryBatch.length) await new Promise(function (resolve) { setTimeout(resolve, 500); });
                            continue;
                        }
                        var payload = await response.json();
                        var byUuid = new Map((payload.results || []).map(function (item) { return [item.uuid, item]; }));
                        var nextBatch = [];
                        for (var itemIndex = 0; itemIndex < retryBatch.length; itemIndex++) {
                            var queued = retryBatch[itemIndex];
                            var result = byUuid.get(queued.uuid);
                            if (result && result.status === 'synced') {
                                await this.db.pending_operations.update(queued.id, { status: 'synced', syncedAt: Date.now(), lastError: '' });
                            } else {
                                var attempts = queued.attempts + 1;
                                var canRetry = result && result.retryable !== false && attempts < 3;
                                await this.db.pending_operations.update(queued.id, {
                                    attempts: attempts, status: canRetry ? 'pending' : 'failed',
                                    lastError: (result && result.error) || 'Respuesta incompleta del servidor.'
                                });
                                if (canRetry) { queued.attempts = attempts; nextBatch.push(queued); }
                            }
                        }
                        retryBatch = nextBatch;
                        if (retryBatch.length) await new Promise(function (resolve) { setTimeout(resolve, 500); });
                    }
                }
            }
            if (config.canSyncSales) await this.syncSalesPending();
        } finally {
            this.syncing = false;
            this.updateConnection();
            this.dispatchQueueChanged();
        }
    };

    // Valida una venta con la snapshot local y la agrega a la cola de ventas offline.
    OfflineManager.prototype.queueSale = async function (sale) {
        await this.dbReady;
        if (global.OFFLINE_POS_BOOTSTRAP) {
            await this.cacheData('pos_snapshot', global.OFFLINE_POS_BOOTSTRAP);
            await this.cacheData('csrf', global.OFFLINE_POS_BOOTSTRAP.csrf);
        }
        if (!sale || !Array.isArray(sale.lines) || !sale.lines.length ||
            !Array.isArray(sale.payments) || !sale.payments.length) {
            throw new Error('La venta requiere productos y medios de pago.');
        }
        var entry = {
            uuid: crypto.randomUUID(),
            createdAt: new Date().toISOString(),
            sale: sale,
            status: 'pending',
            attempts: 0,
            lastError: ''
        };
        await this.db.transaction('rw', this.db.pending_sales, this.db.cached_data, async function () {
            var cached = await this.db.cached_data.get('pos_snapshot');
            var snapshot = cached && cached.value;
            if (!snapshot || !snapshot.cashRegisterId ||
                Number(snapshot.branchId) !== Number(sale.branchId) ||
                Number(snapshot.cashRegisterId) !== Number(sale.cashRegisterId)) {
                throw new Error('No hay una caja abierta guardada para esta sucursal.');
            }
            var queuedSales = await this.db.pending_sales.toArray();
            var reserved = {};
            queuedSales.filter(function (queued) { return queued.status !== 'synced'; }).forEach(function (queued) {
                queued.sale.lines.forEach(function (line) {
                    reserved[line.id] = (reserved[line.id] || 0) + Number(line.quantity);
                });
            });
            sale.lines.forEach(function (line) {
                var product = snapshot.products.find(function (item) { return Number(item.id_producto) === Number(line.id); });
                var amount = Number(line.quantity);
                if (!product || !Number.isFinite(amount) || amount <= 0 ||
                    amount + (reserved[line.id] || 0) > Number(product.stock)) {
                    throw new Error('El stock offline no alcanza para completar la venta.');
                }
            });
            await this.db.pending_sales.add(entry);
        }.bind(this));
        await this.requestBackgroundSync();
        this.dispatchQueueChanged();
        if (navigator.onLine && config.canSyncSales) {
            this.syncPending().catch(this.reportError.bind(this));
        }
        return entry.uuid;
    };

    // Envia ventas pendientes al endpoint del POS y registra confirmaciones o errores.
    OfflineManager.prototype.syncSalesPending = async function () {
        var sales = await this.db.pending_sales.where('status').equals('pending').sortBy('createdAt');
        var batch = sales.filter(function (sale) { return sale.attempts < 3; }).slice(0, 20);
        while (batch.length) {
            var response;
            try {
                response = await fetch(config.salesSyncUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': config.csrf },
                    body: JSON.stringify({ sales: batch })
                });
            } catch (error) {
                batch = await this.recordSalesFailure(batch, error.message, true);
                continue;
            }
            if (!response.ok) {
                var failureMessage = 'HTTP ' + response.status;
                var failureBody = await response.text();
                if (failureBody) {
                    try {
                        var failurePayload = JSON.parse(failureBody);
                        if (failurePayload.error) failureMessage = failurePayload.error;
                    } catch (parseError) {
                        failureMessage = 'El servidor respondió HTTP ' + response.status + ' con un mensaje no válido.';
                    }
                }
                batch = await this.recordSalesFailure(batch, failureMessage, response.status >= 500 || response.status === 429);
                if (response.status < 500 && response.status !== 429) break;
                continue;
            }
            var payload = await response.json();
            var resultMap = new Map((payload.results || []).map(function (result) { return [result.uuid, result]; }));
            var retryBatch = [];
            for (var index = 0; index < batch.length; index++) {
                var queued = batch[index];
                var result = resultMap.get(queued.uuid);
                if (result && result.status === 'synced') {
                    await this.db.pending_sales.update(queued.id, {
                        status: 'synced', syncedAt: Date.now(), serverSaleId: result.sale_id, lastError: ''
                    });
                } else {
                    var attempts = queued.attempts + 1;
                    var canRetry = result && result.retryable !== false && attempts < 3;
                    await this.db.pending_sales.update(queued.id, {
                        attempts: attempts,
                        status: canRetry ? 'pending' : 'failed',
                        lastError: (result && result.error) || 'La venta requiere revisión.'
                    });
                    if (canRetry) {
                        queued.attempts = attempts;
                        retryBatch.push(queued);
                    }
                }
            }
            batch = retryBatch;
        }
    };

    // Registra un fallo para cada venta del lote y conserva en cola las que pueden reintentarse.
    OfflineManager.prototype.recordSalesFailure = async function (batch, message, retryable) {
        var retryBatch = [];
        for (var index = 0; index < batch.length; index++) {
            var sale = batch[index];
            var attempts = sale.attempts + 1;
            var canRetry = retryable && attempts < 3;
            await this.db.pending_sales.update(sale.id, {
                attempts: attempts,
                status: canRetry ? 'pending' : 'failed',
                lastError: message || 'No se pudo conectar con el servidor.'
            });
            if (canRetry) {
                sale.attempts = attempts;
                retryBatch.push(sale);
            }
        }
        this.dispatchQueueChanged();
        return retryBatch;
    };

    // Restablece una venta fallida y vuelve a intentar sincronizarla si hay conexion.
    OfflineManager.prototype.retrySale = async function (id) {
        await this.db.pending_sales.update(id, { status: 'pending', attempts: 0, lastError: '' });
        this.dispatchQueueChanged();
        if (navigator.onLine && config.canSyncSales) return this.syncPending();
    };

    // Actualiza intentos y errores de un lote de operaciones CRUD que no pudo sincronizarse.
    OfflineManager.prototype.recordBatchFailure = async function (batch, message, retryable) {
        var nextBatch = [];
        for (var index = 0; index < batch.length; index++) {
            var operation = batch[index];
            var attempts = operation.attempts + 1;
            var canRetry = retryable && attempts < 3;
            await this.db.pending_operations.update(operation.id, {
                attempts: attempts,
                status: canRetry ? 'pending' : 'failed',
                lastError: message || 'No se pudo conectar con el servidor.'
            });
            if (canRetry) { operation.attempts = attempts; nextBatch.push(operation); }
        }
        return nextBatch;
    };

    // Solicita al navegador una sincronizacion en segundo plano si Background Sync esta disponible.
    OfflineManager.prototype.requestBackgroundSync = async function () {
        if (!this.serviceWorkerRegistration || !('SyncManager' in global)) return;
        try {
            var registration = await this.serviceWorkerRegistration;
            if (registration && registration.sync) await registration.sync.register('offline-operations');
        } catch (error) {
            if (error.name === 'NotAllowedError' || error.name === 'NotSupportedError' ||
                /Background Sync is disabled/i.test(error.message || '')) {
                global.dispatchEvent(new CustomEvent('offline-background-sync-unavailable'));
                return;
            }
            this.reportError(error);
        }
    };

    // Reabre una operacion CRUD fallida y solicita su sincronizacion.
    OfflineManager.prototype.retry = async function (id) {
        await this.db.pending_operations.update(id, { status: 'pending', attempts: 0, lastError: '' });
        this.dispatchQueueChanged();
        if (navigator.onLine) return this.syncPending();
    };

    // Elimina una operacion CRUD de la cola local.
    OfflineManager.prototype.remove = async function (id) {
        await this.db.pending_operations.delete(id);
        this.dispatchQueueChanged();
    };

    // Guarda un valor identificado por clave en el almacen cached_data de IndexedDB.
    OfflineManager.prototype.cacheData = async function (key, value) {
        await this.dbReady;
        await this.db.cached_data.put({ key: String(key), value: value, updatedAt: Date.now() });
    };

    // Recupera de IndexedDB el valor asociado a una clave o devuelve null si no existe.
    OfflineManager.prototype.getCachedData = async function (key) {
        await this.dbReady;
        var record = await this.db.cached_data.get(String(key));
        return record ? record.value : null;
    };

    // Limita a 100 registros el historial local de operaciones y ventas ya sincronizadas.
    OfflineManager.prototype.pruneSynced = async function () {
        var completed = await this.db.pending_operations.where('status').equals('synced').sortBy('syncedAt');
        if (completed.length > 100) {
            await this.db.pending_operations.bulkDelete(completed.slice(0, completed.length - 100).map(function (item) { return item.id; }));
        }
        var completedSales = await this.db.pending_sales.where('status').equals('synced').sortBy('syncedAt');
        if (completedSales.length > 100) {
            await this.db.pending_sales.bulkDelete(completedSales.slice(0, completedSales.length - 100).map(function (item) { return item.id; }));
        }
    };

    // Refleja en la pantalla si el POS esta conectado, desconectado o sincronizando.
    OfflineManager.prototype.updateConnection = function (syncing) {
        var badge = document.getElementById('connectionBadge');
        var label = document.getElementById('connectionText');
        var notice = document.getElementById('offlineNotice');
        if (!badge || !label) return;
        var state = syncing ? 'syncing' : (navigator.onLine ? 'online' : 'offline');
        badge.className = 'connection-badge is-' + state;
        label.textContent = state === 'syncing' ? 'Sincronizando' : (state === 'online' ? 'Con conexión' : 'Sin conexión');
        if (notice) notice.hidden = state !== 'offline';
        var confirmButton = document.getElementById('btnConfirmar');
        if (confirmButton) confirmButton.textContent = state === 'offline' ? 'Guardar venta provisional' : 'Confirmar venta';
    };

    // Muestra el resultado de la preparacion offline y marca visualmente los errores.
    OfflineManager.prototype.setPreparationStatus = function (message, failed) {
        var target = document.getElementById('offlinePreparationStatus');
        if (!target) return;
        target.textContent = message;
        target.classList.toggle('is-error', Boolean(failed));
    };

    // Notifica a la interfaz que una cola local cambio y debe volver a mostrarse.
    OfflineManager.prototype.dispatchQueueChanged = function () {
        global.dispatchEvent(new CustomEvent('offline-queue-changed'));
    };

    // Presenta un error del modulo en el elemento destinado a mensajes de error.
    OfflineManager.prototype.reportError = function (error) {
        var target = document.getElementById('moduleError');
        if (!target) return;
        target.textContent = error && error.message ? error.message : 'No se pudo iniciar el módulo offline.';
        target.hidden = false;
    };

    global.OfflineManager = OfflineManager;
})(window);