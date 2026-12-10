-- Ejecutar en la base de datos de la aplicación.
-- Cada cuota disponible queda en una fila, asociada a su forma de pago.
CREATE TABLE IF NOT EXISTS formas_pago_cuotas (
    id_forma_pago INT NOT NULL,
    cantidad_cuotas TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (id_forma_pago, cantidad_cuotas)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Si se ejecutó el borrador intermedio, copia su lista antes de eliminarla.
SET @columna_cuotas_lista_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='formas_pago' AND COLUMN_NAME='cuotas_disponibles'
);
SET @sql = IF(@columna_cuotas_lista_existe=1,
    'INSERT IGNORE INTO formas_pago_cuotas (id_forma_pago, cantidad_cuotas) SELECT id_forma_pago, 3 FROM formas_pago WHERE FIND_IN_SET(''3'', cuotas_disponibles)>0 UNION ALL SELECT id_forma_pago, 6 FROM formas_pago WHERE FIND_IN_SET(''6'', cuotas_disponibles)>0 UNION ALL SELECT id_forma_pago, 9 FROM formas_pago WHERE FIND_IN_SET(''9'', cuotas_disponibles)>0 UNION ALL SELECT id_forma_pago, 12 FROM formas_pago WHERE FIND_IN_SET(''12'', cuotas_disponibles)>0',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;

SET @sql = IF(@columna_cuotas_lista_existe=1,
    'ALTER TABLE formas_pago DROP COLUMN cuotas_disponibles',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;

SET @cantidad_cuotas_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='venta_pagos' AND COLUMN_NAME='cantidad_cuotas'
);
SET @sql = IF(@cantidad_cuotas_existe=0,
    'ALTER TABLE venta_pagos ADD COLUMN cantidad_cuotas TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER monto',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;
