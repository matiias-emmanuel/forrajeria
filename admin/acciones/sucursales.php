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

if ($acc === 'guardar_sucursal') {
    $sucursalId = (int)($_POST['id'] ?? 0);
    $nombre = trim($_POST['nombre'] ?? '');
    $direccion = trim($_POST['direccion'] ?? '');
    $telefono = trim($_POST['telefono'] ?? '');
    if ($sucursalId <= 0 || $nombre === '') {
        ir('sucursales', 'Ingresá un nombre válido para la sucursal.', true);
    }
    $sucursal = run($conn, 'SELECT id_sucursal, activa FROM sucursales WHERE id_sucursal=?', 'i', [$sucursalId])->fetch_assoc();
    if (!$sucursal) {
        ir('sucursales', 'La sucursal indicada no existe.', true);
    }

    $usuarioId = (int)($_POST['usuario_id'] ?? 0);
    $crearUsuario = isset($_POST['crear_usuario']);
    $usuario = trim($_POST['usuario'] ?? '');
    $nombreEncargado = trim($_POST['nombre_enc'] ?? '');
    $password = $_POST['password'] ?? '';
    if ($usuarioId > 0 || $crearUsuario) {
        if ($usuario === '' || $nombreEncargado === '' || ($usuarioId === 0 && $password === '')) {
            ir('sucursales', 'Completá el usuario y el nombre del encargado; la contraseña es obligatoria al crear un usuario.', true);
        }
        if (run($conn, 'SELECT id_usuario FROM usuarios WHERE usuario=? AND id_usuario<>?', 'si', [$usuario, $usuarioId])->fetch_assoc()) {
            ir('sucursales', 'Ese nombre de usuario ya está en uso.', true);
        }
    }
    if ($usuarioId > 0 && !run($conn, 'SELECT id_usuario FROM usuarios WHERE id_usuario=? AND id_sucursal=? AND id_rol=2',
        'ii', [$usuarioId, $sucursalId])->fetch_assoc()) {
        ir('sucursales', 'El usuario seleccionado no pertenece a esta sucursal.', true);
    }

    $conn->begin_transaction();
    try {
        run($conn, 'UPDATE sucursales SET nombre=?, direccion=?, telefono=? WHERE id_sucursal=?', 'sssi',
            [$nombre, $direccion ?: null, $telefono ?: null, $sucursalId]);

        if ($usuarioId > 0) {
            if ($password !== '') {
                run($conn, 'UPDATE usuarios SET usuario=?, nombre_completo=?, `contraseña`=? WHERE id_usuario=?',
                    'sssi', [$usuario, $nombreEncargado, password_hash($password, PASSWORD_DEFAULT), $usuarioId]);
            } else {
                run($conn, 'UPDATE usuarios SET usuario=?, nombre_completo=? WHERE id_usuario=?',
                    'ssi', [$usuario, $nombreEncargado, $usuarioId]);
            }
        } elseif ($crearUsuario) {
            run($conn, 'INSERT INTO usuarios (id_rol, id_sucursal, usuario, `contraseña`, nombre_completo, activo) VALUES (2,?,?,?,?,?)',
                'isssi', [$sucursalId, $usuario, password_hash($password, PASSWORD_DEFAULT), $nombreEncargado, (int)$sucursal['activa']]);
        }

        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        if ($exception instanceof mysqli_sql_exception && $exception->getCode() === 1062) {
            ir('sucursales', 'Ese nombre de usuario ya está en uso.', true);
        }
        throw $exception;
    }
    ir('sucursales', 'Datos de la sucursal actualizados.');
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