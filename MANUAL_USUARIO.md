# Manual de uso general

## 1. Ingreso al sistema

1. Abrí la dirección del sistema en el navegador.
2. Ingresá el usuario y la contraseña asignados.
3. El sistema abre el panel correspondiente al rol:
   - **Administrador:** gestiona todas las sucursales y consulta información consolidada.
   - **Local:** trabaja únicamente con la sucursal asignada; registra ventas, administra la caja del turno y realiza movimientos entre sucursales.
4. Para salir, usá **Cerrar sesión** en el menú lateral.

Los mensajes verdes confirman una operación. Los mensajes rojos indican que no se pudo completar; leelos antes de volver a intentarlo.

## 2. Funciones del administrador

### Panel de Control

Es el resumen operativo general. Muestra las ventas del día, los traslados en tránsito, las alertas de stock bajo y el estado de caja de cada sucursal.

Cuando una sucursal tiene poco stock, el panel puede sugerir otra con excedente. **Enviar solicitud** genera una solicitud para esa sucursal; su personal debe aceptarla desde **Movimientos internos** para que se envíe el producto.

### Productos y Precios

- **Nuevo producto:** completá nombre, unidad, costo y precio de venta. El código es opcional; si se ingresa, debe ser un número entero, sin decimales. El precio de venta debe ser mayor que cero y no puede quedar por debajo del costo.
- **Editar:** permite cambiar los datos del producto.
- **Desactivar/Activar:** oculta o vuelve a habilitar el producto para las operaciones. No lo elimina del historial.
- El stock inicial de un producto es cero; se modifica mediante movimientos de stock.
- El stock mínimo se usa para identificar faltantes y generar alertas.

### Stock y Ajustes

La tabla muestra las cantidades disponibles por producto y sucursal, además del total. Los valores resaltados indican stock bajo o igual al mínimo. Debajo se puede consultar la auditoría de los movimientos recientes.

Para registrar una compra o ajuste:

1. Elegí la sucursal y el producto.
2. Seleccioná el tipo de movimiento:
   - **Compra proveedor** o **Ajuste positivo:** suma stock.
   - **Merma/Rotura, Pérdida o Vencimiento:** descuenta stock.
   - **Corrección de conteo:** elegí si la corrección aumenta o disminuye el saldo.
3. Indicá una cantidad mayor que cero y agregá un motivo si corresponde.
4. Confirmá el movimiento.

No se puede registrar una salida mayor al stock disponible. Los movimientos quedan identificados con el usuario y el motivo indicado. Si la pantalla avisa que faltan los componentes necesarios para actualizar stock, solicitá asistencia al responsable del sistema.

### Cierres de Caja

Permite consultar los cierres de todas las sucursales. Usá los filtros para ver una sucursal o una caja específica. **Detalles** muestra las ventas del turno, sus productos, medios de pago, importes y vendedor.

### Rentabilidad

Elegí un período (**Hoy**, **Ayer**, **Últimos 7 días** o **Todo**) y, opcionalmente, una sucursal y un producto. **Calcular** actualiza los ingresos, costos, ganancia, margen por sucursal y los cinco productos con mayor ganancia.

El costo se calcula usando el costo actual registrado para cada producto; consideralo al comparar períodos anteriores si los costos cambiaron.

### Traslados

Muestra los traslados enviados entre sucursales, sus productos, quién los envió y si están **EN_TRANSITO** o **RECIBIDO**. El personal del local receptor confirma la recepción desde **Movimientos internos**.

### Formas de Pago

- Para agregar una forma de pago, ingresá su nombre y, si corresponde, un recargo o un descuento.
- El porcentaje debe estar entre 0 y 100. No se puede configurar recargo y descuento al mismo tiempo para una forma de pago.
- **Editar %** modifica el nombre y los porcentajes. Los cambios se aplican de inmediato en el punto de venta.
- **Desactivar/Activar** quita o vuelve a habilitar la forma de pago en el POS.

Los recargos y descuentos se aplican proporcionalmente al importe asignado a cada medio de pago.

### Sucursales

- **Nueva sucursal:** ingresá nombre, dirección y teléfono. Se puede crear también un usuario encargado de rol LOCAL; si se marca esa opción, completá su usuario, nombre completo y contraseña provisoria.
- **Modificar:** actualiza los datos de la sucursal y los de un usuario local asociado. Si hay más de uno, elegí cuál modificar. Al cambiar una contraseña existente, escribí una nueva; si se deja vacía, se conserva la actual. Si la sucursal no tiene usuario local, se puede crear uno desde este formulario.
- **Desactivar:** realiza una baja lógica; la sucursal y su historial no se borran. No se puede desactivar mientras tenga una caja abierta. Al desactivarla, sus usuarios también se desactivan.
- **Reactivar:** vuelve a habilitar la sucursal y sus usuarios.

## 3. Funciones del usuario de sucursal

### Ventas — Punto de Venta

1. Verificá que la caja esté abierta. Si está cerrada, abrila desde **Cierre de caja**.
2. Buscá un producto por nombre o código y agregalo al carrito.
3. Revisá las cantidades. Los productos medidos en kg, g o litros permiten fracciones; las demás unidades se venden en cantidades enteras.
4. Seleccioná uno o más medios de pago y distribuí el importe entre ellos. El importe asignado debe cubrir exactamente el subtotal.
5. Revisá los descuentos, recargos y el total final.
6. Elegí **Confirmar venta**.

