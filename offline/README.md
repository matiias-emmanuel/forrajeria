# Módulo Offline-First

El módulo guarda operaciones en IndexedDB (`OfflineDB`) mediante Dexie.js. La interfaz puede consultarse con la sesión de ADMIN o LOCAL; la escritura sincronizada está limitada actualmente al catálogo de productos y al rol ADMIN. Ventas, stock y traslados no se procesan como CRUD genérico: requieren validaciones de caja, stock, sucursal y pagos del POS.

## Instalación

1. Ejecutá `MIGRACION_3FN.sql` sobre una copia de la base legacy y verificá la fase de datos antes de retirar columnas antiguas. Luego ejecutá `offline/schema.sql` sobre la base configurada en `config/database.php`. El segundo script crea `sync_log` y `sync_versions`, además de los triggers de sincronización de productos.
2. Iniciá sesión y abrí `offline/controlador_offline.php`.
3. Abrí el módulo una primera vez con conexión para descargar Dexie.js 4.0.8 y registrar el Service Worker. El shell offline se sirve después desde `offline/offline.html`; se requiere HTTPS, salvo en `localhost`.
4. Background Sync depende del navegador. Si no está disponible, la cola se procesa al volver a abrir el módulo o cuando se dispara el evento `online`.

No se ejecuta DDL desde `db_connect()`: el usuario de producción no necesita permisos para modificar el esquema en cada petición.

## Integración en un módulo

Incluí Dexie y el manager en una pantalla autenticada que exponga el token CSRF y la ruta correcta del endpoint. Desde `admin/` configurá también `serviceWorkerUrl: '../offline/js/sync-service.js'` y `serviceWorkerScope: '../offline/'`. Las operaciones deben encolarse explícitamente; el Service Worker cachea assets y activa Background Sync, pero no intercepta POST arbitrarios para evitar que una petición de venta, stock o pago se reproduzca fuera de sus validaciones:

```html
<script>
window.OFFLINE_CONFIG = {
    syncUrl: '../offline/acciones/sync.php',
    queueUrl: '../offline/acciones/queue.php',
    serviceWorkerUrl: '../offline/js/sync-service.js',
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

El endpoint solo admite ahora `productos`, y valida campos, permisos, CSRF, tamaño del lote (50), tamaño del cuerpo y límite de 30 lotes por minuto y sesión. Las operaciones offline indican a los triggers que no dupliquen la versión, pues el endpoint registra la marca del cliente al confirmar la transacción. Para habilitar otra entidad, agregá un manejador explícito, sus reglas de autorización y transacción en `acciones/sync.php`; nunca uses el nombre de tabla recibido para construir SQL.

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