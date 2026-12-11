<?php
function textoPdfCierre(string $texto): string
{
    if (!function_exists('iconv')) {
        throw new RuntimeException('La extensión iconv es necesaria para generar el informe PDF.');
    }
    $textoWindows = iconv('UTF-8', 'Windows-1252//TRANSLIT', $texto);
    if ($textoWindows === false) {
        throw new RuntimeException('No se pudo codificar el texto del informe PDF.');
    }
    return strtr($textoWindows, [
        '\\' => '\\\\',
        '(' => '\\(',
        ')' => '\\)',
        "\r" => '',
    ]);
}

function generarPdfCierre(string $encabezado, array $lineas): string
{
    if (!function_exists('iconv')) {
        throw new RuntimeException('La extensión iconv es necesaria para generar el informe PDF.');
    }
    $lineasPdf = [];
    foreach ($lineas as $linea) {
        if (is_string($linea)) {
            $linea = ['texto' => $linea, 'tamano' => 9, 'negrita' => false];
        }
        if (!is_array($linea) || !isset($linea['texto']) || !is_string($linea['texto'])) {
            throw new InvalidArgumentException('El contenido del informe PDF no es válido.');
        }
        $textoWindows = iconv('UTF-8', 'Windows-1252//TRANSLIT', $linea['texto']);
        if ($textoWindows === false) {
            throw new RuntimeException('No se pudo codificar el texto del informe PDF.');
        }
        $tamano = (int)($linea['tamano'] ?? 9);
        $negrita = (bool)($linea['negrita'] ?? false);
        $alineadoDerecha = (bool)($linea['alineadoDerecha'] ?? false);
        foreach (explode("\n", wordwrap($textoWindows, 92, "\n", true)) as $fragmento) {
            $lineasPdf[] = [
                'texto' => strtr($fragmento, [
                    '\\' => '\\\\',
                    '(' => '\\(',
                    ')' => '\\)',
                    "\r" => '',
                ]),
                'tamano' => max(8, min(16, $tamano)),
                'negrita' => $negrita,
                'alineadoDerecha' => $alineadoDerecha,
            ];
        }
    }

    $paginas = array_chunk($lineasPdf ?: [['texto' => 'Sin datos.', 'tamano' => 9, 'negrita' => false]], 47);
    $objetos = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
    ];
    $referenciasPaginas = [];

    foreach ($paginas as $indice => $lineasPagina) {
        $idPagina = 5 + $indice * 2;
        $idContenido = $idPagina + 1;
        $referenciasPaginas[] = $idPagina . ' 0 R';
        $contenido = "BT\n/F2 14 Tf\n1 0 0 1 50 760 Tm\n("
            . textoPdfCierre($encabezado) . ") Tj\n";
        $posicionY = 734;
        foreach ($lineasPagina as $linea) {
            $fuente = $linea['negrita'] ? 'F2' : 'F1';
            $posicionX = $linea['alineadoDerecha']
                ? max(50, 562 - strlen($linea['texto']) * $linea['tamano'] * 0.52)
                : 50;
            $contenido .= '/' . $fuente . ' ' . $linea['tamano'] . " Tf\n1 0 0 1 "
                . number_format($posicionX, 2, '.', '') . ' '
                . $posicionY . " Tm\n(" . $linea['texto'] . ") Tj\n";
            $posicionY -= $linea['tamano'] > 11 ? 19 : 14;
        }
        $contenido .= "/F1 8 Tf\n1 0 0 1 500 25 Tm\n(Pagina "
            . ($indice + 1) . ' de ' . count($paginas) . ") Tj\nET";

        $objetos[$idPagina] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] '
            . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $idContenido . ' 0 R >>';
        $objetos[$idContenido] = '<< /Length ' . strlen($contenido) . " >>\nstream\n"
            . $contenido . "\nendstream";
    }

    $objetos[2] = '<< /Type /Pages /Kids [' . implode(' ', $referenciasPaginas)
        . '] /Count ' . count($paginas) . ' >>';
    ksort($objetos);
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $desplazamientos = [0];
    foreach ($objetos as $id => $objeto) {
        $desplazamientos[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $objeto . "\nendobj\n";
    }
    $inicioXref = strlen($pdf);
    $cantidadObjetos = max(array_keys($objetos)) + 1;
    $pdf .= "xref\n0 " . $cantidadObjetos . "\n0000000000 65535 f \n";
    for ($id = 1; $id < $cantidadObjetos; $id++) {
        $pdf .= sprintf("%010d 00000 n \n", $desplazamientos[$id]);
    }
    $pdf .= 'trailer' . "\n<< /Size " . $cantidadObjetos . " /Root 1 0 R >>\n"
        . "startxref\n" . $inicioXref . "\n%%EOF";
    return $pdf;
}
