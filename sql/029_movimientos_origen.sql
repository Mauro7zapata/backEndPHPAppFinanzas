-- ============================================================================
-- Migración 029: origen de cada movimiento (manual, SMS o notificación del banco)
--
--   - movimientos.Origen: 'manual' (por defecto; todo lo existente), 'sms' o 'notificacion'.
--   - movimientos.HuellaCaptura: SHA-256 (hex) que la app calcula de los datos extraídos de un SMS/notificación
--     (nunca del texto completo). Índice único: el mismo aviso no se registra dos veces aunque llegue por SMS y por
--     notificación. NULL en los movimientos manuales (MariaDB/MySQL permiten varios NULL en un índice único).
--
-- Es idempotente (se puede ejecutar varias veces). No cambia ningún cálculo. Haz respaldo antes.
-- ============================================================================

SET @c := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'movimientos' AND column_name = 'Origen');
SET @sql := IF(@c = 0, 'ALTER TABLE movimientos ADD COLUMN Origen ENUM(''manual'',''sms'',''notificacion'') NOT NULL DEFAULT ''manual''', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'movimientos' AND column_name = 'HuellaCaptura');
SET @sql := IF(@c = 0, 'ALTER TABLE movimientos ADD COLUMN HuellaCaptura CHAR(64) NULL', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @c := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'movimientos' AND index_name = 'uq_movimientos_huella');
SET @sql := IF(@c = 0, 'ALTER TABLE movimientos ADD UNIQUE KEY uq_movimientos_huella (HuellaCaptura)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Verificación: deben salir 2 columnas y 1 índice.
SELECT
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'movimientos' AND column_name IN ('Origen','HuellaCaptura')) AS columnas_origen,
  (SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'movimientos' AND index_name = 'uq_movimientos_huella') AS indice_huella;
