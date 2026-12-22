-- ============================================================
-- REPOSITORIO DE ARCHIVOS CONVENCIONES - TABLA INDEPENDIENTE
-- ============================================================

-- ============================================
-- Tabla: convenios_repositorio (REPOSITORIO INDEPENDIENTE)
-- ============================================
-- Repositorio INDEPENDIENTE para guardar archivos generales del sistema de convenios
-- SIN relaciones forzadas con otras tablas - archivos libres
CREATE TABLE IF NOT EXISTS `convenios_repositorio` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `nombre_original` varchar(500) NOT NULL,
    `ruta` varchar(500) NOT NULL,
    `mime` varchar(100) NULL,
    `tamano` bigint unsigned NOT NULL DEFAULT 0,
    `created_at` timestamp NULL DEFAULT NULL,
    `updated_at` timestamp NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_repositorio_created` (`created_at`),
    INDEX `idx_repositorio_tamano` (`tamano`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Índice para búsquedas rápidas por nombre
ALTER TABLE `convenios_repositorio` ADD FULLTEXT(`nombre_original`);