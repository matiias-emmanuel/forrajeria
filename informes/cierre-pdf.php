<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/pdf_cierre.php';

session_start();
$rol = $_SESSION['rol'] ?? '';
if (!in_array($rol, ['ADMIN', 'LOCAL'], true)) {
    http_response_code(403);
    exit('No tenés permiso para consultar este cierre.');
}

$idCierre = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($idCierre === false || $idCierre <= 0) {
    http_response_code(400);
    exit('El número de cierre no es válido.');
}

$conn = db_connect();
$sqlCierre = "SELECT c.id_cierre, c.id_sucursal, c.fecha_inicio, c.fecha_fin, c.monto_inicial,
        c.rendicion_sugerida, c.rendicion_real, c.observaciones, ec.nombre estado,
        s.nombre sucursal, u.usuario
    FROM cierre_caja c
    JOIN estados_cierre ec ON ec.id_estado=c.id_estado
    JOIN sucursales s ON s.id_sucursal=c.id_sucursal
    JOIN usuarios u ON u.id_usuario=c.id_usuario
    WHERE c.id_cierre=?";
$types = 'i';
$params = [$idCierre];
if ($rol === 'LOCAL') {
    $sqlCierre .= ' AND c.id_sucursal=?';
    $types .= 'i';
    $params[] = (int)($_SESSION['id_sucursal'] ?? 0);
}
$cierre = run($conn, $sqlCierre, $types, $params)->fetch_assoc();
if (!$cierre) {
    http_response_code(404);
    exit('No se encontró el cierre solicitado.');
}

$ventas = run($conn, 'SELECT v.id_venta, v.fecha_hora, v.total_venta, u.usuario
    FROM ventas v JOIN usuarios u ON u.id_usuario=v.id_usuario
    WHERE v.id_cierre=? ORDER BY v.fecha_hora, v.id_venta', 'i', [$idCierre])->fetch_all(MYSQLI_ASSOC);
$pagos = run($conn, 'SELECT vp.id_venta, fp.id_forma_pago, fp.nombre, SUM(vp.monto) monto
    FROM venta_pagos vp JOIN formas_pago fp ON fp.id_forma_pago=vp.id_forma_pago
    JOIN ventas v ON v.id_venta=vp.id_venta
    WHERE v.id_cierre=?
    GROUP BY vp.id_venta, fp.id_forma_pago, fp.nombre
    ORDER BY vp.id_venta, fp.nombre', 'i', [$idCierre])->fetch_all(MYSQLI_ASSOC);

$pagosPorVenta = [];
$totalesPorMetodo = [];
$totalesPorCategoria = ['efectivo' => 0.0, 'billetera' => 0.0, 'otros' => 0.0];
foreach ($pagos as $pago) {
    $idVenta = (int)$pago['id_venta'];
    $nombre = (string)$pago['nombre'];
    $monto = (float)$pago['monto'];
    $pagosPorVenta[$idVenta][] = $pago;
    $totalesPorMetodo[$nombre] = ($totalesPorMetodo[$nombre] ?? 0.0) + $monto;
    $nombreNormalizado = strtolower($nombre);
    if (strpos($nombreNormalizado, 'efectivo') !== false) {
        $totalesPorCategoria['efectivo'] += $monto;
    } elseif (strpos($nombreNormalizado, 'mercado') !== false || strpos($nombreNormalizado, 'billetera') !== false
        || strpos($nombreNormalizado, 'qr') !== false) {
        $totalesPorCategoria['billetera'] += $monto;
    } else {
        $totalesPorCategoria['otros'] += $monto;
    }
}

$totalVentas = array_sum(array_map(static function ($venta) {
    return (float)$venta['total_venta'];
}, $ventas));
$efectivoEsperado = $cierre['rendicion_sugerida'] !== null
    ? (float)$cierre['rendicion_sugerida']
    : (float)$cierre['monto_inicial'] + $totalesPorCategoria['efectivo'];
$diferencia = $cierre['rendicion_real'] !== null
    ? (float)$cierre['rendicion_real'] - $efectivoEsperado
    : null;
$gastos = $diferencia !== null
    ? $efectivoEsperado - (float)$cierre['rendicion_real']
    : 0.0;
$totalGeneral = (float)$cierre['monto_inicial'] + $totalVentas - $gastos;
$formatoMonto = static function ($monto): string {
    return '$ ' . number_format((float)$monto, 2, ',', '.');
};

$lineas = [
    ['texto' => 'INFORME DE CIERRE DE CAJA', 'tamano' => 12, 'negrita' => true],
    'Cierre: #' . (int)$cierre['id_cierre'] . '    Estado: ' . $cierre['estado'],
    'Sucursal: ' . $cierre['sucursal'] . '    Responsable: ' . $cierre['usuario'],
    'Apertura: ' . $cierre['fecha_inicio'],
    'Cierre: ' . ($cierre['fecha_fin'] ?? 'En curso'),
    '',
    ['texto' => 'RESUMEN DE CAJA', 'tamano' => 10, 'negrita' => true],
    'Monto inicial: ' . $formatoMonto($cierre['monto_inicial']),
    'Cantidad de ventas: ' . count($ventas),
    'Ventas en efectivo: ' . $formatoMonto($totalesPorCategoria['efectivo']),
    'Billetera virtual / QR: ' . $formatoMonto($totalesPorCategoria['billetera']),
    'Tarjetas y otros medios: ' . $formatoMonto($totalesPorCategoria['otros']),
    'Total de ventas: ' . $formatoMonto($totalVentas),
    'Efectivo esperado: ' . $formatoMonto($efectivoEsperado),
    'Efectivo contado: ' . ($cierre['rendicion_real'] !== null
        ? $formatoMonto($cierre['rendicion_real']) : 'No informado'),
    'Diferencia de efectivo: ' . ($diferencia !== null ? $formatoMonto($diferencia) : 'No informada'),
    'Observaciones: ' . ($cierre['observaciones'] ?: 'Sin observaciones'),
    '',
    ['texto' => 'TOTALES POR MEDIO DE PAGO', 'tamano' => 10, 'negrita' => true],
];
if (!$totalesPorMetodo) {
    $lineas[] = 'No hay pagos registrados.';
} else {
    foreach ($totalesPorMetodo as $nombre => $monto) {
        $lineas[] = $nombre . ': ' . $formatoMonto($monto);
    }
}
$lineas[] = '';
$lineas[] = ['texto' => 'DETALLE DE VENTAS', 'tamano' => 10, 'negrita' => true];
if (!$ventas) {
    $lineas[] = 'No hay ventas confirmadas en este cierre.';
} else {
    foreach ($ventas as $venta) {
        $idVenta = (int)$venta['id_venta'];
        $lineas[] = [
            'texto' => 'Venta #' . $idVenta . ' | ' . $venta['fecha_hora'] . ' | '
                . $venta['usuario'] . ' | ' . $formatoMonto($venta['total_venta']),
            'tamano' => 9,
            'negrita' => true,
        ];
        foreach ($pagosPorVenta[$idVenta] ?? [] as $pago) {
            $lineas[] = '  ' . $pago['nombre'] . ': ' . $formatoMonto($pago['monto']);
        }
    }
}
$lineas[] = [
    'texto' => 'TOTAL GENERAL: ' . $formatoMonto($totalGeneral),
    'tamano' => 11,
    'negrita' => true,
    'alineadoDerecha' => true,
];

$pdf = generarPdfCierre('Forrajeria Los Primos | Cierre #' . (int)$cierre['id_cierre'], $lineas);
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="cierre-' . (int)$cierre['id_cierre'] . '.pdf"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
echo $pdf;
