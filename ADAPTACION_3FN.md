# Adaptación de Forrajería a 3FN

## 1. Resumen ejecutivo

El proyecto queda adaptado al esquema normalizado de `forrajeria_3.sql`: unidades y estados se leen mediante sus tablas lookup; ventas usan `fecha_hora`; pagos se guardan por `id_forma_pago`; y los cierres/traslados usan `id_estado`. Las ventas, ajustes y traslados registran movimientos firmados en `movimientos_stock`; PHP ya no modifica `stock`, que queda a cargo de los triggers. Las alertas de stock bajo pueden generar una solicitud persistente de traslado; el local con excedente la ve en Movimientos internos y puede aceptarla para crear el traslado. También se adecuaron el login, la sincronización offline y los reportes al esquema destino.

El script [MIGRACION_3FN.sql](./MIGRACION_3FN.sql) coincide con las columnas legacy y normalizadas observadas en la base configurada localmente. Su bloque transaccional revierte los cambios de datos ante error y reconcilia el saldo actual con el ledger. Los DDL de MariaDB confirman implícitamente, por lo que la migración requiere backup y ventana de mantenimiento; el script conserva los campos legacy hasta concluir la fase transaccional.

## 2. Antes vs. después

| Antes | Después | Motivo técnico |
|---|---|---|
| `productos.unidad_medida` y valores fijos en `<select>` | `productos.id_unidad` con `JOIN unidades_medida`; opciones cargadas desde lookup | Evitar ENUM duplicado y permitir administrar el catálogo normalizado. |
| `ventas.fecha` + `ventas.hora` y estado `CONFIRMADA` | `ventas.fecha_hora`; las ventas registradas representan transacciones confirmadas | Coincidir con el esquema destino y filtrar por intervalos DATETIME. |
| Montos de pago en columnas de ventas y nombres en `venta_pagos` | `venta_pagos(id_venta,id_forma_pago,monto)` | El importe queda relacionado a la forma de pago mediante FK. |
| `UPDATE stock` desde venta, traslado y ajuste | `INSERT movimientos_stock` con cantidad firmada; triggers actualizan `stock` | Mantener el ledger como origen de cambios y evitar doble actualización. |
| Valores de estado ENUM | JOIN a `estados_cierre` / `estados_traslado` y columnas FK `id_estado` | Normalizar estados y conservar relaciones referenciales. |
| Log de ajustes separado y desconectado del stock | Ajustes históricos/actuales como movimientos tipo 5/7/8/9 | Mantener auditoría y saldo en el mismo ledger. |

Ejemplo representativo:

```php
// Antes
run($conn, 'UPDATE stock SET cantidad = cantidad - ? WHERE id_sucursal=? AND id_producto=?', ...);

// Después
run($conn, 'INSERT INTO movimientos_stock
    (id_sucursal,id_producto,id_tipo_movimiento,id_usuario,cantidad,observacion)
    VALUES (?,?,?,?,?,?)', ...); // el trigger actualiza stock
```

```sql
-- Antes
WHERE estado='EN_TRANSITO'

-- Después
JOIN estados_traslado et ON et.id_estado=t.id_estado
WHERE et.nombre='EN_TRANSITO'
```

## 3. Archivos modificados

Los archivos del proyecto se entregan completos en el workspace. En la tabla, “Antes → después” resume el cambio funcional; las líneas indican las zonas principales tocadas.

