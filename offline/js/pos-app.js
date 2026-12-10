(function () {
    'use strict';

    var config = window.OFFLINE_CONFIG;
    var manager;
    var snapshot;
    var cart = [];
    var payments = [];
    var refreshing = false;

    function byId(id) {
        return document.getElementById(id);
    }

    function money(value) {
        return '$ ' + Number(value).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function quantity(value) {
        return Number(value).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function notify(message, error) {
        var target = byId('posMessage');
        target.textContent = message;
        target.className = 'pos-message' + (error ? ' is-error' : '');
        target.hidden = false;
    }

    function reportError(error) {
        var target = byId('moduleError');
        target.textContent = error && error.message ? error.message : 'No se pudo iniciar el punto de venta offline.';
        target.hidden = false;
    }

    function updateConnection(syncing) {
        var badge = byId('connectionBadge');
        var label = byId('connectionText');
        var state = syncing ? 'syncing' : (navigator.onLine ? 'online' : 'offline');
        badge.className = 'connection-badge is-' + state;
        label.textContent = state === 'syncing' ? 'Sincronizando' : (state === 'online' ? 'Con conexión' : 'Sin conexión');
        byId('offlineNotice').hidden = state !== 'offline';
    }

    function decimalUnit(product) {
        return ['KG', 'G', 'LT'].indexOf(product.unidad_medida) !== -1;
    }

    async function unsettledQuantities() {
        var queued = await manager.db.pending_sales.toArray();
        var reservations = {};
        queued.filter(function (entry) { return entry.status !== 'synced'; }).forEach(function (entry) {
            entry.sale.lines.forEach(function (line) {
                reservations[line.id] = (reservations[line.id] || 0) + Number(line.quantity);
            });
        });
        return reservations;
    }

    async function renderProducts(filter) {
        if (!snapshot) return;
        var reservations = await unsettledQuantities();
        var normalized = String(filter || '').trim().toLocaleLowerCase('es-AR');
        var products = snapshot.products.filter(function (product) {
            return String(product.nombre).toLocaleLowerCase('es-AR').indexOf(normalized) !== -1 ||
                String(product.codigo || '').toLocaleLowerCase('es-AR').indexOf(normalized) !== -1;
        });
        var list = byId('productList');
        list.replaceChildren();
        if (!products.length) {
            var empty = document.createElement('p');
            empty.className = 'empty-state';
            empty.textContent = 'No hay productos para mostrar.';
            list.appendChild(empty);
            return;
        }
        products.forEach(function (product) {
            var available = Math.max(0, Number(product.stock) - (reservations[product.id_producto] || 0));
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'pos-product';
            button.disabled = available <= 0 || !snapshot.cashRegisterId;
            button.dataset.productId = product.id_producto;
            var name = document.createElement('strong');
            name.textContent = product.nombre;
            var details = document.createElement('span');
            details.textContent = (product.codigo || 'Sin código') + ' · ' + product.unidad_medida;
            var price = document.createElement('span');
            price.className = 'pos-product-price';
            price.textContent = money(product.precio_venta);
            var stock = document.createElement('span');
            stock.className = 'pos-product-stock';
            stock.textContent = 'Disponible offline: ' + quantity(available);
            button.append(name, details, price, stock);
            list.appendChild(button);
        });
    }

    function getProduct(id) {
        return snapshot.products.find(function (product) { return Number(product.id_producto) === Number(id); });
    }

    function subtotal() {
        return cart.reduce(function (sum, line) {
            var product = getProduct(line.id);
            return sum + line.quantity * Number(product.precio_venta);
        }, 0);
    }

    function totalPaymentsBase() {
        return payments.reduce(function (sum, payment) { return sum + payment.base; }, 0);
    }

    function plansFor(method) {
        if (Array.isArray(method.planes)) return method.planes;
        return [{ cantidad_cuotas: 1, recargo: Number(method.comision_añadida) || 0, descuento: Number(method.descuento) || 0 }]
            .concat((method.cuotas || []).map(function (count) {
                return {
                    cantidad_cuotas: Number(count),
                    recargo: Number(method.comision_añadida) || 0,
                    descuento: Number(method.descuento) || 0
                };
            }));
    }

    function rateFor(method, count) {
        return plansFor(method).find(function (plan) {
            return Number(plan.cantidad_cuotas) === Number(count);
        }) || { recargo: 0, descuento: 0 };
    }

    function rateLabel(rate) {
        var surcharge = Number(rate.recargo) || 0;
        var discount = Number(rate.descuento) || 0;
        var format = function (value) {
            return Number(value).toLocaleString('es-AR', { maximumFractionDigits: 2 });
        };
        if (surcharge > 0) return '+' + format(surcharge) + '% recargo';
        if (discount > 0) return '-' + format(discount) + '% descuento';
        return '0%';
    }

    function installmentLabel(count) {
        return Number(count) === 1 ? '1 pago' : Number(count) + ' cuotas';
    }

    function totals() {
        var sub = subtotal();
        var discount = 0;
        var commission = 0;
        payments.forEach(function (payment) {
            var method = snapshot.paymentMethods.find(function (item) {
                return Number(item.id_forma_pago) === Number(payment.id);
            });
            var rate = rateFor(method, payment.cantidad_cuotas);
            discount += payment.base * Number(rate.descuento) / 100;
            commission += payment.base * Number(rate.recargo) / 100;
        });
        return {
            subtotal: sub,
            discount: discount,
            commission: commission,
            total: sub - discount + commission,
            remaining: sub - totalPaymentsBase()
        };
    }

    function renderCart() {
        var list = byId('cartList');
        list.replaceChildren();
        if (!cart.length) {
            var empty = document.createElement('p');
            empty.className = 'empty-state';
            empty.textContent = 'Carrito vacío.';
            list.appendChild(empty);
        }
        cart.forEach(function (line) {
            var product = getProduct(line.id);
            var row = document.createElement('div');
            row.className = 'pos-cart-row';
            var name = document.createElement('strong');
            name.textContent = product.nombre;
            var input = document.createElement('input');
            input.type = 'number';
            input.min = decimalUnit(product) ? '0.01' : '1';
            input.step = decimalUnit(product) ? '0.01' : '1';
            input.value = Number(line.quantity).toFixed(2);
            input.setAttribute('aria-label', 'Cantidad de ' + product.nombre);
            input.addEventListener('change', function () { changeQuantity(line.id, input.value); });
            var price = document.createElement('span');
            price.textContent = money(line.quantity * Number(product.precio_venta));
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'pos-remove';
            remove.textContent = 'Quitar';
            remove.addEventListener('click', function () {
                cart = cart.filter(function (entry) { return entry.id !== line.id; });
                renderCart();
            });
            row.append(name, input, price, remove);
            list.appendChild(row);
        });
        renderPaymentChoices();
        renderPaymentList();
        renderTotals();
    }

    async function changeQuantity(id, value) {
        var product = getProduct(id);
        var amount = Number(value);
        if (!Number.isFinite(amount) || amount <= 0) amount = 1;
        if (!decimalUnit(product)) amount = Math.floor(amount);
        var reservations = await unsettledQuantities();
        var otherCart = cart.filter(function (line) { return line.id !== id; })
            .reduce(function (sum, line) { return sum + (line.id === id ? line.quantity : 0); }, 0);
        var available = Number(product.stock) - (reservations[id] || 0) - otherCart;
        amount = Math.min(Math.round(amount * 100) / 100, available);
        var line = cart.find(function (entry) { return entry.id === id; });
        if (line) line.quantity = amount;
        if (amount <= 0) cart = cart.filter(function (entry) { return entry.id !== id; });
        renderCart();
    }

    function renderPaymentChoices() {
        var target = byId('paymentButtons');
        target.replaceChildren();
        snapshot.paymentMethods.forEach(function (method) {
            var choice = document.createElement('div');
            choice.className = 'pos-payment-choice';
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'pos-payment-button';
            button.disabled = !cart.length || payments.some(function (item) {
                return Number(item.id) === Number(method.id_forma_pago);
            }) || totals().remaining <= 0.009;
            var name = document.createElement('strong');
            name.textContent = method.nombre;
            var planSummary = document.createElement('small');
            planSummary.textContent = 'Planes: ' +
                plansFor(method).map(function (plan) { return Number(plan.cantidad_cuotas); }).join(', ');
            button.append(name, planSummary);
            button.addEventListener('click', function () {
                payments.push({
                    id: Number(method.id_forma_pago),
                    base: Math.round(totals().remaining * 100) / 100,
                    cantidad_cuotas: 1
                });
                renderCart();
            });
            var rates = document.createElement('details');
            rates.className = 'pos-payment-rates';
            var summary = document.createElement('summary');
            summary.textContent = 'Ver tasas por cuotas';
            var rateList = document.createElement('div');
            rateList.className = 'pos-payment-rates-list';
            plansFor(method).forEach(function (plan) {
                var rateItem = document.createElement('span');
                rateItem.textContent = installmentLabel(plan.cantidad_cuotas) + ': ' + rateLabel(plan);
                rateList.appendChild(rateItem);
            });
            rates.append(summary, rateList);
            choice.append(button, rates);
            target.appendChild(choice);
        });
    }

    function renderPaymentList() {
        var target = byId('paymentList');
        target.replaceChildren();
        payments.forEach(function (payment) {
            var method = snapshot.paymentMethods.find(function (item) {
                return Number(item.id_forma_pago) === Number(payment.id);
            });
            var row = document.createElement('div');
            row.className = 'pos-payment-row';
            var name = document.createElement('strong');
            name.textContent = method.nombre;
            var plans = plansFor(method);
            var configured = plans.some(function (plan) {
                return Number(plan.cantidad_cuotas) === Number(payment.cantidad_cuotas);
            });
            var installments = document.createElement('select');
            installments.setAttribute('aria-label', 'Cuotas para ' + method.nombre);
            plans.forEach(function (plan) {
                var count = Number(plan.cantidad_cuotas);
                var option = document.createElement('option');
                option.value = count;
                option.textContent = count + (count === 1 ? ' pago' : ' cuotas');
                option.selected = configured && Number(payment.cantidad_cuotas) === count;
                installments.appendChild(option);
            });
            var otherOption = document.createElement('option');
            otherOption.value = 'other';
            otherOption.textContent = 'Otra cantidad…';
            otherOption.selected = !configured;
            installments.appendChild(otherOption);
            var installmentControls = document.createElement('div');
            installmentControls.className = 'pos-installment-controls';
            installmentControls.appendChild(installments);
            installments.addEventListener('change', function () {
                if (installments.value === 'other') {
                    var configuredCounts = plans.map(function (plan) { return Number(plan.cantidad_cuotas); });
                    var customCount = 2;
                    while (customCount <= 24 && configuredCounts.indexOf(customCount) !== -1) customCount++;
                    if (customCount > 24) {
                        notify('No hay otra cantidad disponible: el máximo es 24 cuotas.', true);
                        renderCart();
                        return;
                    }
                    payment.cantidad_cuotas = customCount;
                } else {
                    payment.cantidad_cuotas = Number(installments.value);
                }
                renderCart();
            });
            var customInstallments = null;
            var unconfiguredNotice = null;
            if (!configured) {
                customInstallments = document.createElement('input');
                customInstallments.type = 'number';
                customInstallments.min = '1';
                customInstallments.max = '24';
                customInstallments.step = '1';
                customInstallments.value = payment.cantidad_cuotas;
                customInstallments.setAttribute('aria-label', 'Cantidad de cuotas personalizada');
                customInstallments.addEventListener('change', function () {
                    var count = Number(customInstallments.value);
                    if (!Number.isInteger(count) || count < 1 || count > 24) {
                        notify('Ingresá una cantidad entera entre 1 y 24 cuotas.', true);
                        renderCart();
                        return;
                    }
                    payment.cantidad_cuotas = count;
                    renderCart();
                });
                unconfiguredNotice = document.createElement('small');
                unconfiguredNotice.className = 'pago-nota-cuotas';
                unconfiguredNotice.textContent = 'Sin tasa configurada: se aplicará 0%. Confirmá el total con el cliente.';
                installmentControls.append(customInstallments, unconfiguredNotice);
            }
            var rate = rateFor(method, payment.cantidad_cuotas);
            var paymentFinal = Math.round((payment.base - payment.base * Number(rate.descuento) / 100
                + payment.base * Number(rate.recargo) / 100) * 100) / 100;
            var installmentSummary = document.createElement('small');
            installmentSummary.className = 'pos-installment-summary';
            installmentSummary.textContent = rateLabel(rate) + ' aplicado · Total ' + money(paymentFinal) + ' · ' +
                money(paymentFinal / Number(payment.cantidad_cuotas)) + ' por cuota';
            installmentControls.appendChild(installmentSummary);
            var amount = document.createElement('input');
            amount.type = 'number';
            amount.min = '0.01';
            amount.step = '0.01';
            amount.value = payment.base.toFixed(2);
            amount.setAttribute('aria-label', 'Monto base de ' + method.nombre);
            amount.addEventListener('change', function () {
                var otherPayments = totalPaymentsBase() - payment.base;
                var max = Math.max(0, subtotal() - otherPayments);
                var next = Number(amount.value);
                payment.base = Math.round(Math.max(0, Math.min(Number.isFinite(next) ? next : 0, max)) * 100) / 100;
                renderCart();
            });
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'pos-remove';
            remove.textContent = 'Quitar';
            remove.addEventListener('click', function () {
                payments = payments.filter(function (entry) { return entry !== payment; });
                renderCart();
            });
            row.append(name, installmentControls, amount, remove);
            target.appendChild(row);
        });
    }

    function renderTotals() {
        var value = totals();
        byId('subtotalAmount').textContent = money(value.subtotal);
        byId('discountRow').hidden = value.discount <= 0;
        byId('discountAmount').textContent = '- ' + money(value.discount);
        byId('commissionRow').hidden = value.commission <= 0;
        byId('commissionAmount').textContent = '+ ' + money(value.commission);
        byId('remainingAmount').textContent = money(Math.max(0, value.remaining));
        byId('totalAmount').textContent = money(value.total);
        byId('confirmSale').disabled = !snapshot.cashRegisterId ||
            !cart.length || !payments.length || value.remaining > 0.009;
    }

    async function addProduct(id) {
        var product = getProduct(id);
        if (!product || !snapshot.cashRegisterId) {
            notify('No hay una caja abierta guardada para esta sucursal.', true);
            return;
        }
        var reservations = await unsettledQuantities();
        var existing = cart.find(function (line) { return Number(line.id) === Number(id); });
        var next = (existing ? existing.quantity : 0) + 1;
        var available = Number(product.stock) - (reservations[id] || 0);
        if (next > available) {
            notify('Stock offline insuficiente para agregar ' + product.nombre + '.', true);
            return;
        }
        if (existing) existing.quantity = next;
        else cart.push({ id: Number(id), quantity: 1 });
        renderCart();
    }

    async function refreshSnapshot() {
        if (!navigator.onLine || refreshing) return false;
        refreshing = true;
        try {
            var response = await fetch(config.posDataUrl, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
                cache: 'no-store'
            });
            if (!response.ok) {
                if (snapshot) notify('No se pudo validar la sesión online. Se conserva la última copia; las ventas seguirán provisionales.', true);
                return false;
            }
            var data = await response.json();
            snapshot = data;
            config.csrf = data.csrf;
            await manager.cacheData('pos_snapshot', data);
            await manager.cacheData('csrf', data.csrf);
            await manager.cacheData('canSyncSales', true);
            byId('posContext').textContent = data.branchName + ' · ' + data.userName +
                (data.cashRegisterId ? ' · Caja #' + data.cashRegisterId : ' · Sin caja abierta');
            await renderProducts(byId('productSearch').value);
            renderCart();
            await renderSalesQueue();
            return true;
        } catch (error) {
            if (snapshot) notify('No se pudo actualizar el catálogo. Se conserva la última copia offline.', true);
            return false;
        } finally {
            refreshing = false;
        }
    }

    async function renderSalesQueue() {
        var sales = await manager.db.pending_sales.orderBy('createdAt').reverse().toArray();
        var target = byId('salesQueue');
        target.replaceChildren();
        var visible = sales.filter(function (sale) { return sale.status !== 'synced'; });
        if (!visible.length) {
            var empty = document.createElement('p');
            empty.className = 'empty-state';
            empty.textContent = 'No hay ventas pendientes de sincronización.';
            target.appendChild(empty);
            return;
        }
        visible.forEach(function (entry) {
            var row = document.createElement('article');
            row.className = 'sales-queue-item';
            var details = document.createElement('div');
            var title = document.createElement('strong');
            title.textContent = 'Venta provisional · ' + new Date(entry.createdAt).toLocaleString('es-AR');
            var meta = document.createElement('span');
            var amount = entry.sale.lines.reduce(function (sum, line) {
                return sum + Number(line.quantity) * Number(line.unitPrice);
            }, 0);
            meta.textContent = entry.sale.lines.length + ' producto(s) · Subtotal ' + money(amount);
            details.append(title, meta);
            var status = document.createElement('span');
            status.className = entry.status === 'failed' ? 'sales-status is-failed' : 'sales-status';
            status.textContent = entry.status === 'failed' ? 'Requiere revisión' : 'Pendiente';
            row.append(details, status);
            if (entry.lastError) {
                var error = document.createElement('p');
                error.className = 'sales-error';
                error.textContent = entry.lastError;
                row.appendChild(error);
            }
            var saleDetails = document.createElement('ul');
            saleDetails.className = 'sales-line-details';
            entry.sale.lines.forEach(function (line) {
                var detail = document.createElement('li');
                detail.textContent = (line.name || 'Producto #' + line.id) + ' · ' +
                    quantity(line.quantity) + ' × ' + money(line.unitPrice);
                saleDetails.appendChild(detail);
            });
            row.appendChild(saleDetails);
            if (entry.status === 'failed') {
                var retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'pos-retry';
                retry.textContent = 'Reintentar sincronización';
                retry.disabled = !navigator.onLine;
                retry.addEventListener('click', async function () {
                    await manager.retrySale(entry.id);
                    await renderSalesQueue();
                });
                row.appendChild(retry);
            }
            target.appendChild(row);
        });
    }

    async function recordSale() {
        var value = totals();
        if (!snapshot.cashRegisterId) {
            notify('No hay una caja abierta guardada. Conectate y abrí una caja para vender.', true);
            return;
        }
        if (!cart.length || !payments.length || value.remaining > 0.009) {
            notify('Completá los productos y los medios de pago antes de registrar.', true);
            return;
        }
        var sale = {
            branchId: Number(snapshot.branchId),
            cashRegisterId: Number(snapshot.cashRegisterId),
            lines: cart.map(function (line) {
                var product = getProduct(line.id);
                return {
                    id: Number(product.id_producto),
                    name: product.nombre,
                    unit: product.unidad_medida,
                    quantity: Number(line.quantity),
                    unitPrice: Number(product.precio_venta)
                };
            }),
            payments: payments.map(function (payment) {
                var method = snapshot.paymentMethods.find(function (item) {
                    return Number(item.id_forma_pago) === Number(payment.id);
                });
                return {
                    id: Number(payment.id),
                    name: method.nombre,
                    base: Number(payment.base),
                    cantidad_cuotas: Number(payment.cantidad_cuotas),
                    recargo_porcentaje: Number(rateFor(method, payment.cantidad_cuotas).recargo),
                    descuento_porcentaje: Number(rateFor(method, payment.cantidad_cuotas).descuento)
                };
            })
        };
        byId('confirmSale').disabled = true;
        try {
            await manager.queueSale(sale);
            cart = [];
            payments = [];
            renderCart();
            await renderProducts(byId('productSearch').value);
            await renderSalesQueue();
            notify('Venta guardada como provisional. Se sincronizará cuando haya conexión.');
        } catch (error) {
            byId('confirmSale').disabled = false;
            notify(error.message || 'No se pudo guardar la venta en este dispositivo.', true);
        }
    }

    async function start() {
        try {
            manager = new window.OfflineManager();
            await manager.dbReady;
            await manager.cacheData('canSyncSales', true);
            var storedSnapshot = await manager.getCachedData('pos_snapshot');
            if (storedSnapshot) {
                snapshot = storedSnapshot;
                byId('posContext').textContent = snapshot.branchName + ' · ' + snapshot.userName +
                    (snapshot.cashRegisterId ? ' · Caja #' + snapshot.cashRegisterId : ' · Sin caja abierta') +
                    ' · Datos del ' + new Date(snapshot.fetchedAt).toLocaleString('es-AR');
            }
            if (navigator.onLine) await refreshSnapshot();
            if (!snapshot) throw new Error('No hay datos del POS guardados. Conectate e ingresá primero al módulo de ventas.');
            await renderProducts('');
            renderCart();
            await renderSalesQueue();
            if (navigator.onLine) {
                await manager.syncPending();
                await refreshSnapshot();
                await renderSalesQueue();
            }
            byId('productSearch').addEventListener('input', function (event) { renderProducts(event.target.value); });
            byId('productList').addEventListener('click', function (event) {
                var button = event.target.closest('[data-product-id]');
                if (button) addProduct(Number(button.dataset.productId));
            });
            byId('confirmSale').addEventListener('click', recordSale);
            byId('syncSales').addEventListener('click', async function () {
                if (navigator.onLine) await manager.syncPending();
                await renderSalesQueue();
                if (navigator.onLine) await refreshSnapshot();
            });
            window.addEventListener('offline-queue-changed', function () {
                renderSalesQueue();
                renderProducts(byId('productSearch').value);
            });
            window.addEventListener('offline-background-sync-unavailable', function () {
                notify('Este navegador no permite sincronizar en segundo plano. Dejá el POS abierto o volvé a abrirlo cuando regrese internet.');
            });
            window.addEventListener('online', async function () {
                updateConnection();
                await refreshSnapshot();
                await manager.syncPending();
                await refreshSnapshot();
                await renderSalesQueue();
            });
            window.addEventListener('offline', function () { updateConnection(); });
            updateConnection();
        } catch (error) {
            reportError(error);
        }
    }

    document.addEventListener('DOMContentLoaded', start);
})();
