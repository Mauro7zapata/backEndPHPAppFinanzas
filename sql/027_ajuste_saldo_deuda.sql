-- ============================================================================
-- Migración 027: «Ajustar saldo al del banco» en tarjetas y deudas
-- ANTES DE EJECUTAR: haz una copia de seguridad (phpMyAdmin > Exportar). Requiere la 002 (y la 018 para dólares).
--
--   - movimientos_deuda.Tipo admite el valor nuevo 'Ajuste'.
--   - Un ajuste guarda la diferencia CON SIGNO en Valor: positivo sube la deuda (el banco muestra más),
--     negativo la baja (el banco muestra menos). Así el saldo sigue siendo
--     SaldoInicial + Cargos + Intereses + Ajustes - Abonos, sin cambiar la fórmula.
--   - Un ajuste NO es un pago (no marca «pago cubierto» del ciclo) ni toca el presupuesto.
--
-- Es idempotente: repetir el MODIFY no cambia nada. No usa information_schema (tu usuario de DEV no tiene ese permiso).
-- Las filas existentes no cambian: 'Cargo', 'Abono' e 'Interes' se conservan.
-- Ejecutar con la base de datos seleccionada.
-- ============================================================================

ALTER TABLE movimientos_deuda MODIFY COLUMN Tipo ENUM('Cargo','Abono','Interes','Ajuste') NOT NULL;

-- Verificación: la columna Type debe decir enum('Cargo','Abono','Interes','Ajuste').
SHOW COLUMNS FROM movimientos_deuda LIKE 'Tipo';