| Archivo | Tipo de cambio / razón técnica | Antes → después | Líneas afectadas | Cómo probarlo |
|---|---|---|---:|---|
| [MIGRACION_3FN.sql](./MIGRACION_3FN.sql) | Migración de esquema, datos, FKs, triggers y vistas; incluye handler de rollback para DML. | ENUM/columnas legacy → lookup/FK/DATETIME/ledger | 1–262 | Ejecutar en clon, comparar saldos con ledger y revisar triggers/vistas. |
| [MIGRACION_SOLICITUDES_TRASLADO.sql](./MIGRACION_SOLICITUDES_TRASLADO.sql) | Agrega la tabla con FKs para solicitudes administrativas y el traslado creado al aceptarse. | Sin canal persistente de solicitudes → registro trazable asociado al traslado | archivo completo | Ejecutar una vez en la base destino y comprobar la existencia de la tabla y sus FKs. |
| [config/database.php](./config/database.php) | Conexión opcional no fatal para el endpoint offline. | Solo conexión que termina con `die()` → `db_try_connect()` reutilizable | 19–32 | Detener MySQL y verificar que `db_try_connect()` devuelve `null`; con MySQL activo debe conectar. |
| [includes/helpers.php](./includes/helpers.php) | Implementa escritura compatible del log de sincronización. | Sin `logSyncOperation()` → persistencia idempotente en `sync_log` | 29–54 | Enviar una operación offline válida y verificar estado `synced` en el log. |
| [index.php](./index.php) | Login contra `rol` y `usuarios.contraseña` del esquema destino. | Tablas/columna legacy → lookup `rol` y hash guardado en `contraseña` | 21–70 | Iniciar sesión como administrador y usuario local, confirmar redirección correcta. |
| [admin/acciones/productos.php](./admin/acciones/productos.php) | Alta/edición con `id_unidad`; valida importes no negativos y rechaza códigos numéricos decimales en servidor. | Unidad ENUM + stock inicial manual → FK y saldo cero lógico; montos/código validados | 2–57 | Probar precios decimales, código entero, código alfanumérico y rechazo de código decimal. |
| [admin/acciones/stock.php](./admin/acciones/stock.php) | Ajuste transaccional al ledger con bloqueo de saldo y validación de cantidad estrictamente positiva; las correcciones indican dirección por separado. | Actualización manual y log separado → movimiento firmado tipo 1/2/5/7/8/9 | 1–35 | Rechazar cantidad negativa/cero; probar corrección de conteo de entrada y salida. |
| [admin/acciones/sucursales.php](./admin/acciones/sucursales.php) | Alta transaccional y nombre de columna de contraseña actualizado. | Inicialización directa de stock → no crea stock; el primer movimiento lo genera el trigger | 1–62 | Crear sucursal/encargado y verificar que la operación se revierte si el usuario ya existe. |
| [admin/controlador_admin.php](./admin/controlador_admin.php) | El modal de producto asigna la FK del selector lookup; al editar medios de pago carga nombre y porcentajes. | Símbolo ENUM → `id_unidad`; carga los datos de edición | 127 | Editar producto KG y modificar el nombre de una forma de pago sin duplicar otro existente. |
| [admin/pantallas/cierres.php](./admin/pantallas/cierres.php) | Reporte de cierres y pagos desde tablas normalizadas. | Campos redundantes/ENUM → FK, `venta_pagos` y `fecha_hora` | 5–67, 109–130 | Filtrar caja/sucursal y conciliar total, efectivo, MP y tarjeta. |
| [admin/pantallas/panel.php](./admin/pantallas/panel.php) | Alertas de stock bajo con recomendación y botón para enviar solicitud persistente a la sucursal con excedente. | Alerta informativa → sugerencia accionable con cantidad, sucursales y producto | consulta y bloque de alertas | Enviar una solicitud y confirmar que aparece para el local origen indicado. |
| [admin/acciones/panel.php](./admin/acciones/panel.php) | Recalcula bajo transacción la disponibilidad, evita solicitudes duplicadas pendientes y registra la solicitud. | Sin acción → solicitud validada y persistida sin alterar stock | archivo completo | Cambiar inventario antes de enviar y confirmar rechazo si ya no existe excedente. |
| [admin/pantallas/pagos.php](./admin/pantallas/pagos.php) | Permite editar el nombre desde el modal; conserva la exclusión interactiva entre recargo y descuento. | Solo edición de porcentajes → edición de nombre y porcentajes; solo un porcentaje positivo por forma de pago | formulario de pago | Cambiar nombre; rechazar un nombre de otra forma y permitir conservar el nombre propio. |
| [admin/pantallas/productos.php](./admin/pantallas/productos.php) | Consulta de unidades dinámica; flechas de costos/precio/stock mínimo aumentan de a 1 y acepta decimales manuales, con bloqueo de negativos; evita códigos numéricos decimales. | Unidad hardcodeada y `codigo` → lookup/código de barras; validación y paso de cantidad | formulario de producto | Probar flechas, decimales manuales en precios/stock y códigos enteros/alfanuméricos; rechazar código decimal. |
| [admin/pantallas/rentabilidad.php](./admin/pantallas/rentabilidad.php) | Filtros de fecha con `fecha_hora`; elimina estado inexistente. | `DATE(v.fecha)` + estado → rango sobre `DATE(v.fecha_hora)` | 14–25 | Probar hoy, ayer y 7 días con ventas de prueba. |
| [admin/pantallas/stock.php](./admin/pantallas/stock.php) | Lee la tabla física y ledger directamente; bloquea negativos, configura incrementos de 1 en las flechas y permite decimales ingresados manualmente. | Dependencia obligatoria de vistas → consulta directa; cantidad positiva, paso de 1 y dirección explícita para correcciones | 2–49, formulario de ajuste | Probar flechas, decimal escrito manualmente, cantidad cero/negativa y corrección descendente. |
| [admin/pantallas/sucursales.php](./admin/pantallas/sucursales.php) | Total diario usa DATETIME nuevo. | `fecha` + estado → `fecha_hora` | 2–5 | Revisar venta de hoy por sucursal. |
| [admin/pantallas/traslados.php](./admin/pantallas/traslados.php) | Estado mostrado por lookup. | ENUM → `estados_traslado.nombre` | 2–10 | Listar pendientes, recibidos y cancelados. |
| [local/acciones/caja.php](./local/acciones/caja.php) | Apertura/cierre transaccional, estados lookup y pagos agrupados. | Campos redundantes/ENUM → rendiciones y pagos normalizados | 2–68 | Abrir, vender con varios medios, cerrar con/sin efectivo declarado. |
| [local/acciones/movimientos.php](./local/acciones/movimientos.php) | Envío/recepción y aceptación de solicitud en transacciones; acepta creando traslado y movimiento de stock, con control de doble atención y saldo vigente. | Cambios manuales de saldo + estado ENUM → tipos 6/3 y `id_estado`; solicitudes aceptadas generan el traslado | archivo completo | Aceptar solicitud, comprobar descuento una vez, traslado entrante y rechazo de una solicitud obsoleta. |
| [local/acciones/ventas.php](./local/acciones/ventas.php) | Venta transaccional, locks, pagos por FK y movimiento tipo 4. | ENUM/campos de pago antiguos + `UPDATE stock` → esquema 3FN y trigger | 1–90 | Venta válida; probar pago incompleto, unidad fraccionada inválida y stock insuficiente. |
| [local/controlador_local.php](./local/controlador_local.php) | Carga caja y lookups; mantiene por sucursal los avisos no vistos de traslados entrantes y solicitudes recibidas. | `cierres_caja.estado` / DDL ad-hoc → lookup; avisos hasta visitar Movimientos internos | controlador y navegación | Crear una solicitud y comprobar que el local recomendado recibe aviso de navegación hasta abrir Movimientos internos. |
| [local/pantallas/cierre.php](./local/pantallas/cierre.php) | Estado e importes del cierre desde lookup, ventas y pagos. | Columnas de montos antiguas → agregaciones de `venta_pagos` | 2–36, 80–110 | Conciliar valores mostrados con el historial de ventas de la caja. |
| [local/pantallas/historial.php](./local/pantallas/historial.php) | Historial usa `fecha_hora`, unidad FK y forma de pago FK. | Columnas antiguas → `fecha_hora`, `unidades_medida`, `formas_pago` | 3–64 | Seleccionar caja abierta/cerrada y revisar fecha, productos y medios. |
| [local/pantallas/movimientos.php](./local/pantallas/movimientos.php) | Muestra solicitudes de stock dirigidas a la sucursal con detalles y acción de aceptar/enviar. | Vista de envíos/recepciones → incluye solicitudes del administrador con producto, cantidad y sucursal solicitante | consultas y bloque inicial | Confirmar los detalles recibidos y aceptar para crear un traslado en tránsito. |
| [local/pantallas/ventas.php](./local/pantallas/ventas.php) | POS carga código/unidad por FK. | Campos de producto legacy → `codigo_barra` y `unidades_medida` | 2–9 | Buscar por nombre/código y validar cantidad fraccionaria según unidad. |
| [offline/acciones/sync.php](./offline/acciones/sync.php) | Sincronización de productos soporta FK nueva y payload legacy; sin escritura de stock. | Enum/código antiguo + stock inicial manual → `id_unidad` y código de barras | 61–194 | Sincronizar INSERT/UPDATE con `id_unidad`; probar unidad inexistente y payload legacy. |
| [offline/README.md](./offline/README.md) | Procedimiento y payload documentados para 3FN. | Orden y campos legacy → migración previa y `codigo_barra`/`id_unidad` | 7, 35, 52 | Seguir instalación en un clon y completar sincronización offline. |

