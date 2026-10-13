(function (global) {
    'use strict';

    var config = global.OFFLINE_CONFIG || {};
    var DB_NAME = 'OfflineDB';

    function OfflineManager() {
        if (!global.Dexie) throw new Error('No se pudo cargar Dexie.js. Conectate y recargá el módulo.');
        this.db = new global.Dexie(DB_NAME);
        this.db.version(1).stores({
            pending_operations: '++id, &uuid, type, table, createdAt, status, attempts',
            cached_data: '&key, updatedAt'
        });
        this.syncing = false;
        this.dbReady = this.db.open().then(async function () {
            if (!config.csrf) {
                var savedToken = await this.db.cached_data.get('csrf');
                var savedPermission = await this.db.cached_data.get('canSync');
                if (savedToken) config.csrf = savedToken.value;
                if (savedPermission) config.canSync = savedPermission.value;
            }
            await this.pruneSynced();
        }.bind(this));
        this.bindNetworkEvents();
        this.registerServiceWorker();
        if (global.navigator.onLine) this.dbReady.then(this.syncPending.bind(this)).catch(this.reportError.bind(this));
    }

    OfflineManager.prototype.bindNetworkEvents = function () {
        var self = this;
        global.addEventListener('online', function () {
            self.updateConnection();
            self.syncPending().catch(self.reportError.bind(self));
        });
        global.addEventListener('offline', function () { self.updateConnection(); });
    };

    OfflineManager.prototype.registerServiceWorker = function () {
        if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost')) {
            navigator.serviceWorker.register(config.serviceWorkerUrl || 'js/sync-service.js', {
                scope: config.serviceWorkerScope || './'
            }).catch(this.reportError.bind(this));
        }
    };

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

    OfflineManager.prototype.syncPending = async function () {
        if (this.syncing || !navigator.onLine || !config.canSync) return;
        await this.dbReady;
        this.syncing = true;
        this.updateConnection(true);
        try {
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
        } finally {
            this.syncing = false;
            this.updateConnection();
            this.dispatchQueueChanged();
        }
    };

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

    OfflineManager.prototype.requestBackgroundSync = async function () {
        if (!('serviceWorker' in navigator) || !('SyncManager' in global)) return;
        try {
            var registration = await navigator.serviceWorker.ready;
            await registration.sync.register('offline-operations');
        } catch (error) {
            this.reportError(error);
        }
    };

    OfflineManager.prototype.retry = async function (id) {
        await this.db.pending_operations.update(id, { status: 'pending', attempts: 0, lastError: '' });
        this.dispatchQueueChanged();
        if (navigator.onLine) return this.syncPending();
    };

    OfflineManager.prototype.remove = async function (id) {
        await this.db.pending_operations.delete(id);
        this.dispatchQueueChanged();
    };

    OfflineManager.prototype.cacheData = async function (key, value) {
        await this.dbReady;
        await this.db.cached_data.put({ key: String(key), value: value, updatedAt: Date.now() });
    };

    OfflineManager.prototype.getCachedData = async function (key) {
        await this.dbReady;
        var record = await this.db.cached_data.get(String(key));
        return record ? record.value : null;
    };

    OfflineManager.prototype.pruneSynced = async function () {
        var completed = await this.db.pending_operations.where('status').equals('synced').sortBy('syncedAt');
        if (completed.length > 100) {
            await this.db.pending_operations.bulkDelete(completed.slice(0, completed.length - 100).map(function (item) { return item.id; }));
        }
    };

    OfflineManager.prototype.updateConnection = function (syncing) {
        var badge = document.getElementById('connectionBadge');
        var label = document.getElementById('connectionText');
        var notice = document.getElementById('offlineNotice');
        if (!badge || !label) return;
        var state = syncing ? 'syncing' : (navigator.onLine ? 'online' : 'offline');
        badge.className = 'connection-badge is-' + state;
        label.textContent = state === 'syncing' ? 'Sincronizando' : (state === 'online' ? 'Con conexión' : 'Sin conexión');
        if (notice) notice.hidden = state !== 'offline';
    };

    OfflineManager.prototype.dispatchQueueChanged = function () {
        global.dispatchEvent(new CustomEvent('offline-queue-changed'));
    };

    OfflineManager.prototype.reportError = function (error) {
        var target = document.getElementById('moduleError');
        if (!target) return;
        target.textContent = error && error.message ? error.message : 'No se pudo iniciar el módulo offline.';
        target.hidden = false;
    };

    global.OfflineManager = OfflineManager;
})(window);