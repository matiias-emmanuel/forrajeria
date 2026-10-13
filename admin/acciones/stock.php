<?php
$sucursalId = (int)$_POST['sucursal'];
$productoId = (int)$_POST['producto'];
$tipo = $_POST['tipo'];
$cantidad = (float)$_POST['cantidad'];
$motivo = trim($_POST['motivo']) ?: null;

if ($sucursalId <= 0 || $productoId <= 0 || $cantidad == 0) {
    ir('stock', 'Completá sucursal, producto y cantidad.', true);
}

$stock = run($conn, 'SELECT cantidad FROM stock WHERE id_sucursal=? AND id_producto=?', 'ii', [$sucursalId, $productoId]);
$actual = $stock ? (float)$stock->fetch_assoc()['cantidad'] : 0.0;
$delta = $tipo === 'ENTRADA' ? abs($cantidad) : ($tipo === 'SALIDA' ? -abs($cantidad) : $cantidad);

if ($actual + $delta < 0) ir('stock', 'Stock insuficiente para esa salida.', true);
if ($stock) {
    run($conn, 'UPDATE stock SET cantidad = cantidad + ? WHERE id_sucursal=? AND id_producto=?', 'dii', [$delta, $sucursalId, $productoId]);
} else {
    run($conn, 'INSERT INTO stock (id_sucursal, id_producto, cantidad) VALUES (?,?,?)', 'iid', [$sucursalId, $productoId, max(0, $delta)]);
}
run($conn, 'INSERT INTO ajustes (id_sucursal, id_producto, id_usuario, tipo, cantidad, motivo) VALUES (?,?,?,?,?,?)',
    'iiisds', [$sucursalId, $productoId, $_SESSION['id_usuario'], $tipo, abs($cantidad), $motivo]);
ir('stock', 'Movimiento registrado y stock actualizado.');