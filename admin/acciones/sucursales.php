<?php
if ($acc === 'nueva_sucursal') {
    $nombre = trim($_POST['nombre']);
    if ($nombre === '') ir('sucursales', 'El nombre es obligatorio.', true);

    $crearUsuario = isset($_POST['crear_usuario']);
    $usuario = trim($_POST['usuario'] ?? '');
    $nombreEncargado = trim($_POST['nombre_enc'] ?? '');
    $password = $_POST['password'] ?? '';
    if ($crearUsuario && ($usuario === '' || $nombreEncargado === '' || $password === '')) {
        ir('sucursales', 'Completá los datos del encargado.', true);
    }

    $conn->begin_transaction();
    try {
        run($conn, 'INSERT INTO sucursales (nombre, direccion, telefono) VALUES (?,?,?)', 'sss',
            [$nombre, trim($_POST['direccion'] ?? '') ?: null, trim($_POST['telefono'] ?? '') ?: null]);
        $sucursalId = $conn->insert_id;
        // CAMBIO: stock no se inicializa desde PHP; queda en cero hasta el primer movimiento.
        if ($crearUsuario) {
            run($conn, 'INSERT INTO usuarios (id_rol, id_sucursal, usuario, `contraseña`, nombre_completo) VALUES (2,?,?,?,?)',
                'isss', [$sucursalId, $usuario, password_hash($password, PASSWORD_DEFAULT), $nombreEncargado]);
        }
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof mysqli_sql_exception) ir('sucursales', 'No se pudo registrar la sucursal o el usuario. Verificá que el usuario no exista.', true);
        throw $exception;
    }
    ir('sucursales', 'Sucursal registrada.');
}

if ($acc === 'toggle_sucursal') {
    $sucursalId = (int)$_POST['id'];
    $activar = (int)$_POST['activar'];
    if (!$activar) {
        // CAMBIO: comprobar cierre abierto a través de estados_cierre.
        $cierresAbiertos = run($conn, "SELECT c.id_cierre FROM cierre_caja c
            JOIN estados_cierre ec ON ec.id_estado=c.id_estado
            WHERE c.id_sucursal=? AND ec.nombre='ABIERTA'", 'i', [$sucursalId]);
        if ($cierresAbiertos && $cierresAbiertos->num_rows) {
            ir('sucursales', 'No se puede desactivar: tiene caja ABIERTA (HU3).', true);
        }
        run($conn, 'UPDATE sucursales SET activa=0 WHERE id_sucursal=?', 'i', [$sucursalId]);
        run($conn, 'UPDATE usuarios SET activo=0 WHERE id_sucursal=?', 'i', [$sucursalId]);
        ir('sucursales', 'Sucursal desactivada (baja lógica).');
    }

    run($conn, 'UPDATE sucursales SET activa=1 WHERE id_sucursal=?', 'i', [$sucursalId]);
    run($conn, 'UPDATE usuarios SET activo=1 WHERE id_sucursal=?', 'i', [$sucursalId]);
    ir('sucursales', 'Sucursal reactivada con sus usuarios.');
}

ir('sucursales', 'Acción no reconocida.', true);