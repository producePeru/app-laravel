-- Convenios UGSE: planes de trabajo por compromiso y sus evidencias.
CREATE TABLE IF NOT EXISTS convenios_planes_trabajo (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    compromiso_id BIGINT UNSIGNED NOT NULL,
    tipo ENUM('capacitacion', 'reunion', 'difusion') NOT NULL,
    parte ENUM('produce', 'contraparte', 'partes') NOT NULL,
    tipo_capacitacion VARCHAR(120) NULL,
    actividad_id BIGINT UNSIGNED NULL,
    fecha DATE NULL,
    hora TIME NULL,
    tema VARCHAR(255) NULL,
    pautas TEXT NULL,
    modalidad ENUM('presencial', 'virtual') NULL,
    direccion VARCHAR(255) NULL,
    descripcion TEXT NULL,
    medio ENUM('facebook', 'instagram', 'tiktok') NULL,
    enlace VARCHAR(2048) NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    PRIMARY KEY (id),
    INDEX idx_plan_compromiso_tipo (compromiso_id, tipo),
    INDEX idx_plan_actividad (actividad_id),
    CONSTRAINT fk_plan_trabajo_compromiso FOREIGN KEY (compromiso_id)
        REFERENCES convenios_compromisos (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS convenios_plan_evidencias (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    plan_id BIGINT UNSIGNED NOT NULL,
    nombre_original VARCHAR(255) NOT NULL,
    ruta VARCHAR(255) NOT NULL,
    mime VARCHAR(128) NOT NULL,
    tamano BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    PRIMARY KEY (id),
    INDEX idx_plan_evidencia (plan_id),
    CONSTRAINT fk_evidencia_plan_trabajo FOREIGN KEY (plan_id)
        REFERENCES convenios_planes_trabajo (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Actualización de auditoría y borrado lógico: ejecutar una sola vez.
ALTER TABLE convenios_planes_trabajo
    ADD COLUMN user_id BIGINT UNSIGNED NULL AFTER enlace,
    ADD COLUMN deleted_at TIMESTAMP NULL AFTER updated_at,
    ADD CONSTRAINT fk_plan_trabajo_usuario FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE convenios_plan_evidencias
    ADD COLUMN user_id BIGINT UNSIGNED NULL AFTER tamano,
    ADD COLUMN deleted_at TIMESTAMP NULL AFTER updated_at,
    ADD CONSTRAINT fk_plan_evidencia_usuario FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE SET NULL;











*************************************************************************************************

ALTER TABLE actividades_pnte
  ADD COLUMN es_convenio TINYINT(1) NULL DEFAULT NULL AFTER switch_institucion;