## 4. Tabla consolidada de cambios

| Área | Archivos principales | Resultado |
|---|---|---|
| Catálogo / lookup unidades | admin acciones/pantalla de productos, POS y sync offline | Todas las escrituras y lecturas usan `id_unidad`; opciones salen de `unidades_medida`. |
| Ventas / pagos / fechas | acciones de venta, cierres, historial y reportes | Se usa `fecha_hora`; pagos se guardan en `venta_pagos` por FK y monto final. |
| Stock / ajustes / sucursales | acción y pantallas de stock, acciones de producto/sucursal | PHP no escribe en `stock`; el ledger y los triggers gobiernan los saldos. |
| Traslados | acciones y pantallas locales/admin | Envío tipo 6 negativo, recepción tipo 3 positivo y estados por `id_estado`. |
| Cierres | acciones y pantallas locales/admin | Estados por lookup; totales derivados de ventas y formas de pago. |
| Autenticación / offline | `index.php`, configuración, helpers y sincronización | Nombres reales de `rol`/`contraseña`; log y conexión offline compatibles. |

## 5. Guía de pruebas

- [ ] Ejecutar `MIGRACION_3FN.sql` primero en una copia restaurada del backup.
- [ ] Revisar que no haya `NULL` en `productos.id_unidad`, `cierre_caja.id_estado`, `traslados.id_estado` ni `ventas.fecha_hora`.
- [ ] Confirmar que `ajuste_stock` ya no exista y sus filas estén en `movimientos_stock` con tipo/cantidad firmada esperados.
- [ ] Comparar el saldo por sucursal/producto con la suma del ledger y ejecutar la consulta de verificación al final del SQL.
- [ ] Confirmar que existan los tres triggers de `movimientos_stock` y las vistas `v_stock_actual`, `v_productos_stock_bajo`, `v_movimientos_stock_completo` y `v_ventas_detalle`.
- [ ] Crear producto con unidad KG; confirmar FK y que el saldo inicial visible sea cero sin insertar directamente en `stock`.
- [ ] Registrar ajuste positivo, merma, pérdida y vencimiento; confirmar rechazo de cero/negativos y probar corrección de conteo en ambas direcciones.
- [ ] Registrar venta con un medio, con varios medios, cantidad fraccionaria permitida y rechazo por stock insuficiente.
- [ ] Enviar traslado: revisar que el origen disminuya una vez; recibir: revisar que el destino aumente una vez; repetir recepción y confirmar rechazo.
- [ ] Enviar un traslado a otra sucursal y comprobar el aviso `!` en su navegación; confirmar que se limpia al entrar en Movimientos internos y reaparece al llegar un traslado posterior.
- [ ] Enviar solicitud desde una alerta de stock bajo; revisar en el local de origen, aceptar y verificar el traslado generado y su recepción en el destino.
- [ ] Abrir/cerrar caja; confirmar estado en lookup, rendición y totales agrupados por medio de pago.
- [ ] Iniciar sesión ADMIN/LOCAL, consultar reportes y ejecutar una sincronización offline de producto.
- [ ] Validar los cambios PHP con `C:\xampp\php\php.exe -l` para todos los archivos.

