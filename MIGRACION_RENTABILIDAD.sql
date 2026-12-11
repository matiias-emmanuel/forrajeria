-- Ejecutar una vez en la base de datos de la aplicacion antes de desplegar el codigo.
-- Los valores quedan NULL para ventas anteriores porque su costo/ingreso neto por linea
-- no puede reconstruirse de forma confiable con los datos que se guardaban.
SET @columna_costo_unitario_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='detalle_ventas' AND COLUMN_NAME='costo_unitario'
);
SET @sql = IF(@columna_costo_unitario_existe=0,
    'ALTER TABLE detalle_ventas ADD COLUMN costo_unitario DECIMAL(12,2) NULL AFTER precio_unitario',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;

SET @columna_ingreso_neto_existe = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='detalle_ventas' AND COLUMN_NAME='ingreso_neto'
);
SET @sql = IF(@columna_ingreso_neto_existe=0,
    'ALTER TABLE detalle_ventas ADD COLUMN ingreso_neto DECIMAL(12,2) NULL AFTER costo_unitario',
    'SELECT 1');
PREPARE migracion FROM @sql;
EXECUTE migracion;
DEALLOCATE PREPARE migracion;
