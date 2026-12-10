<?php
function esNombreFormaPagoValido(string $nombre): bool
{
    return preg_match('/\A[\p{L}\p{M}\p{N}\p{Zs}]{1,50}\z/u', $nombre) === 1;
}

function planesFormaPagoDesdePost($entrada): ?array
{
    if (!is_array($entrada) || !$entrada || count($entrada) > 24) return null;
    $planes = [];
    foreach ($entrada as $cantidad => $datos) {
        $cuotas = filter_var((string)$cantidad, FILTER_VALIDATE_INT);
        if ($cuotas === false || $cuotas < 1 || $cuotas > 24 || !is_array($datos)) {
            return null;
        }
        $recargoEntrada = $datos['recargo'] ?? '0';
        $descuentoEntrada = $datos['descuento'] ?? '0';
        if ($recargoEntrada === '') $recargoEntrada = '0';
        if ($descuentoEntrada === '') $descuentoEntrada = '0';
        if (!is_numeric($recargoEntrada) || !is_numeric($descuentoEntrada)) return null;
        $recargo = (float)$recargoEntrada;
        $descuento = (float)$descuentoEntrada;
        if (!is_finite($recargo) || !is_finite($descuento) || $recargo < 0 || $descuento < 0
            || $recargo > 100 || $descuento > 100 || ($recargo > 0 && $descuento > 0)) {
            return null;
        }
        $planes[$cuotas] = ['recargo' => $recargo, 'descuento' => $descuento];
    }
    if (!isset($planes[1])) return null;
    ksort($planes);
    return $planes;
}

function guardarPlanesFormaPago(mysqli $conn, int $idFormaPago, array $planes): void
{
    run($conn, 'DELETE FROM formas_pago_cuotas WHERE id_forma_pago=?', 'i', [$idFormaPago]);
    foreach ($planes as $cantidad => $tasas) {
        run($conn, 'INSERT INTO formas_pago_cuotas
            (id_forma_pago, cantidad_cuotas, recargo, descuento) VALUES (?,?,?,?)',
            'iidd', [$idFormaPago, $cantidad, $tasas['recargo'], $tasas['descuento']]);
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

    $planes = planesFormaPagoDesdePost($_POST['planes'] ?? null);
    if ($planes === null) ir('pagos', 'Configurá planes de 1 a 24 cuotas con tasas válidas.', true);
    $recargo = $planes[1]['recargo'];
    $descuento = $planes[1]['descuento'];
    $conn->begin_transaction();
    try {
        run($conn, 'INSERT INTO formas_pago (nombre, comision_añadida, descuento) VALUES (?,?,?)',
            'sdd', [$nombre, $recargo, $descuento]);
        guardarPlanesFormaPago($conn, (int)$conn->insert_id, $planes);
        $conn->commit();
    } catch (mysqli_sql_exception $exception) {
        $conn->rollback();
        if ($exception->getCode() !== 1062) throw $exception;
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

    $planes = planesFormaPagoDesdePost($_POST['planes'] ?? null);
    if ($planes === null) ir('pagos', 'Configurá planes de 1 a 24 cuotas con tasas válidas.', true);
    $recargo = $planes[1]['recargo'];
    $descuento = $planes[1]['descuento'];
    $conn->begin_transaction();
    try {
        run($conn, 'UPDATE formas_pago SET nombre=?, comision_añadida=?, descuento=? WHERE id_forma_pago=?',
            'sddi', [$nombre, $recargo, $descuento, $id]);
        guardarPlanesFormaPago($conn, $id, $planes);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
    ir('pagos', 'Forma de pago actualizada: sus planes y tasas rigen al instante en el POS.');
}

if ($acc === 'toggle_forma_pago') {
    run($conn, 'UPDATE formas_pago SET activa = 1 - activa WHERE id_forma_pago=?', 'i', [(int)$_POST['id']]);
    ir('pagos', 'Forma de pago actualizada.');
}

ir('pagos', 'Acción no reconocida.', true);