El sistema valida nuevamente que la caja siga abierta, que el producto esté activo y que haya stock suficiente. Si no alcanza el stock, ajustá la cantidad o consultá al administrador. La venta confirmada descuenta las cantidades del stock de la sucursal.

### Movimientos Internos

Desde esta pantalla se realizan y consultan los traslados:

- **Enviar productos a otra sucursal:** seleccioná destino, producto y cantidad disponible; podés agregar una observación. Al confirmar, el stock se descuenta del local de origen y el traslado queda en tránsito. El envío no se suma a la caja.
- **Solicitudes de traslado:** si la sucursal tiene excedente y recibe una solicitud, puede elegir **Aceptar y enviar**. La cantidad solicitada se envía solo si el stock disponible permite conservar el mínimo establecido.
- **Recepciones pendientes:** revisá origen y productos y confirmá la recepción. Al hacerlo, el stock se suma a la sucursal receptora.
- **Últimos envíos realizados:** permite revisar el destino, la fecha y el estado de los envíos propios.

La sección puede mostrar una notificación cuando hay nuevas solicitudes o traslados entrantes.

### Cierre de Caja

**Abrir turno:** cuando la caja está cerrada, ingresá el monto inicial (puede ser cero) y elegí **Abrir turno de caja**. Solo puede haber una caja abierta por sucursal.

Mientras el turno está abierto, la pantalla muestra:

- Monto inicial.
- Ventas en efectivo y efectivo esperado.
- Totales de billetera virtual, tarjeta y ventas.

El **efectivo esperado** es el monto inicial más las ventas en efectivo; no es el total de ventas. Para cerrar:

1. Contá el efectivo disponible.
2. Ingresá el efectivo contado si querés registrar la rendición; es opcional.
3. Agregá observaciones si corresponde.
4. Elegí **Cerrar caja** y confirmá.

Si se informó el efectivo contado, el historial permite compararlo con el esperado y ver la diferencia. Una vez cerrada la caja, no se pueden registrar ventas en ese turno; abrí uno nuevo para continuar.

### Historial de Ventas

Elegí una caja para consultar sus ventas. Se muestran fecha y hora, productos, cantidades, medios de pago e importes. La caja abierta se actualiza automáticamente; para consultar una cerrada, seleccionala y elegí **Buscar**. **Limpiar** vuelve a la vista inicial.

## 4. Uso del punto de venta sin conexión

El POS offline permite registrar ventas provisionales cuando se corta internet. Antes de necesitarlo, prepará cada dispositivo:

1. Con internet, iniciá sesión con el usuario LOCAL.
2. Abrí **Ventas — Punto de Venta** y verificá que la caja esté abierta.
3. Elegí **Preparar / abrir POS offline** y esperá a que aparezcan la sucursal, el usuario y los productos.
4. En una instalación publicada se requiere HTTPS. En cada dispositivo se debe hacer esta preparación mientras haya conexión.

Durante el corte, abrí el POS offline, armá la venta y elegí **Registrar venta provisional**. Los datos utilizados son la última copia guardada en ese dispositivo; el stock y los precios pueden haber cambiado desde entonces.

En **Ventas pendientes y revisión**:

- **Pendiente:** la venta está guardada en el dispositivo y todavía no fue confirmada por el servidor.
- **Sincronizada:** el servidor la aceptó y quedó registrada.
- **Requiere revisión:** el servidor detectó una diferencia, por ejemplo, caja cerrada o cambios de stock, precio o medios de pago. Leé el motivo y, cuando haya conexión, podés elegir **Reintentar sincronización**.

Al recuperar internet, el POS intenta sincronizar automáticamente. También podés elegir **Sincronizar ventas**. Si el navegador no sincroniza en segundo plano, mantené abierto el POS o volvé a abrirlo con conexión.

**No borres los datos del navegador ni cambies de dispositivo mientras existan ventas pendientes o que requieran revisión.** Las ventas provisionales solo se guardan en el dispositivo que las creó. Reintentar no cambia su precio, cantidades, caja ni sucursal. Si el problema continúa, solicitá ayuda al responsable; no elimines la venta.

## 5. Recomendaciones y problemas frecuentes

- **No puedo vender:** comprobá que haya una caja abierta y que el producto tenga stock disponible.
- **No puedo cerrar o abrir una caja:** verificá que no haya otro turno abierto en la sucursal.
- **No puedo desactivar una sucursal:** primero debe cerrarse su caja abierta.
- **No aparecen datos en el POS offline:** conectate e iniciá sesión en la sucursal; prepará el POS desde la pantalla de Ventas y esperá a que se carguen los datos.
- **Una venta offline no se sincroniza:** revisá que haya conexión y una sesión vigente; luego volvé a abrir el POS y elegí **Sincronizar ventas**.
- **Una venta requiere revisión:** leé el motivo y reintentá cuando corresponda. Si no se resuelve, contactá al administrador sin borrar la venta.
- **Un movimiento de stock falla:** revisá que la cantidad sea válida y que haya stock suficiente para una salida.
- **Un traslado no se puede aceptar o recibir:** puede haber sido atendido ya, haberse agotado el excedente o estar inactiva la otra sucursal. Revisá el mensaje mostrado.

