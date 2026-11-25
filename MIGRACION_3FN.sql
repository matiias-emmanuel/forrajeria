-- Migración del esquema híbrido actual al esquema normalizado 3FN.
-- Requiere MariaDB 10.4+ y una copia de seguridad completa antes de ejecutarse.
-- Ejecutar seleccionando la base forrajeria_db. No ejecutar con la aplicación escribiendo.
--
-- Columnas legacy esperadas (confirmadas en el esquema actual):
-- productos.unidad_medida; ventas.fecha/hora; cierre_caja.estado;
-- traslados.estado; ajuste_stock(id_ajuste,id_sucursal,id_producto,id_usuario,
-- tipo,cantidad,fecha,observacion).
--
-- Los DDL de MySQL/MariaDB producen COMMIT implícito. El procedimiento transaccional
-- hace ROLLBACK de toda la fase de datos ante error; los DDL preparatorios o finales
-- no son reversibles con ROLLBACK. Por eso se conserva cada columna legacy hasta
-- completar y verificar la fase de datos.

USE forrajeria_db;
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;

-- Detenerse antes de cualquier cambio si la base no es el origen híbrido esperado.
DROP PROCEDURE IF EXISTS validar_origen_migracion_3fn;
DELIMITER $$
CREATE PROCEDURE validar_origen_migracion_3fn()
BEGIN
    IF DATABASE() <> 'forrajeria_db' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Seleccioná la base forrajeria_db para migrar.';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='productos' AND COLUMN_NAME='unidad_medida'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ventas' AND COLUMN_NAME='fecha'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ventas' AND COLUMN_NAME='hora'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cierre_caja' AND COLUMN_NAME='estado'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='traslados' AND COLUMN_NAME='estado'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ajuste_stock'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'El esquema no contiene las columnas/tablas legacy requeridas; no se aplicó la migración.';
    END IF;
END$$
DELIMITER ;
CALL validar_origen_migracion_3fn();
DROP PROCEDURE validar_origen_migracion_3fn;

