# Módulo Offline-First

El módulo guarda operaciones en IndexedDB (`OfflineDB`) mediante Dexie.js. La interfaz puede consultarse con la sesión de ADMIN o LOCAL; la escritura sincronizada está limitada actualmente al catálogo de productos y al rol ADMIN. Ventas, stock y traslados no se procesan como CRUD genérico: requieren validaciones de caja, stock, sucursal y pagos del POS.

## Instalación

1. Ejecutá `MIGRACION_3FN.sql` sobre una copia de la base legacy y verificá la fase de datos antes de retirar columnas antiguas. Luego ejecutá `offline/schema.sql` sobre la base configurada en `config/database.php`. El segundo script crea `sync_log` y `sync_versions`, además de los triggers de sincronización de productos.
2. Iniciá sesión. El POS online existente mantiene su flujo habitual. Para preparar ventas offline, abrí `local/controlador_local.php?sec=ventas` con conexión y usá «Preparar / abrir POS offline» una vez en cada dispositivo.
3. La primera visita con conexión descarga Dexie.js 4.0.8, guarda el catálogo, los medios de pago y la caja abierta, y registra el Service Worker. El POS offline se abre desde `offline/pos.html`; se requiere HTTPS, salvo en `localhost`.
4. Background Sync depende del navegador. Si no está disponible, las ventas se sincronizan al abrir el POS offline o cuando se recupera la conexión mientras el POS sigue abierto.

No se ejecuta DDL desde `db_connect()`: el usuario de producción no necesita permisos para modificar el esquema en cada petición.

## Integración en un módulo

Incluí Dexie y el manager en una pantalla autenticada que exponga el token CSRF y la ruta correcta del endpoint. Desde `admin/` configurá también `serviceWorkerUrl: '../offline/sync-service.js'` y `serviceWorkerScope: '../offline/'`. Las operaciones deben encolarse explícitamente; el Service Worker cachea assets y activa Background Sync, pero no intercepta POST arbitrarios para evitar que una petición de venta, stock o pago se reproduzca fuera de sus validaciones:

```html
<script>
window.OFFLINE_CONFIG = {
    syncUrl: '../offline/acciones/sync.php',
    queueUrl: '../offline/acciones/queue.php',
    serviceWorkerUrl: '../offline/sync-service.js',
    serviceWorkerScope: '../offline/',
    csrf: 'TOKEN_CSRF_DE_LA_SESION',
    canSync: true
};
</script>
<script src="https://cdn.jsdelivr.net/npm/dexie@4.0.8/dist/dexie.min.js"></script>
<script src="../offline/js/offline-manager.js"></script>
<script>
(async function () {
    const offlineManager = new OfflineManager();
    await offlineManager.queueOperation('INSERT', 'productos', {
        nombre: 'Producto de prueba', codigo_barra: 'DEMO-001', id_unidad: 1,
        precio_costo: 10, precio_venta: 15, stock_minimo: 5
    });
})();
</script>
```

Antes de usarlo desde `admin` u otra pantalla, configurá `window.OFFLINE_CONFIG` con `syncUrl`, `csrf` y `canSync`, como hace `pantallas/dashboard.php`. Para UPDATE/DELETE de productos incluí `id_producto`; el DELETE es lógico (`activo=0`). No encoles contraseñas, datos de pago ni información sensible: IndexedDB es accesible a cualquier script del mismo origen.

El endpoint genérico solo admite `productos` y valida campos, permisos, CSRF, tamaño del lote (50), tamaño del cuerpo y límite de 30 lotes por minuto y sesión. Las ventas usan el endpoint específico `acciones/sync-sales.php`: cada venta se guarda localmente con UUID, se sincroniza como una transacción que registra venta, pagos, detalle y movimientos de stock, y es idempotente. El endpoint comprueba que la caja original siga abierta y que precios, medios de pago y stock coincidan con el servidor. Si detecta una diferencia, conserva la venta en el dispositivo como «Requiere revisión»; no la descarta ni permite que el stock del servidor quede negativo.

Las ventas guardadas localmente son provisionales hasta que el servidor las confirme. Si hay ventas pendientes o con conflicto, no borres los datos del navegador ni elimines la operación: un responsable debe revisar el motivo y decidir cómo conciliarla. «Reintentar» vuelve a ejecutar las validaciones; no reasigna la venta a otra caja ni modifica stock o precios. Una sesión expirada requiere volver a iniciar sesión con conexión antes de reintentar.

## Contrato de cola

Cada fila contiene `uuid`, `type` (`INSERT`/`UPDATE`/`DELETE`), `table`, `data`, `timestamp`, `createdAt`, `status` (`pending`/`synced`/`failed`) y `attempts`. Las operaciones se envían FIFO por lotes; UUID únicos evitan aplicar dos veces la misma operación. El servidor compara `timestamp` con `sync_versions.modified_at` para aplicar Last Write Wins. Un conflicto queda marcado como fallido no reintentable para que se resuelva explícitamente. Se conservan hasta 100 operaciones sincronizadas localmente.

Para conservar datos del servidor destinados a lectura offline: `await offlineManager.cacheData('productos', productos)` y, sin red, recuperarlos con `await offlineManager.getCachedData('productos')`.

`includes/helpers.php` ofrece `logSyncOperation()` y `run()`; `config/database.php` ofrece `db_try_connect()` para endpoints que responden con error JSON si MySQL no está disponible. El estado de conectividad del navegador se obtiene con `navigator.onLine` y los eventos `online`/`offline`.

## Flujo de sincronización

```mermaid
flowchart TD
    A[Acción local] --> B{Navegador online?}
    B -- No --> C[Guardar en IndexedDB]
    C --> D[Registrar Background Sync si existe]
    B -- Sí --> E[Enviar lote FIFO con CSRF]
    D --> E
    E --> F{Sesión, CSRF y entidad válidos?}
    F -- No --> G[Conservar / marcar error]
    F -- Sí --> H[Transacción MySQL + validar UUID]
    H --> I{Timestamp vigente?}
    I -- No --> J[Registrar conflicto]
    I -- Sí --> K[Aplicar cambio + guardar versión y log]
    K --> L[Eliminar de IndexedDB]
    J --> M[Revisión manual]
    G --> N[Reintentar hasta 3 veces]
```