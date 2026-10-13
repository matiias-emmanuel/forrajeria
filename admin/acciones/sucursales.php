<?php
if ($acc === 'nueva_sucursal') {
    $nombre = trim($_POST['nombre']);
    if ($nombre === '') ir('sucursales', 'El nombre es obligatorio.', true);

    run($conn, 'INSERT INTO sucursales (nombre, direccion, telefono) VALUES (?,?,?)', 'sss',
        [$nombre, trim($_POST['direccion']) ?: null, trim($_POST['telefono']) ?: null]);
    $sucursalId = $conn->insert_id;
    run($conn, 'INSERT INTO stock (id_sucursal, id_producto, cantidad) SELECT ?, id_producto, 0 FROM productos WHERE activo=1', 'i', [$sucursalId]);

    if (isset($_POST['crear_usuario'])) {
        $usuario = trim($_POST['usuario']);
        $nombreEncargado = trim($_POST['nombre_enc']);
        $password = $_POST['password'] ?? '';
        if ($usuario === '' || $nombreEncargado === '' || $password === '') {
            ir('sucursales', 'Completá los datos del encargado.', true);
        }
        run($conn, 'INSERT INTO usuarios (id_rol, id_sucursal, usuario, password_hash, nombre_completo) VALUES (2,?,?,?,?)',
            'isss', [$sucursalId, $usuario, password_hash($password, PASSWORD_DEFAULT), $nombreEncargado]);
    }
    ir('sucursales', 'Sucursal registrada.');
}

if ($acc === 'toggle_sucursal') {
    $sucursalId = (int)$_POST['id'];
    $activar = (int)$_POST['activar'];
    if (!$activar) {
        $cierresAbiertos = run($conn, "SELECT id_cierre FROM cierres_caja WHERE id_sucursal=? AND estado='ABIERTA'", 'i', [$sucursalId]);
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