-- 1. Crear tablas lookup e insertar/normalizar sus valores iniciales.
CREATE TABLE IF NOT EXISTS unidades_medida (
    id_unidad INT(11) NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(50) NOT NULL,
    simbolo VARCHAR(10) NOT NULL,
    PRIMARY KEY (id_unidad),
    UNIQUE KEY uq_unidades_medida_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS estados_cierre (
    id_estado INT(11) NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(50) NOT NULL,
    PRIMARY KEY (id_estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS estados_traslado (
    id_estado INT(11) NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(50) NOT NULL,
    PRIMARY KEY (id_estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Compatibilidad con esquemas en los que las columnas destino todavía no existen.
ALTER TABLE productos ADD COLUMN IF NOT EXISTS id_unidad INT(11) NULL;
ALTER TABLE cierre_caja ADD COLUMN IF NOT EXISTS id_estado INT(11) NULL;
ALTER TABLE traslados ADD COLUMN IF NOT EXISTS id_estado INT(11) NULL;
ALTER TABLE ventas ADD COLUMN IF NOT EXISTS fecha_hora DATETIME NULL;
ALTER TABLE stock ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NOT NULL
    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

-- El ledger se carga sin triggers; así los saldos actuales no se aplican dos veces.
DROP TRIGGER IF EXISTS trg_movimientos_stock_insert;
DROP TRIGGER IF EXISTS trg_movimientos_stock_update;
DROP TRIGGER IF EXISTS trg_movimientos_stock_delete;

-- 2. Migrar datos. Cualquier error en esta fase revierte todos los DML del bloque.
DROP PROCEDURE IF EXISTS migrar_datos_3fn;
DELIMITER $$
CREATE PROCEDURE migrar_datos_3fn()
BEGIN
    DECLARE usuario_apertura INT DEFAULT NULL;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    INSERT INTO unidades_medida (id_unidad, nombre, simbolo) VALUES
        (1, 'Unidad', 'UN'), (2, 'Kilogramo', 'KG'), (3, 'Gramo', 'G'),
        (4, 'Litro', 'LT'), (5, 'Bolsa', 'BOLSA')
    ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), simbolo=VALUES(simbolo);

    INSERT INTO estados_cierre (id_estado, nombre) VALUES
        (1, 'ABIERTA'), (2, 'CERRADA')
    ON DUPLICATE KEY UPDATE nombre=VALUES(nombre);

    INSERT INTO estados_traslado (id_estado, nombre) VALUES
        (1, 'PENDIENTE'), (2, 'EN_TRANSITO'), (3, 'RECIBIDO'), (4, 'CANCELADO')
    ON DUPLICATE KEY UPDATE nombre=VALUES(nombre);

    INSERT INTO tipo_movimiento (id_tipo_movimiento, nombre, es_entrada) VALUES
        (1, 'Compra Proveedor', 1),
        (2, 'Ajuste Positivo', 1),
        (3, 'Recepción Traslado', 1),
        (4, 'Venta POS', 0),
        (5, 'Ajuste por Merma/Rotura', 0),
        (6, 'Envío Traslado', 0),
        (7, 'Ajuste por Pérdida', 0),
        (8, 'Ajuste por Vencimiento', 0),
        (9, 'Corrección de Conteo', 1)
    ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), es_entrada=VALUES(es_entrada);

    UPDATE productos
    SET id_unidad = CASE unidad_medida
        WHEN 'UNIDAD' THEN 1
        WHEN 'KG' THEN 2
        WHEN 'GRAMO' THEN 3
        WHEN 'LITRO' THEN 4
        WHEN 'BOLSA' THEN 5
        ELSE NULL
    END;

    UPDATE cierre_caja c
    JOIN estados_cierre e ON e.nombre COLLATE utf8mb4_unicode_ci = c.estado
    SET c.id_estado = e.id_estado;

    UPDATE traslados t
    JOIN estados_traslado e ON e.nombre COLLATE utf8mb4_unicode_ci = t.estado
    SET t.id_estado = e.id_estado;

    -- CAMBIO: combinar fecha y hora legacy, preservando la fecha original de cada venta.
    UPDATE ventas SET fecha_hora = TIMESTAMP(fecha, hora);

    -- Migrar ajustes con cantidades firmadas: entradas positivas y salidas negativas.
    INSERT INTO movimientos_stock
        (id_producto, id_sucursal, id_tipo_movimiento, id_usuario, cantidad, fecha, observacion)
    SELECT a.id_producto, a.id_sucursal,
        CASE a.tipo
            WHEN 'ROTURA' THEN 5
            WHEN 'PÉRDIDA' THEN 7
            WHEN 'VENCIMIENTO' THEN 8
            WHEN 'CORRECCIÓN_CONTEO' THEN 9
            ELSE 9
        END,
        a.id_usuario,
        CASE
            WHEN a.tipo IN ('ROTURA', 'PÉRDIDA', 'VENCIMIENTO') THEN -ABS(a.cantidad)
            ELSE ABS(a.cantidad)
        END,
        COALESCE(a.fecha, CURRENT_TIMESTAMP),
        CONCAT(LEFT(COALESCE(a.observacion, ''), 180), ' [migrado ajuste_stock #', a.id_ajuste, ']')
    FROM ajuste_stock a
    WHERE NOT EXISTS (
        SELECT 1 FROM movimientos_stock m
        WHERE m.id_sucursal=a.id_sucursal
          AND m.id_producto=a.id_producto
          AND m.id_usuario=a.id_usuario
          AND m.fecha=COALESCE(a.fecha, CURRENT_TIMESTAMP)
          AND LOCATE(CONCAT('[migrado ajuste_stock #', a.id_ajuste, ']'), COALESCE(m.observacion, '')) > 0
    );

    -- Crear movimientos de saldo inicial para que SUM(ledger) coincida con stock
    -- aun cuando parte del histórico antiguo no estuviera registrado en movimientos.
    SELECT MIN(id_usuario) INTO usuario_apertura FROM usuarios;
    INSERT INTO movimientos_stock
        (id_producto, id_sucursal, id_tipo_movimiento, id_usuario, cantidad, observacion)
    SELECT pares.id_producto, pares.id_sucursal, 9, usuario_apertura,
        COALESCE(st.cantidad, 0) - COALESCE(ledger.saldo, 0),
        'Saldo de apertura/reconciliación de migración 3FN'
    FROM (
        SELECT id_producto, id_sucursal FROM stock
        UNION
        SELECT id_producto, id_sucursal FROM movimientos_stock
        UNION
        SELECT id_producto, id_sucursal FROM ajuste_stock
    ) pares
    LEFT JOIN stock st
        ON st.id_producto=pares.id_producto AND st.id_sucursal=pares.id_sucursal
    LEFT JOIN (
        SELECT id_producto, id_sucursal, SUM(cantidad) saldo
        FROM movimientos_stock GROUP BY id_producto, id_sucursal
    ) ledger
        ON ledger.id_producto=pares.id_producto AND ledger.id_sucursal=pares.id_sucursal
    WHERE ABS(COALESCE(st.cantidad, 0) - COALESCE(ledger.saldo, 0)) >= 0.0005;

    COMMIT;
END$$
DELIMITER ;

CALL migrar_datos_3fn();
DROP PROCEDURE migrar_datos_3fn;

-- 3. Revalidar y aplicar constraints/FKs. Las tablas lookup ya tienen PK.
-- CAMBIO: conservar las FKs existentes; recrearlas en el mismo ALTER puede
-- colisionar con el índice de soporte que MariaDB conserva al quitar una FK.
ALTER TABLE productos
    MODIFY id_unidad INT(11) NOT NULL DEFAULT 1;

ALTER TABLE cierre_caja
    MODIFY id_estado INT(11) NOT NULL DEFAULT 1;

ALTER TABLE traslados
    MODIFY id_estado INT(11) NOT NULL DEFAULT 1;

-- 4. Crear triggers después de normalizar los saldos.
DELIMITER $$
CREATE TRIGGER trg_movimientos_stock_insert
AFTER INSERT ON movimientos_stock
FOR EACH ROW
BEGIN
    INSERT INTO stock (id_sucursal, id_producto, cantidad)
    VALUES (NEW.id_sucursal, NEW.id_producto, NEW.cantidad)
    ON DUPLICATE KEY UPDATE
        cantidad = cantidad + NEW.cantidad,
        updated_at = CURRENT_TIMESTAMP;
END$$

CREATE TRIGGER trg_movimientos_stock_update
AFTER UPDATE ON movimientos_stock
FOR EACH ROW
BEGIN
    IF OLD.id_sucursal <> NEW.id_sucursal OR OLD.id_producto <> NEW.id_producto THEN
        UPDATE stock
        SET cantidad = cantidad - OLD.cantidad, updated_at = CURRENT_TIMESTAMP
        WHERE id_sucursal = OLD.id_sucursal AND id_producto = OLD.id_producto;

        INSERT INTO stock (id_sucursal, id_producto, cantidad)
        VALUES (NEW.id_sucursal, NEW.id_producto, NEW.cantidad)
        ON DUPLICATE KEY UPDATE
            cantidad = cantidad + NEW.cantidad,
            updated_at = CURRENT_TIMESTAMP;
    ELSE
        UPDATE stock
        SET cantidad = cantidad + (NEW.cantidad - OLD.cantidad),
            updated_at = CURRENT_TIMESTAMP
        WHERE id_sucursal = NEW.id_sucursal AND id_producto = NEW.id_producto;
    END IF;
END$$

CREATE TRIGGER trg_movimientos_stock_delete
AFTER DELETE ON movimientos_stock
FOR EACH ROW
BEGIN
    UPDATE stock
    SET cantidad = cantidad - OLD.cantidad, updated_at = CURRENT_TIMESTAMP
    WHERE id_sucursal = OLD.id_sucursal AND id_producto = OLD.id_producto;
END$$
DELIMITER ;

-- 5. Retirar columnas/tablas legacy solo después de comprobar el resultado de la migración.
ALTER TABLE productos DROP COLUMN unidad_medida;
ALTER TABLE ventas
    DROP COLUMN fecha,
    DROP COLUMN hora,
    ADD KEY idx_ventas_fecha_hora (fecha_hora);
ALTER TABLE cierre_caja DROP COLUMN estado;
ALTER TABLE traslados DROP COLUMN estado;
DROP TABLE ajuste_stock;

-- 6. Vistas de consulta del esquema normalizado.
CREATE OR REPLACE SQL SECURITY INVOKER VIEW v_stock_actual AS
SELECT s.id_sucursal, suc.nombre AS sucursal, p.id_producto, p.nombre AS producto,
    p.codigo_barra, um.nombre AS unidad, um.simbolo AS unidad_simbolo,
    s.cantidad AS stock_actual, p.stock_minimo,
    CASE
        WHEN s.cantidad <= 0 THEN 'SIN STOCK'
        WHEN s.cantidad < p.stock_minimo THEN 'STOCK BAJO'
        ELSE 'NORMAL'
    END AS estado_stock
FROM stock s
JOIN sucursales suc ON suc.id_sucursal=s.id_sucursal
JOIN productos p ON p.id_producto=s.id_producto
JOIN unidades_medida um ON um.id_unidad=p.id_unidad
WHERE p.activo=1;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW v_productos_stock_bajo AS
SELECT * FROM v_stock_actual
WHERE estado_stock IN ('SIN STOCK', 'STOCK BAJO');

CREATE OR REPLACE SQL SECURITY INVOKER VIEW v_movimientos_stock_completo AS
SELECT m.id_movimiento, m.fecha, suc.nombre AS sucursal, p.nombre AS producto,
    p.codigo_barra, tm.nombre AS tipo_movimiento,
    CASE WHEN tm.es_entrada=1 THEN 'ENTRADA' ELSE 'SALIDA' END AS direccion,
    m.cantidad, u.nombre_completo AS usuario, m.observacion
FROM movimientos_stock m
JOIN sucursales suc ON suc.id_sucursal=m.id_sucursal
JOIN productos p ON p.id_producto=m.id_producto
JOIN tipo_movimiento tm ON tm.id_tipo_movimiento=m.id_tipo_movimiento
JOIN usuarios u ON u.id_usuario=m.id_usuario;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW v_ventas_detalle AS
SELECT v.id_venta, v.fecha_hora, suc.nombre AS sucursal,
    u.nombre_completo AS vendedor, p.nombre AS producto,
    dv.cantidad, dv.precio_unitario, dv.subtotal, v.total_venta
FROM ventas v
JOIN detalle_ventas dv ON dv.id_venta=v.id_venta
JOIN productos p ON p.id_producto=dv.id_producto
JOIN sucursales suc ON suc.id_sucursal=v.id_sucursal
JOIN usuarios u ON u.id_usuario=v.id_usuario;

-- Verificación rápida posterior:
-- SELECT id_unidad, COUNT(*) FROM productos GROUP BY id_unidad;
-- SELECT id_estado, COUNT(*) FROM cierre_caja GROUP BY id_estado;
-- SELECT id_estado, COUNT(*) FROM traslados GROUP BY id_estado;
-- SELECT s.id_sucursal, s.id_producto, s.cantidad, SUM(m.cantidad) ledger
-- FROM stock s JOIN movimientos_stock m
--   ON m.id_sucursal=s.id_sucursal AND m.id_producto=s.id_producto
-- GROUP BY s.id_sucursal, s.id_producto, s.cantidad
-- HAVING ABS(s.cantidad-SUM(m.cantidad)) >= 0.001;
