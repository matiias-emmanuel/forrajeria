-- Ejecutar en la base de datos de la aplicación antes de desplegar el código.
-- Cada plan guarda su propia tasa; se permiten cantidades de 1 a 24 cuotas.
CREATE TABLE IF NOT EXISTS formas_pago_cuotas (
    id_forma_pago INT NOT NULL,
    cantidad_cuotas TINYINT UNSIGNED NOT NULL,
    recargo DECIMAL(5,2) NOT NULL DEFAULT 0,
    descuento DECIMAL(5,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (id_forma_pago, cantidad_cuotas)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @columna_recargo_cuota_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='formas_pago_cuotas' AND COLUMN_NAME='recargo'
);
SET @columna_descuento_cuota_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='formas_pago_cuotas' AND COLUMN_NAME='descuento'
);
SET @tasas_cuotas_existian = (@columna_recargo_cuota_existe=1 AND @columna_descuento_cuota_existe=1);
SET @sql = IF(@columna_recargo_cuota_existe=0,
    'ALTER TABLE formas_pago_cuotas ADD COLUMN recargo DECIMAL(5,2) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;
SET @sql = IF(@columna_descuento_cuota_existe=0,
    'ALTER TABLE formas_pago_cuotas ADD COLUMN descuento DECIMAL(5,2) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;

-- Si se ejecutó el borrador intermedio, copia su lista antes de eliminarla.
SET @columna_cuotas_lista_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='formas_pago' AND COLUMN_NAME='cuotas_disponibles'
);
SET @sql = IF(@columna_cuotas_lista_existe=1,
    'INSERT IGNORE INTO formas_pago_cuotas (id_forma_pago, cantidad_cuotas, recargo, descuento) SELECT fp.id_forma_pago, 3, fp.comision_añadida, fp.descuento FROM formas_pago fp WHERE FIND_IN_SET(''3'', fp.cuotas_disponibles)>0 UNION ALL SELECT fp.id_forma_pago, 6, fp.comision_añadida, fp.descuento FROM formas_pago fp WHERE FIND_IN_SET(''6'', fp.cuotas_disponibles)>0 UNION ALL SELECT fp.id_forma_pago, 9, fp.comision_añadida, fp.descuento FROM formas_pago fp WHERE FIND_IN_SET(''9'', fp.cuotas_disponibles)>0 UNION ALL SELECT fp.id_forma_pago, 12, fp.comision_añadida, fp.descuento FROM formas_pago fp WHERE FIND_IN_SET(''12'', fp.cuotas_disponibles)>0',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;

-- En instalaciones previas las tasas eran generales para toda cuota.
SET @sql = IF(@tasas_cuotas_existian=0,
    'UPDATE formas_pago_cuotas fpc JOIN formas_pago fp ON fp.id_forma_pago=fpc.id_forma_pago SET fpc.recargo=fp.comision_añadida, fpc.descuento=fp.descuento',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;

-- Una cuota (pago único) queda configurada para cada método, conservando la tasa anterior.
INSERT IGNORE INTO formas_pago_cuotas (id_forma_pago, cantidad_cuotas, recargo, descuento)
SELECT id_forma_pago, 1, comision_añadida, descuento FROM formas_pago;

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

SET @monto_base_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='venta_pagos' AND COLUMN_NAME='monto_base'
);
SET @sql = IF(@monto_base_existe=0,
    'ALTER TABLE venta_pagos ADD COLUMN monto_base DECIMAL(12,2) NULL AFTER monto',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;
UPDATE venta_pagos SET monto_base=monto WHERE monto_base IS NULL;

SET @recargo_aplicado_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='venta_pagos' AND COLUMN_NAME='recargo_porcentaje'
);
SET @sql = IF(@recargo_aplicado_existe=0,
    'ALTER TABLE venta_pagos ADD COLUMN recargo_porcentaje DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER cantidad_cuotas',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;

SET @descuento_aplicado_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='venta_pagos' AND COLUMN_NAME='descuento_porcentaje'
);
SET @sql = IF(@descuento_aplicado_existe=0,
    'ALTER TABLE venta_pagos ADD COLUMN descuento_porcentaje DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER recargo_porcentaje',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;
