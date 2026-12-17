-- ============================================================================
-- Migración 028: un «Ingreso» (devolución) contra un gasto RESTA de lo gastado
-- ANTES DE EJECUTAR: haz una copia de seguridad (phpMyAdmin > Exportar). Requiere la 001.
--
--   - Los triggers de la 001 sumaban todos los movimientos sin mirar el tipo: devolver 50.000 de una compra de 200.000
--     dejaba «gastado 250.000» en vez de 150.000.
--   - Recalcula gastos.valorGastosMovimiento. Sin movimientos de tipo «Ingreso» no cambia ningún valor.
--
-- El código funciona con o sin esta migración (lib.php deja el neto en cada gasto que se toca); con ella la regla también
-- vive en la base. Idempotente. Ejecutar con la base seleccionada, en un cliente que admita DELIMITER (phpMyAdmin, mysql).
-- ============================================================================

-- Cuántas devoluciones hay: si da 0, ningún total cambia.
SELECT COUNT(*) AS devoluciones FROM movimientos WHERE tipoMovimiento = 'Ingreso';

DROP TRIGGER IF EXISTS actualizar_valor_gasto_insert;
DROP TRIGGER IF EXISTS actualizar_valor_gasto_update;
DROP TRIGGER IF EXISTS actualizar_valor_gasto_delete;

DELIMITER $$
CREATE TRIGGER actualizar_valor_gasto_insert AFTER INSERT ON movimientos FOR EACH ROW
BEGIN
    UPDATE gastos
    SET valorGastosMovimiento = (SELECT COALESCE(SUM(CASE WHEN tipoMovimiento = 'Ingreso' THEN -ABS(valorMovimiento) ELSE valorMovimiento END), 0) FROM movimientos WHERE idGasto = NEW.idGasto)
    WHERE idGastos = NEW.idGasto;
END$$

CREATE TRIGGER actualizar_valor_gasto_update AFTER UPDATE ON movimientos FOR EACH ROW
BEGIN
    UPDATE gastos
    SET valorGastosMovimiento = (SELECT COALESCE(SUM(CASE WHEN tipoMovimiento = 'Ingreso' THEN -ABS(valorMovimiento) ELSE valorMovimiento END), 0) FROM movimientos WHERE idGasto = NEW.idGasto)
    WHERE idGastos = NEW.idGasto;
    IF OLD.idGasto <> NEW.idGasto THEN
        UPDATE gastos
        SET valorGastosMovimiento = (SELECT COALESCE(SUM(CASE WHEN tipoMovimiento = 'Ingreso' THEN -ABS(valorMovimiento) ELSE valorMovimiento END), 0) FROM movimientos WHERE idGasto = OLD.idGasto)
        WHERE idGastos = OLD.idGasto;
    END IF;
END$$

CREATE TRIGGER actualizar_valor_gasto_delete AFTER DELETE ON movimientos FOR EACH ROW
BEGIN
    UPDATE gastos
    SET valorGastosMovimiento = (SELECT COALESCE(SUM(CASE WHEN tipoMovimiento = 'Ingreso' THEN -ABS(valorMovimiento) ELSE valorMovimiento END), 0) FROM movimientos WHERE idGasto = OLD.idGasto)
    WHERE idGastos = OLD.idGasto;
END$$
DELIMITER ;

UPDATE gastos g
SET g.valorGastosMovimiento = COALESCE((SELECT SUM(CASE WHEN m.tipoMovimiento = 'Ingreso' THEN -ABS(m.valorMovimiento) ELSE m.valorMovimiento END)
    FROM movimientos m WHERE m.idGasto = g.idGastos), 0);

-- Verificación: debe dar 0.
SELECT COUNT(*) AS descuadrados FROM gastos g
WHERE ABS(COALESCE(g.valorGastosMovimiento, 0) - COALESCE((SELECT SUM(CASE WHEN m.tipoMovimiento = 'Ingreso' THEN -ABS(m.valorMovimiento) ELSE m.valorMovimiento END)
    FROM movimientos m WHERE m.idGasto = g.idGastos), 0)) > 0.005;
