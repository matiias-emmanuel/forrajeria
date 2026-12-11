// Inicializa el soporte offline del POS y conecta sus datos, eventos y elementos de interfaz.
(function () {
    'use strict';

    var statusTimer;
    var manager;
    var cacheName = 'forrajeria-offline-v5';
    var snapshotError = '';

    // Se usa durante la carga, actualizacion o reintento del POS; muestra el mensaje recibido y oculta el
    // elemento automaticamente cuando no existe una novedad que comunicar.
    function showStatus(message) {
        var target = document.getElementById('offlinePosStatus');
        if (!target) return;
        target.textContent = message;
        target.hidden = !message;
    }

    // Se llama al calcular subtotales, totales y montos de pagos; aplica el separador regional argentino
    // y dos decimales antes de mostrar el importe.
    function formatMoney(value) {
        return '$ ' + Number(value).toLocaleString('es-AR', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    // Se ejecuta al calcular el resumen de ventas y cada linea de pago; toma base, descuento y recargo
    // guardados en el medio de pago y devuelve el monto final redondeado a centavos.
    function paymentTotal(payment) {
        var base = Number(payment.base) || 0;
        var surcharge = Math.max(0, Number(payment.recargo_porcentaje) || 0);
        var discount = Math.max(0, Number(payment.descuento_porcentaje) || 0);
        return Math.round((base - base * discount / 100 + base * surcharge / 100) * 100) / 100;
    }

    // Se usa al mostrar el detalle de pagos offline; interpreta el plan seleccionado y agrega el texto
    // con el porcentaje y la diferencia monetaria correspondiente.
    function rateDescription(payment, total) {
        var surcharge = Math.max(0, Number(payment.recargo_porcentaje) || 0);
        var discount = Math.max(0, Number(payment.descuento_porcentaje) || 0);
        var adjustment = Math.abs(total - (Number(payment.base) || 0));
        if (surcharge > 0) {
            return '+' + surcharge.toLocaleString('es-AR', { maximumFractionDigits: 2 }) +
                '% recargo (+' + formatMoney(adjustment) + ')';
        }
        if (discount > 0) {
            return '-' + discount.toLocaleString('es-AR', { maximumFractionDigits: 2 }) +
                '% descuento (-' + formatMoney(adjustment) + ')';
        }
        return 'Sin recargo ni descuento';
    }

    // Se llama despues de obtener la snapshot en vivo o desde cache; reemplaza productos, formas de pago,
    // estado de caja y vuelve a dibujar el carrito y el catalogo para reflejar esos datos.
    function setSnapshot(snapshot) {
        window.OFFLINE_POS_BOOTSTRAP = snapshot;
        window.OFFLINE_CONFIG.csrf = snapshot.csrf;
        window.PRODUCTOS = snapshot.products;
        window.FORMAS = snapshot.paymentMethods;
        window.CAJA_ABIERTA = Boolean(snapshot.cashRegisterId);
        var cashBadge = document.querySelector('.badge-caja');
        if (cashBadge) {
            cashBadge.className = 'badge-caja ' + (snapshot.cashRegisterId ? 'badge-abierta' : 'badge-cerrada');
            cashBadge.textContent = snapshot.cashRegisterId ? 'Caja abierta' : 'Caja cerrada';
        }
        if (typeof window.renderProductos === 'function') {
            var search = document.getElementById('buscador');
            window.renderProductos(search ? search.value : '');
        }
        if (typeof window.renderCarrito === 'function') window.renderCarrito();
    }

    // Se ejecuta al cargar el POS y al volver la conexion; descarga pos-data.php solo con red, actualiza
    // la snapshot en memoria y IndexedDB, y registra el error si la sesion o el servidor no responden.
    async function refreshLivePosSnapshot() {
        if (!navigator.onLine || !window.OFFLINE_CONFIG.posDataUrl) return;
        try {
            var response = await fetch(window.OFFLINE_CONFIG.posDataUrl, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
                cache: 'no-store'
            });
            if (!response.ok) {
                throw new Error(response.status === 401
                    ? 'La sesión ya no está activa. Volvé a iniciar sesión para actualizar el POS.'
                    : 'El servidor respondió con el estado ' + response.status + '.');
            }
            var snapshot = await response.json();
            setSnapshot(snapshot);
            await manager.cacheData('pos_snapshot', snapshot);
            await manager.cacheData('csrf', snapshot.csrf);
            await manager.cacheData('canSyncSales', true);
            snapshotError = '';
        } catch (error) {
            snapshotError = 'No se pudieron actualizar los datos del POS: ' + error.message;
        }
        await updateQueueStatus();
    }

    // Se llama cuando el Service Worker termino de activarse y la pagina termino de cargar; conserva
    // una copia HTML de la vista de ventas solo si hay conexion y Cache Storage esta disponible.
    async function cacheCurrentPosPage() {
        if (!navigator.onLine || !('caches' in window)) return;
        var url = new URL(window.location.pathname, window.location.origin);
        url.search = '?sec=ventas';
        var response = new Response('<!DOCTYPE html>\n' + document.documentElement.outerHTML, {
            headers: { 'Content-Type': 'text/html; charset=utf-8' }
        });
        var cache = await caches.open(cacheName);
        await cache.put(url.toString(), response);
    }

    // Se ejecuta despues de cargar datos, cambiar la cola o recuperar la pagina; resta las ventas pendientes
    // del stock visible, muestra el resumen de provisionales y renderiza controles de reintento solo para errores.
    async function updateQueueStatus() {
        var sales = await manager.db.pending_sales.toArray();
        var pendingSales = sales.filter(function (sale) { return sale.status === 'pending'; });
        var failedSales = sales.filter(function (sale) { return sale.status === 'failed'; });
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

        var messages = [];
        if (snapshotError) messages.push(snapshotError);
        if (pendingSales.length || failedSales.length) {
            messages.push(pendingSales.length + ' venta(s) provisionales; ' + failedSales.length + ' requieren revisión.');
        }
        showStatus(messages.join(' '));

        var target = document.getElementById('offlineSalesQueue');
        if (!target) return;
        target.replaceChildren();
        var visibleSales = sales.filter(function (sale) { return sale.status !== 'synced'; });
        target.hidden = visibleSales.length === 0;
        visibleSales.forEach(function (entry) {
            var row = document.createElement('article');
            row.className = 'offline-sale-item';
            var details = document.createElement('div');
            var title = document.createElement('strong');
            title.textContent = 'Venta provisional · ' + new Date(entry.createdAt).toLocaleString('es-AR');
            var amount = entry.sale.lines.reduce(function (sum, line) {
                return sum + Number(line.quantity) * Number(line.unitPrice);
            }, 0);
            var payments = Array.isArray(entry.sale.payments) ? entry.sale.payments : [];
            var finalAmount = payments.length
                ? Math.round(payments.reduce(function (sum, payment) {
                    return sum + paymentTotal(payment);
                }, 0) * 100) / 100
                : amount;
            var summary = document.createElement('span');
            summary.textContent = entry.sale.lines.length + ' producto(s) · Subtotal productos: ' +
                formatMoney(amount) + (payments.length
                    ? ' · Total final: ' + formatMoney(finalAmount)
                    : ' · Total estimado: ' + formatMoney(finalAmount) + ' (sin detalle de pagos)');
            details.append(title, summary);
            var state = document.createElement('strong');
            state.className = entry.status === 'failed' ? 'offline-sale-state is-error' : 'offline-sale-state';
            state.textContent = entry.status === 'failed' ? 'Requiere revisión' : 'Pendiente';
            row.append(details, state);
            var lines = document.createElement('ul');
            lines.className = 'offline-sale-lines';
            entry.sale.lines.forEach(function (line) {
                var item = document.createElement('li');
                item.textContent = (line.name || 'Producto #' + line.id) + ' · ' +
                    Number(line.quantity).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
                    ' × ' + Number(line.unitPrice).toLocaleString('es-AR', {
                        style: 'currency',
                        currency: 'ARS'
                    });
                lines.appendChild(item);
            });
            row.appendChild(lines);
            if (payments.length) {
                var paymentList = document.createElement('ul');
                paymentList.className = 'offline-sale-payments';
                payments.forEach(function (payment) {
                    var paymentItem = document.createElement('li');
                    var paymentDetails = document.createElement('span');
                    var installments = Math.max(1, Number(payment.cantidad_cuotas) || 1);
                    var total = paymentTotal(payment);
                    paymentDetails.textContent = (payment.name || 'Medio de pago') + ' · ' +
                        (installments === 1 ? '1 pago' : installments + ' cuotas') + ' · Base: ' +
                        formatMoney(payment.base) + ' · ' + rateDescription(payment, total) +
                        ' · ' + formatMoney(total / installments) + ' por cuota';
                    var paymentFinal = document.createElement('strong');
                    paymentFinal.className = 'offline-sale-payment-final';
                    paymentFinal.textContent = 'Total: ' + formatMoney(total);
                    paymentItem.append(paymentDetails, paymentFinal);
                    paymentList.appendChild(paymentItem);
                });
                row.appendChild(paymentList);
            } else {
                var missingPayments = document.createElement('p');
                missingPayments.className = 'offline-sale-error';
                missingPayments.textContent = 'No hay detalle de pagos para calcular recargos o descuentos.';
                row.appendChild(missingPayments);
            }
            if (entry.lastError) {
                var error = document.createElement('p');
                error.className = 'offline-sale-error';
                error.textContent = entry.lastError;
                row.appendChild(error);
            }
            if (entry.status === 'failed') {
                var retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'btn-mini';
                retry.textContent = 'Reintentar sincronización';
                retry.disabled = !navigator.onLine;
                retry.addEventListener('click', async function () {
                    retry.disabled = true;
                    try {
                        await manager.retrySale(entry.id);
                    } catch (error) {
                        showStatus('No se pudo reintentar la venta: ' + error.message);
                        retry.disabled = !navigator.onLine;
                    }
                });
                row.appendChild(retry);
            }
            target.appendChild(row);
        });
    }

    // Crea el gestor offline y prepara la pantalla usando datos locales o del servidor.
    try {
        manager = new window.OfflineManager();
        window.offlineSalesManager = manager;
        // Cuando IndexedDB esté lista, carga la snapshot adecuada y actualiza el POS y la cola.
        manager.dbReady.then(async function () {
            var bootstrap = window.OFFLINE_POS_BOOTSTRAP;
            var cached = await manager.getCachedData('pos_snapshot');
            if (!navigator.onLine && !cached) {
                throw new Error('Este dispositivo todavía no guardó el catálogo. Conectate para completar la preparación antes de vender sin conexión.');
            }
            var bootstrapTime = bootstrap ? Date.parse(bootstrap.fetchedAt) || 0 : 0;
            var cachedTime = cached ? Date.parse(cached.fetchedAt) || 0 : 0;
            var snapshot = !navigator.onLine && cached
                ? cached
                : (cached && cachedTime >= bootstrapTime ? cached : bootstrap);
            if (!snapshot) throw new Error('No hay datos del POS guardados. Conectate para prepararlo antes de trabajar sin conexión.');
            setSnapshot(snapshot);
            if (snapshot === bootstrap && navigator.onLine) {
                await manager.cacheData('pos_snapshot', snapshot);
                await manager.cacheData('csrf', snapshot.csrf);
            }
            await manager.cacheData('canSyncSales', true);
            manager.updateConnection();
            await updateQueueStatus();
            if (navigator.onLine) await refreshLivePosSnapshot();
            manager.syncPending().catch(manager.reportError.bind(manager));
        // Informa errores de preparación y evita confirmar ventas offline sin datos guardados.
        }).catch(function (error) {
            manager.setPreparationStatus('No se pudieron guardar los datos para trabajar sin conexión: ' + error.message, true);
            manager.reportError(error);
            if (!navigator.onLine) {
                var confirmButton = document.getElementById('btnConfirmar');
                if (confirmButton) confirmButton.disabled = true;
            }
        });

        // Cuando el Service Worker esté listo, guarda la página actual para uso sin conexión.
        manager.serviceWorkerReady.then(async function () {
            if (document.readyState === 'loading') {
                await new Promise(function (resolve) {
                    document.addEventListener('DOMContentLoaded', resolve, { once: true });
                });
            }
            await cacheCurrentPosPage();
            manager.setPreparationStatus('POS y datos guardados automáticamente para trabajar sin conexión.');
        // Comunica si no se pudo guardar la pantalla del POS en la caché.
        }).catch(function (error) {
            manager.setPreparationStatus('No se pudo guardar la pantalla del POS para uso sin conexión: ' + error.message, true);
        });

        // Refresca la lista de ventas cuando el gestor notifica cambios en las colas offline.
        window.addEventListener('offline-queue-changed', function () {
            window.clearTimeout(statusTimer);
            statusTimer = window.setTimeout(function () {
                updateQueueStatus().catch(manager.reportError.bind(manager));
            }, 100);
        });
        // Al recuperar internet, actualiza el estado de conexión y los datos del POS.
        window.addEventListener('online', function () {
            manager.updateConnection();
            refreshLivePosSnapshot().catch(manager.reportError.bind(manager));
        });
        // Actualiza el indicador de conectividad cuando se pierde la conexión.
        window.addEventListener('offline', function () {
            manager.updateConnection();
        });
        // Avisa que las ventas solo se sincronizarán mientras el POS esté abierto.
        window.addEventListener('offline-background-sync-unavailable', function () {
            showStatus('Este navegador no admite sincronización en segundo plano. Las ventas se enviarán al recuperar internet mientras el POS esté abierto.');
        });
    } catch (error) {
        var target = document.getElementById('offlinePreparationStatus');
        if (target) {
            target.textContent = error.message || 'No se pudo iniciar el almacenamiento sin conexión.';
            target.classList.add('is-error');
        }
    }
})();
