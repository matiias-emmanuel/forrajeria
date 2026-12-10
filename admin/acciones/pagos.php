<?php
function esNombreFormaPagoValido(string $nombre): bool
{
    return preg_match('/\A[\p{L}\p{M}\p{N}\p{Zs}]{1,50}\z/u', $nombre) === 1;
}

function cuotasFormaPagoDesdePost($entrada): ?array
{
    $permitidas = [3, 6, 9, 12];
    if ($entrada === null) return [];
    if (!is_array($entrada)) return null;
    $cuotas = [];
    foreach ($entrada as $cantidad) {
        $valor = filter_var($cantidad, FILTER_VALIDATE_INT);
        if ($valor === false || !in_array($valor, $permitidas, true) || in_array($valor, $cuotas, true)) {
            return null;
        }
        $cuotas[] = $valor;
    }
    sort($cuotas);
    return $cuotas;
}

function guardarCuotasFormaPago(mysqli $conn, int $idFormaPago, array $cuotas): void
{
    run($conn, 'DELETE FROM formas_pago_cuotas WHERE id_forma_pago=?', 'i', [$idFormaPago]);
    foreach ($cuotas as $cantidad) {
        run($conn, 'INSERT INTO formas_pago_cuotas (id_forma_pago, cantidad_cuotas) VALUES (?,?)',
            'ii', [$idFormaPago, $cantidad]);
    }
}

if ($acc === 'nueva_forma_pago') {
    $nombreEntrada = $_POST['nombre'] ?? '';
    if (!is_string($nombreEntrada)) {
        ir('pagos', 'Ingresá un nombre válido para la forma de pago.', true);
    }
    $nombre = trim($nombreEntrada);
    if (!esNombreFormaPagoValido($nombre)) {
        ir('pagos', 'El nombre solo puede contener letras, números y espacios.', true);
    }
    if (run($conn, 'SELECT id_forma_pago FROM formas_pago
        WHERE LOWER(TRIM(nombre))=LOWER(?) LIMIT 1', 's', [$nombre])->fetch_assoc()) {
        ir('pagos', 'Ya existe una forma de pago con ese nombre.', true);
    }

    $recargoEntrada = $_POST['recargo'] ?? '';
    $descuentoEntrada = $_POST['descuento'] ?? '';
    if ($recargoEntrada === '') $recargoEntrada = '0';
    if ($descuentoEntrada === '') $descuentoEntrada = '0';
    if (!is_numeric($recargoEntrada) || !is_numeric($descuentoEntrada)) {
        ir('pagos', 'Ingresá porcentajes válidos.', true);
    }
    $recargo = (float)$recargoEntrada;
    $descuento = (float)$descuentoEntrada;
    if (!is_finite($recargo) || !is_finite($descuento) || $recargo < 0 || $descuento < 0
        || $recargo > 100 || $descuento > 100 || ($recargo > 0 && $descuento > 0)) {
        ir('pagos', 'Ingresá un recargo o un descuento entre 0 y 100, no ambos.', true);
    }
    $cuotas = cuotasFormaPagoDesdePost($_POST['cuotas'] ?? null);
    if ($cuotas === null) ir('pagos', 'Seleccioná cuotas válidas.', true);
    $conn->begin_transaction();
    try {
        run($conn, 'INSERT INTO formas_pago (nombre, comision_añadida, descuento) VALUES (?,?,?)',
            'sdd', [$nombre, $recargo, $descuento]);
        guardarCuotasFormaPago($conn, (int)$conn->insert_id, $cuotas);
        $conn->commit();
    } catch (mysqli_sql_exception $exception) {
        $conn->rollback();
        ir('pagos', 'Esa forma de pago ya existe.', true);
    }
    ir('pagos', 'Forma de pago agregada.');
}

if ($acc === 'guardar_forma_pago') {
    $id = (int)($_POST['id'] ?? 0);
    $nombreEntrada = $_POST['nombre'] ?? '';
    if (!is_string($nombreEntrada)) {
        ir('pagos', 'Ingresá un nombre válido para la forma de pago.', true);
    }
    $nombre = trim($nombreEntrada);
    if ($id <= 0) {
        ir('pagos', 'Ingresá un nombre válido para la forma de pago.', true);
    }
    $formaActual = run($conn, 'SELECT nombre FROM formas_pago WHERE id_forma_pago=?', 'i', [$id])->fetch_assoc();
    if (!$formaActual) {
        ir('pagos', 'La forma de pago indicada no existe.', true);
    }
    $nombreSinCambios = trim($formaActual['nombre']) === $nombre;
    if (!$nombreSinCambios && !esNombreFormaPagoValido($nombre)) {
        ir('pagos', 'El nombre solo puede contener letras, números y espacios.', true);
    }
    if (run($conn, 'SELECT id_forma_pago FROM formas_pago
        WHERE LOWER(TRIM(nombre))=LOWER(?) AND id_forma_pago<>? LIMIT 1', 'si', [$nombre, $id])->fetch_assoc()) {
        ir('pagos', 'Ya existe otra forma de pago con ese nombre.', true);
    }

    $recargoEntrada = $_POST['recargo'] ?? '';
    $descuentoEntrada = $_POST['descuento'] ?? '';
    if ($recargoEntrada === '') $recargoEntrada = '0';
    if ($descuentoEntrada === '') $descuentoEntrada = '0';
    if (!is_numeric($recargoEntrada) || !is_numeric($descuentoEntrada)) {
        ir('pagos', 'Ingresá porcentajes válidos.', true);
    }
    $recargo = (float)$recargoEntrada;
    $descuento = (float)$descuentoEntrada;
    if (!is_finite($recargo) || !is_finite($descuento) || $recargo < 0 || $descuento < 0
        || $recargo > 100 || $descuento > 100 || ($recargo > 0 && $descuento > 0)) {
        ir('pagos', 'Ingresá un recargo o un descuento entre 0 y 100, no ambos.', true);
    }
    $cuotas = cuotasFormaPagoDesdePost($_POST['cuotas'] ?? null);
    if ($cuotas === null) ir('pagos', 'Seleccioná cuotas válidas.', true);
    $conn->begin_transaction();
    try {
        run($conn, 'UPDATE formas_pago SET nombre=?, comision_añadida=?, descuento=? WHERE id_forma_pago=?',
            'sddi', [$nombre, $recargo, $descuento, $id]);
        guardarCuotasFormaPago($conn, $id, $cuotas);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
    ir('pagos', 'Forma de pago actualizada: nombre, porcentajes y cuotas rigen al instante en el POS.');
}

if ($acc === 'toggle_forma_pago') {
    run($conn, 'UPDATE formas_pago SET activa = 1 - activa WHERE id_forma_pago=?', 'i', [(int)$_POST['id']]);
    ir('pagos', 'Forma de pago actualizada.');
}

ir('pagos', 'Acción no reconocida.', true);