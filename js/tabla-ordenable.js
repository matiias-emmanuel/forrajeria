(function () {
    'use strict';

    function normalizar(texto) {
        return texto.toLocaleLowerCase('es').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function numeroDesdeTexto(texto) {
        var valor = texto.trim().replace(/\s/g, '').replace(/[^\d,.-]/g, '');
        if (!valor || valor === '-' || valor === '.' || valor === ',') return null;

        if (valor.lastIndexOf(',') > valor.lastIndexOf('.')) {
            valor = valor.replace(/\./g, '').replace(',', '.');
        } else {
            valor = valor.replace(/,/g, '');
        }

        return /^-?\d+(?:\.\d+)?$/.test(valor) ? Number(valor) : null;
    }

    function fechaDesdeTexto(texto) {
        var valor = texto.trim();
        var iso = valor.match(/(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2}(?::\d{2})?))?/);
        if (iso) return Date.parse(iso[1] + 'T' + (iso[2] || '00:00:00'));

        var local = valor.match(/(\d{1,2})\/(\d{1,2})\/(\d{4})(?:\s+(\d{2}:\d{2}(?::\d{2})?))?/);
        if (local) {
            var hora = (local[4] || '00:00:00').split(':');
            return new Date(
                Number(local[3]),
                Number(local[2]) - 1,
                Number(local[1]),
                Number(hora[0]),
                Number(hora[1]),
                Number(hora[2] || 0)
            ).getTime();
        }

        return null;
    }

    function tipoColumna(encabezado, filas, indice) {
        var nombre = normalizar(encabezado);
        if (/fecha|hora|apertura|cierre|envio|recepcion/.test(nombre)) return 'fecha';
        if (/^(#|codigo)$|venta|cantidad|cant\.|costo|precio|margen|stock|total|ingreso|ganancia|efectivo|contado|diferencia|tarjeta|billetera|^mp$|usuarios/.test(nombre)) {
            return 'numero';
        }
        if (/producto|sucursal|origen|destino|usuario|estado|medio|pago|tipo|motivo|direccion|observ|vendedor|unidad/.test(nombre)) {
            return 'texto';
        }

        var valores = filas.map(function (fila) {
            return numeroDesdeTexto(fila.cells[indice].textContent);
        });
        return valores.length && valores.every(function (valor) { return valor !== null; })
            ? 'numero'
            : 'texto';
    }

    function valorColumna(fila, indice, tipo) {
        var texto = fila.cells[indice].textContent.replace(/\s+/g, ' ').trim();
        if (tipo === 'fecha') return fechaDesdeTexto(texto);
        if (tipo === 'numero') return numeroDesdeTexto(texto);
        return texto;
    }

    document.querySelectorAll('table.tabla').forEach(function (tabla) {
        var encabezados = tabla.tHead && tabla.tHead.rows.length
            ? Array.from(tabla.tHead.rows[0].cells)
            : [];
        var cuerpo = tabla.tBodies[0];
        if (!encabezados.length || !cuerpo) return;

        var filas = Array.from(cuerpo.rows).filter(function (fila) {
            return fila.cells.length === encabezados.length;
        });
        if (!filas.length) return;

        encabezados.forEach(function (encabezado, indice) {
            var etiqueta = encabezado.textContent.trim();
            if (!etiqueta || /^accion(?:es)?$/i.test(normalizar(etiqueta))) return;

            var tipo = tipoColumna(etiqueta, filas, indice);
            var boton = document.createElement('button');
            var indicador = document.createElement('span');
            boton.type = 'button';
            boton.className = 'tabla-ordenar';
            boton.textContent = etiqueta;
            indicador.className = 'tabla-ordenar-indicador';
            indicador.setAttribute('aria-hidden', 'true');
            indicador.textContent = '↕';
            boton.appendChild(indicador);
            encabezado.replaceChildren(boton);

            boton.addEventListener('click', function () {
                var mismaColumna = tabla.dataset.ordenColumna === String(indice);
                var direccion = mismaColumna && tabla.dataset.ordenDireccion === 'asc' ? 'desc' : 'asc';
                var registros = Array.from(cuerpo.rows).filter(function (fila) {
                    return fila.cells.length === encabezados.length;
                });
                var otrasFilas = Array.from(cuerpo.rows).filter(function (fila) {
                    return fila.cells.length !== encabezados.length;
                });

                registros.sort(function (filaA, filaB) {
                    var valorA = valorColumna(filaA, indice, tipo);
                    var valorB = valorColumna(filaB, indice, tipo);
                    if (valorA === null) return valorB === null ? 0 : 1;
                    if (valorB === null) return -1;

                    var comparacion = tipo === 'texto'
                        ? valorA.localeCompare(valorB, 'es', { numeric: true, sensitivity: 'base' })
                        : valorA - valorB;
                    return direccion === 'asc' ? comparacion : -comparacion;
                });

                registros.concat(otrasFilas).forEach(function (fila) { cuerpo.appendChild(fila); });
                tabla.dataset.ordenColumna = String(indice);
                tabla.dataset.ordenDireccion = direccion;
                encabezados.forEach(function (celda) { celda.removeAttribute('aria-sort'); });
                encabezado.setAttribute('aria-sort', direccion === 'asc' ? 'ascending' : 'descending');
                indicador.textContent = direccion === 'asc' ? '↑' : '↓';
                boton.setAttribute('aria-label', 'Ordenar por ' + etiqueta + ' ' + (direccion === 'asc' ? 'ascendente' : 'descendente'));
            });
        });
    });
})();
