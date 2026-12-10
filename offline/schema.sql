-- Ejecutar una sola vez en la base de datos de la aplicación.
-- Los UUID únicos hacen idempotente el reenvío de una operación.
CREATE TABLE IF NOT EXISTS sync_log (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid VARCHAR(36) NOT NULL,
    user_id INT UNSIGNED NULL,
    operation_type VARCHAR(10) NOT NULL,
    table_name VARCHAR(50) NOT NULL,
    status VARCHAR(20) NOT NULL,
    payload_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    synced_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_sync_log_uuid (uuid),
    INDEX idx_sync_log_status (status),
    INDEX idx_sync_log_user_date (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Registro de versión usado para Last Write Wins.
CREATE TABLE IF NOT EXISTS sync_versions (
    entity_name VARCHAR(50) NOT NULL,
    record_id BIGINT UNSIGNED NOT NULL,
    modified_at DATETIME(6) NOT NULL,
    user_id INT UNSIGNED NULL,
    PRIMARY KEY (entity_name, record_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Fija una versión inicial para productos existentes desde el momento de instalar el módulo.
INSERT IGNORE INTO sync_versions (entity_name, record_id, modified_at, user_id)
SELECT 'productos', id_producto, UTC_TIMESTAMP(6), NULL FROM productos;

-- Registra cambios realizados por los formularios online existentes.
-- Omite la actualizacion automatica cuando la propia sincronizacion del modulo escribe el producto.
CREATE TRIGGER offline_products_sync_after_insert
AFTER INSERT ON productos
FOR EACH ROW
INSERT INTO sync_versions (entity_name, record_id, modified_at, user_id)
SELECT 'productos', NEW.id_producto, UTC_TIMESTAMP(6), NULL
WHERE COALESCE(@offline_sync, 0) = 0
ON DUPLICATE KEY UPDATE modified_at=VALUES(modified_at), user_id=NULL;

CREATE TRIGGER offline_products_sync_after_update
AFTER UPDATE ON productos
FOR EACH ROW
INSERT INTO sync_versions (entity_name, record_id, modified_at, user_id)
SELECT 'productos', NEW.id_producto, UTC_TIMESTAMP(6), NULL
WHERE COALESCE(@offline_sync, 0) = 0
ON DUPLICATE KEY UPDATE modified_at=VALUES(modified_at), user_id=NULL;