## 6. Notas importantes

- La base conectada fue inspeccionada en modo lectura. Presenta columnas normalizadas y legacy a la vez; el SQL está diseñado para esa estructura híbrida.
- El dump `forrajeria_3.sql` y la base de origen no son intercambiables: `forrajeria_3` ya tiene `productos.id_unidad` y no tiene `productos.unidad_medida` ni `ajuste_stock`; la aplicación configura `forrajeria_db`, donde están las columnas legacy. La migración empieza con `USE forrajeria_db` y verifica el esquema legacy antes de modificar tablas.
- El script debe ejecutarse con backup y aplicación en mantenimiento. MariaDB confirma implícitamente cada DDL: el handler revierte la fase DML completa, pero ningún `ROLLBACK` puede deshacer de forma fiable `ALTER`, `DROP`, `CREATE TRIGGER` o `DROP TABLE`. Ante error en las fases DDL, restaurar el backup o corregir y continuar según el punto alcanzado.
- La función nueva de solicitudes requiere ejecutar una sola vez [MIGRACION_SOLICITUDES_TRASLADO.sql](./MIGRACION_SOLICITUDES_TRASLADO.sql) después de la migración 3FN. Es una actualización aditiva y no se debe volver a ejecutar la migración 3FN completa.
- Si aparece `#1005 / Error 121` en el bloque de constraints, no borres índices ni FKs manualmente: la versión corregida conserva las FKs que ya apuntan a las tablas lookup y solo ajusta la nulabilidad de las columnas. Para ese error específico, con las columnas legacy aún presentes, vuelve a ejecutar el archivo actualizado completo desde el inicio.
- La fase de migración conserva los saldos físicos y crea movimientos de apertura tipo 9 para que el total firmado del ledger coincida con `stock`; los ajustes históricos se insertan antes de crear los triggers para evitar doble contabilización.
- Las cantidades negativas son salidas. `id_tipo_movimiento` determina el tipo de evento; los triggers aplican el signo de `cantidad`.
- La tabla `stock` no se inicializa desde PHP al crear productos/sucursales. Las pantallas muestran como cero una combinación que todavía no tiene fila física.
- La pantalla de stock puede consultarse antes de crear vistas, pero exige los tres triggers antes de habilitar los ajustes; así evita confirmar movimientos que no actualizarían el saldo.
- No se modificó `config/database.php` para cambiar el nombre de la base; el SQL se ejecuta en la base seleccionada en phpMyAdmin/cliente MySQL, que debe coincidir con `DB_NAME`.
- El script es de una sola ejecución sobre el esquema híbrido inspeccionado. Ensayarlo y validar los resultados antes de la instancia productiva.

## 7. Archivos pendientes

No quedan archivos de la aplicación con referencias legacy identificadas sin adaptar. La migración está preparada, pero no se ejecutó sobre la base activa; falta correrla y validar los resultados en una copia de pruebas antes del despliegue.
