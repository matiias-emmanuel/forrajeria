-- Agrega solicitudes de stock entre sucursales.
-- Ejecutar una vez en la misma base configurada en config/database.php.
USE forrajeria_db;

CREATE TABLE IF NOT EXISTS solicitudes_traslado (
    id_solicitud INT(11) NOT NULL AUTO_INCREMENT,
    id_producto INT(11) NOT NULL,
    id_sucursal_origen INT(11) NOT NULL,
    id_sucursal_destino INT(11) NOT NULL,
    id_usuario_solicita INT(11) NOT NULL,
    cantidad DECIMAL(10,3) NOT NULL,
    fecha_solicitud DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    id_traslado INT(11) DEFAULT NULL,
    fecha_atencion DATETIME DEFAULT NULL,
    PRIMARY KEY (id_solicitud),
    UNIQUE KEY uq_solicitudes_traslado_traslado (id_traslado),
    KEY idx_solicitudes_traslado_pendientes (id_sucursal_origen, id_traslado, id_solicitud),
    KEY idx_solicitudes_traslado_producto (id_producto),
    KEY idx_solicitudes_traslado_destino (id_sucursal_destino),
    KEY idx_solicitudes_traslado_usuario (id_usuario_solicita),
    CONSTRAINT fk_solicitudes_traslado_producto FOREIGN KEY (id_producto)
        REFERENCES productos (id_producto),
    CONSTRAINT fk_solicitudes_traslado_origen FOREIGN KEY (id_sucursal_origen)
        REFERENCES sucursales (id_sucursal),
    CONSTRAINT fk_solicitudes_traslado_destino FOREIGN KEY (id_sucursal_destino)
        REFERENCES sucursales (id_sucursal),
    CONSTRAINT fk_solicitudes_traslado_usuario FOREIGN KEY (id_usuario_solicita)
        REFERENCES usuarios (id_usuario),
    CONSTRAINT fk_solicitudes_traslado_traslado FOREIGN KEY (id_traslado)
        REFERENCES traslados (id_traslado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
