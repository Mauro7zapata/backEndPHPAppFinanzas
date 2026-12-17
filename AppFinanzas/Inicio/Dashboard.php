<?php
require_once("../db.php");
require_once("../lib.php");
require_once("../libInversiones.php");

header('Content-Type: application/json; charset=utf-8');

// Dashboard de inicio: cómo está el usuario en todo, en una sola llamada.
//   GET Dashboard.php[?mes=10&anho=2026]   (por defecto, el mes actual en hora de Colombia)
//
// Devuelve: presupuesto del mes, categorías, tendencia de 6 meses, deudas, obligaciones, inversiones,
// agenda (próximos pagos y cobros), hábito de registro (racha, puntaje) y mensajes de ánimo.
// Todo se calcula con los datos de la app; no se inventa nada.

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    echo json_encode(['error' => 'Método no permitido']);
    exit;
}

$hoyTxt = date('Y-m-d');
$hoy = new DateTime($hoyTxt);
$diaInicioMes = parametroApp('dia_inicio_mes');
[$mesActualFin, $anhoActualFin] = mesFinanciero($hoyTxt, $diaInicioMes);
$mes = appfinanzas_entero($_GET['mes'] ?? null);
$anho = appfinanzas_entero($_GET['anho'] ?? null);
if ($mes === null || $anho === null) {
    // Sin mes pedido: el mes financiero actual, salvo que ya exista un presupuesto más reciente (p. ej. el de octubre
    // creado por adelantado): se muestra el último presupuesto creado.
    $mes = $mesActualFin;
    $anho = $anhoActualFin;
    $q = $mysql->prepare("SELECT Mes, Anho FROM presupuestos WHERE IdUsuario = ? ORDER BY Anho DESC, Mes DESC LIMIT 1");
    $q->bind_param('i', $uid);
    $q->execute();
    $ultimo = $q->get_result()->fetch_assoc();
    $q->close();
    if ($ultimo && ((int)$ultimo['Anho'] * 12 + (int)$ultimo['Mes']) > ($anhoActualFin * 12 + $mesActualFin)) {
        $mes = (int)$ultimo['Mes'];
        $anho = (int)$ultimo['Anho'];
    }
}
if ($mes < 1 || $mes > 12 || $anho < 2000 || $anho > 2100) {
    echo json_encode(['error' => 'Mes o año no válido']);
    exit;
}
$esMesActual = ($mes === $mesActualFin && $anho === $anhoActualFin);
[$periodoIni, $periodoFin] = periodoFinanciero($mes, $anho, $diaInicioMes);
$diasMes = (int)(new DateTime($periodoIni))->diff(new DateTime($periodoFin))->days + 1;
// Mes ya cerrado: completo. Mes que aún no empieza (presupuesto creado por adelantado): 0 días transcurridos.
$mesFuturo = (new DateTime($periodoIni)) > $hoy;
$diaActual = $esMesActual ? (int)(new DateTime($periodoIni))->diff($hoy)->days + 1 : ($mesFuturo ? 0 : $diasMes);

function dias_hasta($fecha) {
    global $hoy;
    return (int)$hoy->diff(new DateTime($fecha))->format('%r%a');
}

// ------------------------------------------------------------------ presupuesto del mes
list($selEstadoP, $joinEstadoP) = sqlEstadoPresupuesto();
$stmt = $mysql->prepare("SELECT p.idPresupuesto, p.ValorPresupuesto, p.ExtrasMes, $selEstadoP FROM presupuestos p $joinEstadoP WHERE p.IdUsuario = ? AND p.Mes = ? AND p.Anho = ? LIMIT 1");
$stmt->bind_param('iii', $uid, $mes, $anho);
$stmt->execute();
$p = $stmt->get_result()->fetch_assoc();

$presupuesto = ['existe' => false, 'id' => null, 'valor' => 0.0, 'extras' => 0.0, 'total' => 0.0,
    'estado' => 'En curso', 'finalizado' => false, 'cierreManual' => false, 'fechaFinalizado' => null, 'abiertos' => 0,
    'separadoSaldo' => null, 'guardado' => 0.0, 'acumulado' => 0.0, 'guardadoPrevisto' => 0.0, 'acumuladoPrevisto' => 0.0, 'acumuladoObligaciones' => 0.0,
    'previsto' => 0.0, 'pagado' => 0.0, 'ahorrado' => 0.0, 'gastadoConsumo' => 0.0, 'porPagar' => 0.0,
    'restante' => 0.0, 'libre' => 0.0, 'porcentajeUsado' => 0.0, 'porcentajeMes' => round($diaActual / $diasMes, 4),
    'gastosTotal' => 0, 'pendientes' => 0, 'enProceso' => 0, 'pagados' => 0, 'vencidos' => 0, 'valorVencido' => 0.0,
    'diasRestantes' => $esMesActual ? $diasMes - $diaActual : 0, 'gastoDiarioDisponible' => null, 'proyeccionCierre' => null];
$categorias = [];
$idPresupuesto = null;

if ($p) {
    $idPresupuesto = (int)$p['idPresupuesto'];
    $presupuesto['existe'] = true;
    $presupuesto['id'] = $idPresupuesto;
    $presupuesto['valor'] = (float)$p['ValorPresupuesto'];
    $presupuesto['extras'] = (float)$p['ExtrasMes'];
    $presupuesto['total'] = $presupuesto['valor'] + $presupuesto['extras'];
    $presupuesto['estado'] = $p['EstadoPresupuesto'];
    $presupuesto['finalizado'] = $p['EstadoPresupuesto'] === 'Finalizado';
    $presupuesto['cierreManual'] = (int)$p['CierreManual'] === 1;
    $presupuesto['fechaFinalizado'] = $p['FechaFinalizado'];
    $presupuesto['abiertos'] = resumenCierrePresupuesto($idPresupuesto)['abiertos'];

    $stmt = $mysql->prepare("SELECT e.NombreEstado AS estado, COUNT(*) AS n,
            COALESCE(SUM(g.CostoPrevisto),0) AS previsto, COALESCE(SUM(" . sqlValorEfectivoGasto() . "),0) AS pagado, COALESCE(SUM(" . sqlSeparadoGasto() . "),0) AS separado,
            COALESCE(SUM(CASE WHEN e.NombreEstado IN ('Pendiente','En proceso','Acumulado') THEN GREATEST(g.CostoPrevisto - " . sqlValorEfectivoGasto() . ", 0) ELSE 0 END),0) AS falta
        FROM gastos g INNER JOIN estados e ON e.idEstado = g.IdEstado AND e.IdUsuario = ?
        WHERE g.idPresupuesto = ? GROUP BY e.NombreEstado");
    $stmt->bind_param('ii', $uid, $idPresupuesto);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $presupuesto['gastosTotal'] += (int)$f['n'];
        if ($f['estado'] === 'No aplica') continue;   // «No aplica»: no se espera ni se paga este mes, no entra en previsto ni por pagar
        $presupuesto['previsto'] += (float)$f['previsto'];
        $presupuesto['porPagar'] += (float)$f['falta']; // lo que falta de CADA gasto abierto (Pendiente, En proceso, Acumulado incompleto); Pagado/Guardado se dan por resueltos. Detalle: DetalleCifra.php
        $presupuesto['pagado'] += (float)$f['pagado'];
        if (in_array($f['estado'], ['Guardado', 'Acumulado'], true)) $presupuesto['ahorrado'] += (float)$f['separado'];
        if ($f['estado'] === 'Guardado') { $presupuesto['guardado'] += (float)$f['separado']; $presupuesto['guardadoPrevisto'] += (float)$f['previsto']; }
        if ($f['estado'] === 'Acumulado') { $presupuesto['acumulado'] += (float)$f['separado']; $presupuesto['acumuladoPrevisto'] += (float)$f['previsto']; }
        if ($f['estado'] === 'Pendiente') $presupuesto['pendientes'] += (int)$f['n'];
        if ($f['estado'] === 'En proceso') $presupuesto['enProceso'] += (int)$f['n'];
        if ($f['estado'] === 'Pagado') $presupuesto['pagados'] += (int)$f['n'];
    }
    $presupuesto['ahorrado'] += aporteFondoPagado($idPresupuesto); // lo que pasó al fondo de inversión es ahorro, no consumo
    // Saldo separado de hoy: todo lo guardado/acumulado en todos los meses, menos lo que ya usaste (migración 014) ± ajustes.
    $presupuesto['separadoSaldo'] = saldoSeparadoTotal();
    $presupuesto['gastadoConsumo'] = $presupuesto['pagado'] - $presupuesto['ahorrado'];
    $presupuesto['restante'] = $presupuesto['total'] - $presupuesto['pagado'];
    $presupuesto['libre'] = $presupuesto['total'] - $presupuesto['previsto'];
    $presupuesto['porcentajeUsado'] = $presupuesto['total'] > 0 ? round($presupuesto['pagado'] / $presupuesto['total'], 4) : 0.0;
    if ($esMesActual) {
        // Margen para el día a día = lo que queda DESPUÉS de pagar lo pendiente (no solo total - pagado: las facturas y cuotas
        // que aún no pagas ya están comprometidas). Es un tope orientativo, no un gasto diario fijo.
        $margenLibre = $presupuesto['total'] - $presupuesto['pagado'] - $presupuesto['porPagar'];
        if ($presupuesto['diasRestantes'] >= 0 && $margenLibre > 0) {
            $presupuesto['gastoDiarioDisponible'] = round($margenLibre / ($presupuesto['diasRestantes'] + 1));
        }
        // Cierre estimado = lo ya pagado + lo que falta por pagar de los gastos previstos (compromisos reales).
        // No se extrapola por días: los pagos grandes (arriendo, cuotas) suelen caer al inicio del mes y inflarían la cifra.
        // No incluye gastos nuevos que aún no has registrado.
        if ($presupuesto['pagado'] > 0 || $presupuesto['previsto'] > 0) {
            $presupuesto['proyeccionCierre'] = round($presupuesto['pagado'] + $presupuesto['porPagar']);
        }
    }

    $stmt = $mysql->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(GREATEST(g.CostoPrevisto - g.valorGastosMovimiento, 0)),0) AS falta
        FROM gastos g INNER JOIN estados e ON e.idEstado = g.IdEstado AND e.IdUsuario = ?
        WHERE g.idPresupuesto = ? AND e.NombreEstado IN ('Pendiente','En proceso') AND g.FechaLimite IS NOT NULL AND g.FechaLimite < ?");
    $stmt->bind_param('iis', $uid, $idPresupuesto, $hoyTxt);
    $stmt->execute();
    $v = $stmt->get_result()->fetch_assoc();
    $presupuesto['vencidos'] = (int)$v['n'];
    $presupuesto['valorVencido'] = (float)$v['falta'];

    // Mismo valor que «Pagado» (Guardado cuenta lo apartado, No aplica no cuenta): así los porcentajes son de la misma cifra.
    $stmt = $mysql->prepare("SELECT c.NombreCategoria AS nombre, SUM(" . sqlValorEfectivoGasto() . ") AS valor
        FROM gastos g INNER JOIN categoriagastos c ON c.idCategoriaGastos = g.IdCategoria AND c.IdUsuario = ?
        INNER JOIN estados e ON e.idEstado = g.IdEstado AND e.IdUsuario = c.IdUsuario
        WHERE g.idPresupuesto = ? AND e.NombreEstado <> 'No aplica' GROUP BY c.idCategoriaGastos, c.NombreCategoria HAVING valor > 0 ORDER BY valor DESC LIMIT 5");
    $stmt->bind_param('ii', $uid, $idPresupuesto);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
        $categorias[] = ['nombre' => $c['nombre'], 'valor' => (float)$c['valor'],
            'porcentaje' => $presupuesto['pagado'] > 0 ? round((float)$c['valor'] / $presupuesto['pagado'], 4) : 0.0];
    }
}

// ------------------------------------------------------------------ tendencia: últimos 6 meses (hasta el mes consultado)
$tendencia = [];
for ($k = 5; $k >= 0; $k--) {
    $t = mktime(0, 0, 0, $mes - $k, 1, $anho);
    $tendencia[] = ['mes' => date('Y-m', $t), 'anho' => (int)date('Y', $t), 'm' => (int)date('n', $t), 'gastado' => 0.0, 'presupuesto' => 0.0];
}
$desdeIdx = $tendencia[0]['anho'] * 12 + $tendencia[0]['m'];
$hastaIdx = $anho * 12 + $mes;
$stmt = $mysql->prepare("SELECT p.Anho, p.Mes, p.ValorPresupuesto + COALESCE(p.ExtrasMes,0) AS total,
        COALESCE((SELECT SUM(" . sqlValorEfectivoGasto() . ") FROM gastos g INNER JOIN estados e ON e.idEstado = g.IdEstado
            WHERE g.idPresupuesto = p.idPresupuesto AND e.NombreEstado <> 'No aplica'),0) AS gastado
    FROM presupuestos p WHERE p.IdUsuario = ? AND p.Anho * 12 + p.Mes BETWEEN ? AND ?");
$stmt->bind_param('iii', $uid, $desdeIdx, $hastaIdx);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    foreach ($tendencia as &$t) {
        if ($t['anho'] == $r['Anho'] && $t['m'] == $r['Mes']) { $t['gastado'] = (float)$r['gastado']; $t['presupuesto'] = (float)$r['total']; }
    }
    unset($t);
}
$tendencia = array_map(function ($t) { return ['mes' => $t['mes'], 'gastado' => $t['gastado'], 'presupuesto' => $t['presupuesto']]; }, $tendencia);

// ------------------------------------------------------------------ deudas
// totalUsd va aparte: los dólares nunca se suman a los pesos.
$deudas = ['total' => 0.0, 'totalUsd' => 0.0, 'tarjetas' => 0.0, 'prestamos' => 0.0, 'informales' => 0.0, 'cantidad' => 0, 'proximoPago' => null, 'cupoUsado' => null];
// «Lo que viene» solo muestra lo que vence dentro de la anticipación configurada (por defecto 3 días) y lo ya vencido;
// lo lejano no se muestra para no saturar. Se cambia en Configuración → Avisos y fechas (dias_aviso_pagos).
$ventanaAgenda = parametroApp('dias_aviso_pagos');
$agenda = [];
$stmt = $mysql->prepare("SELECT d.*, " . sqlSaldoDeuda() . " AS saldo, " . sqlSaldoDeuda('USD') . " AS saldoUsd FROM deudas d WHERE d.IdUsuario = ? AND d.Activa = 1");
$stmt->bind_param('i', $uid);
$stmt->execute();
$cupoTotal = 0.0; $cupoUsado = 0.0;
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
    $saldo = max(0.0, (float)$d['saldo']);
    $saldoUsd = max(0.0, round((float)$d['saldoUsd'], 2));
    $soloUsd = $saldo <= 0 && $saldoUsd > 0;
    $deudas['cantidad']++;
    $deudas['total'] += $saldo;
    $deudas['totalUsd'] += $saldoUsd;
    if ($d['Tipo'] === 'Tarjeta') {
        $deudas['tarjetas'] += $saldo;
        if ($d['CupoTotal'] > 0) { $cupoTotal += (float)$d['CupoTotal']; $cupoUsado += $saldo; }
    } elseif ($d['Tipo'] === 'Prestamo') $deudas['prestamos'] += $saldo;
    else $deudas['informales'] += $saldo;

    if (($saldo > 0 || $soloUsd) && $d['DiaPago']) {
        $f = proximaFechaDia($d['DiaPago']);
        // Si ya se abonó desde el corte (el pago de este ciclo está cubierto), no se avisa de ese pago: el siguiente es el del mes que viene.
        // Es la misma regla que usa la pantalla de Deudas («pagoCubierto»), para que ambas pantallas digan lo mismo.
        $ciclo = fechasCicloActual($d);
        if ($f && $ciclo['cubierto'] && $ciclo['pago'] !== null && $f <= $ciclo['pago']) {
            $f = proximaFechaDia($d['DiaPago'], (new DateTime($ciclo['pago']))->modify('+1 day')->format('Y-m-d'));
        }
        if ($f && dias_hasta($f) <= 30) {
            if (dias_hasta($f) <= $ventanaAgenda) {
                $valor = $soloUsd ? $saldoUsd : ($d['CuotaMensual'] !== null ? (float)$d['CuotaMensual'] : null);
                $agenda[] = ['tipo' => 'deuda', 'id' => (int)$d['idDeuda'], 'titulo' => 'Pago de ' . $d['Nombre'], 'fecha' => $f,
                    'dias' => dias_hasta($f), 'valor' => $valor, 'entra' => false, 'moneda' => $soloUsd ? 'USD' : 'COP'];
            }
            if ($deudas['proximoPago'] === null || $f < $deudas['proximoPago']['fecha']) {
                $deudas['proximoPago'] = ['nombre' => $d['Nombre'], 'fecha' => $f, 'dias' => dias_hasta($f)];
            }
        }
    }
}
if ($cupoTotal > 0) $deudas['cupoUsado'] = round($cupoUsado / $cupoTotal, 4);

// ------------------------------------------------------------------ obligaciones anuales
$obligaciones = ['cantidad' => 0, 'proxima' => null, 'provisionMes' => 0.0, 'vencidas' => 0, 'ahorrado' => 0.0];
$stmt = $mysql->prepare("SELECT idObligacion, Nombre, ValorEstimado, FechaVencimiento, CicloInicio FROM obligaciones WHERE IdUsuario = ? AND Activa = 1 ORDER BY FechaVencimiento");
$stmt->bind_param('i', $uid);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $o) {
    $obligaciones['cantidad']++;
    $obligaciones['ahorrado'] += ahorradoObligacion($o['idObligacion'], $o['CicloInicio']);
    $d = dias_hasta($o['FechaVencimiento']);
    if ($obligaciones['proxima'] === null) {
        $obligaciones['proxima'] = ['nombre' => $o['Nombre'], 'fecha' => $o['FechaVencimiento'], 'dias' => $d, 'valor' => (float)$o['ValorEstimado']];
    }
    if ($d < 0) $obligaciones['vencidas']++;
    if ($d <= $ventanaAgenda) {
        $agenda[] = ['tipo' => 'obligacion', 'id' => (int)$o['idObligacion'], 'titulo' => $o['Nombre'], 'fecha' => $o['FechaVencimiento'],
            'dias' => $d, 'valor' => (float)$o['ValorEstimado'], 'entra' => false];
    }
}
if ($idPresupuesto) {
    $stmt = $mysql->prepare("SELECT COALESCE(SUM(g.CostoPrevisto),0) AS t FROM gastos g INNER JOIN presupuestos pr ON pr.idPresupuesto = g.idPresupuesto
        WHERE g.idPresupuesto = ? AND pr.IdUsuario = ? AND g.idObligacion IS NOT NULL");
    $stmt->bind_param('ii', $idPresupuesto, $uid);
    $stmt->execute();
    $obligaciones['provisionMes'] = (float)$stmt->get_result()->fetch_assoc()['t'];
}

$presupuesto['acumuladoObligaciones'] = $obligaciones['ahorrado']; // total acumulado hoy para las obligaciones (todos los meses del ciclo)

// ------------------------------------------------------------------ inversiones
$inv = invCalcularResumen($hoyTxt)['kpi'];
$inversiones = ['activas' => $inv['activas'], 'capitalActivo' => $inv['capitalActivo'], 'interesMes' => $inv['interesMes'],
    'porCobrar30' => $inv['porCobrar30'], 'vencido' => $inv['vencido'], 'cuotasVencidas' => $inv['cuotasVencidas'], 'inversionesAtrasadas' => $inv['inversionesAtrasadas'],
    'rendimientoMensual' => $inv['rendimientoMensual'], 'necesitanCuota' => $inv['necesitanCuota']];

$stmt = $mysql->prepare("SELECT p.idPlan, p.idInversion, p.NroCuota, p.FechaPrevistaPago, p.InteresPagado, p.CapitalPagado, p.DividendoPagado, i.Nombre, " . invSqlMoneda() . " AS Moneda
    FROM PlanPagos p
    INNER JOIN Inversiones i ON i.idInversion = p.idInversion AND i.IdUsuario = ?
    INNER JOIN estados ei ON ei.idEstado = i.idEstado AND ei.IdUsuario = i.IdUsuario AND ei.NombreEstado = 'Desembolsado'
    LEFT JOIN estados ep ON ep.idEstado = p.IdEstado AND ep.IdUsuario = i.IdUsuario
    WHERE (ep.NombreEstado IS NULL OR ep.NombreEstado <> 'Cobrado') AND p.FechaPrevistaPago IS NOT NULL
      AND p.FechaPrevistaPago <= ? AND p.FechaPrevistaPago >= ?
    ORDER BY p.FechaPrevistaPago LIMIT 12");
$hasta30 = date('Y-m-d', strtotime('+' . $ventanaAgenda . ' days'));
$desde60 = date('Y-m-d', strtotime('-60 days'));
$stmt->bind_param('iss', $uid, $hasta30, $desde60);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
    $agenda[] = ['tipo' => 'cobro', 'id' => (int)$c['idPlan'], 'idInversion' => (int)$c['idInversion'], 'titulo' => 'Cobrar a ' . trim($c['Nombre']) . ' · cuota ' . $c['NroCuota'],
        'fecha' => $c['FechaPrevistaPago'], 'dias' => dias_hasta($c['FechaPrevistaPago']),
        'valor' => (float)$c['InteresPagado'] + (float)$c['CapitalPagado'] + (float)$c['DividendoPagado'], 'entra' => true, 'moneda' => $c['Moneda']];
}

// Pagos pendientes del presupuesto que se está viendo (solo de ese mes; deudas, cobros y obligaciones no dependen del mes).
$stmt = $mysql->prepare("SELECT g.idGastos, g.idDeuda, g.NombreGasto, g.CostoPrevisto, g.valorGastosMovimiento, g.FechaLimite, pr.Mes AS mesP, pr.Anho AS anhoP
    FROM gastos g INNER JOIN presupuestos pr ON pr.idPresupuesto = g.idPresupuesto AND pr.IdUsuario = ?
    INNER JOIN estados e ON e.idEstado = g.IdEstado AND e.IdUsuario = pr.IdUsuario
    WHERE e.NombreEstado IN ('Pendiente','En proceso') AND g.FechaLimite IS NOT NULL AND pr.Mes = ? AND pr.Anho = ?
      AND g.FechaLimite <= ?
    ORDER BY g.FechaLimite LIMIT 30");
$hastaGastos = date('Y-m-d', strtotime('+' . $ventanaAgenda . ' days'));
$stmt->bind_param('iiis', $uid, $mes, $anho, $hastaGastos);
$stmt->execute();
$gastosAgenda = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
// El pago de una deuda que ya está en la lista como gasto del presupuesto es EL MISMO pago: se muestra una sola vez.
$conGasto = array_filter(array_map('intval', array_column($gastosAgenda, 'idDeuda')));
$agenda = array_values(array_filter($agenda, function ($i) use ($conGasto) { return $i['tipo'] !== 'deuda' || !in_array($i['id'], $conGasto, true); }));
foreach ($gastosAgenda as $g) {
    $agenda[] = ['tipo' => 'gasto', 'id' => (int)$g['idGastos'], 'mes' => (int)$g['mesP'], 'anho' => (int)$g['anhoP'], 'titulo' => $g['NombreGasto'], 'fecha' => $g['FechaLimite'],
        'dias' => dias_hasta($g['FechaLimite']), 'valor' => max(0.0, (float)$g['CostoPrevisto'] - (float)$g['valorGastosMovimiento']), 'entra' => false];
}
usort($agenda, function ($a, $b) { return strcmp($a['fecha'], $b['fecha']) ?: strcmp($a['titulo'], $b['titulo']); });
$agendaTotal = count($agenda);
// Hasta 15 por clasificación (presupuesto, cobros, deudas, obligaciones); la app muestra 3 por bloque y deja expandir el resto.
$porTipo = [];
$agenda = array_values(array_filter($agenda, function ($i) use (&$porTipo) {
    $porTipo[$i['tipo']] = ($porTipo[$i['tipo']] ?? 0) + 1;
    return $porTipo[$i['tipo']] <= 15;
}));

// ------------------------------------------------------------------ hábito de registro
// Movimientos del usuario: movimientos -> gastos -> presupuestos (IdUsuario).
$stmt = $mysql->prepare("SELECT DISTINCT m.fechaMovimiento AS f FROM movimientos m
    INNER JOIN gastos g ON g.idGastos = m.idGasto
    INNER JOIN presupuestos pr ON pr.idPresupuesto = g.idPresupuesto AND pr.IdUsuario = ?
    WHERE m.fechaMovimiento >= DATE_SUB(?, INTERVAL 90 DAY) AND m.fechaMovimiento <= ? ORDER BY f DESC");
$stmt->bind_param('iss', $uid, $hoyTxt, $hoyTxt);
$stmt->execute();
$dias = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'f');
$tieneHoy = in_array($hoyTxt, $dias, true);
$racha = 0;
$cursor = new DateTime($hoyTxt);
if (!$tieneHoy) $cursor->modify('-1 day');   // la racha sigue viva si el último registro fue ayer
while (in_array($cursor->format('Y-m-d'), $dias, true)) { $racha++; $cursor->modify('-1 day'); }
$stmt = $mysql->prepare("SELECT MAX(m.fechaMovimiento) AS f FROM movimientos m
    INNER JOIN gastos g ON g.idGastos = m.idGasto
    INNER JOIN presupuestos pr ON pr.idPresupuesto = g.idPresupuesto AND pr.IdUsuario = ?
    WHERE m.fechaMovimiento <= ?");
$stmt->bind_param('is', $uid, $hoyTxt);
$stmt->execute();
$ultimo = $stmt->get_result()->fetch_assoc()['f'];
$diasSinRegistrar = $ultimo ? max(0, -dias_hasta($ultimo)) : null;
$stmt = $mysql->prepare("SELECT COUNT(*) AS n FROM movimientos m
    INNER JOIN gastos g ON g.idGastos = m.idGasto
    INNER JOIN presupuestos pr ON pr.idPresupuesto = g.idPresupuesto AND pr.IdUsuario = ?
    WHERE m.fechaMovimiento = ?");
$stmt->bind_param('is', $uid, $hoyTxt);
$stmt->execute();
$movHoy = (int)$stmt->get_result()->fetch_assoc()['n'];
$stmt = $mysql->prepare("SELECT COUNT(*) AS n FROM movimientos m INNER JOIN gastos g ON g.idGastos = m.idGasto
    INNER JOIN presupuestos pr ON pr.idPresupuesto = g.idPresupuesto AND pr.IdUsuario = ?
    WHERE g.idPresupuesto = ?");
$movMes = 0;
if ($idPresupuesto) {
    $stmt->bind_param('ii', $uid, $idPresupuesto);
    $stmt->execute();
    $movMes = (int)$stmt->get_result()->fetch_assoc()['n'];
}

$items = [
    ['ok' => $presupuesto['existe'], 'texto' => 'Presupuesto del mes creado'],
    ['ok' => $diasSinRegistrar !== null && $diasSinRegistrar <= 2, 'texto' => 'Gastos registrados en los últimos 3 días'],
    ['ok' => $presupuesto['vencidos'] === 0, 'texto' => 'Sin pagos del presupuesto vencidos'],
    ['ok' => $inversiones['cuotasVencidas'] === 0, 'texto' => 'Cobros de inversiones al día'],
    ['ok' => $deudas['cantidad'] > 0, 'texto' => 'Deudas y tarjetas registradas'],
];
$registro = ['racha' => $racha, 'movimientosHoy' => $movHoy, 'movimientosMes' => $movMes, 'ultimoRegistro' => $ultimo,
    'diasSinRegistrar' => $diasSinRegistrar, 'puntaje' => count(array_filter($items, function ($i) { return $i['ok']; })),
    'total' => count($items), 'items' => $items];

// ------------------------------------------------------------------ mensajes de ánimo (solo con datos reales)
function pesos($v) { return '$' . number_format($v, 0, ',', '.'); }
$nombresMes = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$mensajes = [];
$cierrePendiente = presupuestoPendienteDeCierre();
if ($cierrePendiente && !($cierrePendiente['mes'] === $mes && $cierrePendiente['anho'] === $anho)) {
    $mensajes[] = ['emoji' => '🔒', 'titulo' => 'Finaliza el presupuesto de ' . $nombresMes[$cierrePendiente['mes']] . ' ' . $cierrePendiente['anho'],
        'detalle' => 'Ese mes ya terminó y sigue abierto. Hasta que lo finalices no podrás crear presupuestos nuevos.', 'tono' => 'alerta',
        'accion' => 'cerrar_mes:' . $cierrePendiente['mes'] . ':' . $cierrePendiente['anho'], 'boton' => 'Abrirlo'];
} elseif ($cierrePendiente) {
    $mensajes[] = ['emoji' => '🔒', 'titulo' => 'Este mes ya terminó: finalízalo', 'detalle' => 'Paga o acumula lo que falta, o usa «Finalizar presupuesto» en el menú ⋯. Así podrás crear el siguiente.', 'tono' => 'alerta', 'accion' => 'ver_presupuesto', 'boton' => 'Ver presupuesto'];
}
if (!$presupuesto['existe']) {
    $mensajes[] = ['emoji' => '🗓️', 'titulo' => 'Empieza ' . $nombresMes[$mes] . ' con un plan', 'detalle' => 'Crea el presupuesto del mes y aplica tu plantilla de gastos frecuentes: toma menos de un minuto.', 'tono' => 'info', 'accion' => 'crear_presupuesto', 'boton' => 'Crear presupuesto'];
}
if ($presupuesto['vencidos'] > 0) {
    $mensajes[] = ['emoji' => '⏰', 'titulo' => $presupuesto['vencidos'] . ($presupuesto['vencidos'] == 1 ? ' pago vencido' : ' pagos vencidos') . ' por ' . pesos($presupuesto['valorVencido']),
        'detalle' => 'Págalos o muévelos de fecha para que tu presupuesto siga limpio.', 'tono' => 'alerta', 'accion' => 'ver_agenda', 'boton' => 'Ver pagos'];
}
if ($inversiones['cuotasVencidas'] > 0) {
    $nCuotas = (int)$inversiones['cuotasVencidas']; $nInv = (int)$inversiones['inversionesAtrasadas'];
    $mensajes[] = ['emoji' => '💸', 'titulo' => $nCuotas . ($nCuotas == 1 ? ' cuota atrasada' : ' cuotas atrasadas') . ($nInv > 0 ? ' en ' . $nInv . ($nInv == 1 ? ' inversión' : ' inversiones') : '') . ' por ' . pesos($inversiones['vencido']),
        'detalle' => 'Es plata tuya trabajando: cóbrala o ajusta la cuota.', 'tono' => 'alerta', 'accion' => 'ver_inversiones', 'boton' => 'Ver cobros'];
}
if ($racha >= 2) {
    $mensajes[] = ['emoji' => '🔥', 'titulo' => $racha . ' días seguidos registrando', 'detalle' => $tieneHoy ? '¡Hoy ya cumpliste! Mañana vas por el día ' . ($racha + 1) . '.' : 'Registra algo hoy para no perder tu racha.', 'tono' => 'ok', 'accion' => 'registrar', 'boton' => $tieneHoy ? 'Registrar otro' : 'Registrar ahora'];
} elseif (!$tieneHoy && $presupuesto['existe']) {
    $texto = $diasSinRegistrar === null ? 'Aún no hay movimientos. El primero es el más importante.' :
        ($diasSinRegistrar <= 1 ? 'Ayer fue tu último registro. ¿Qué has gastado hoy?' : 'Llevas ' . $diasSinRegistrar . ' días sin registrar. Ponte al día con un par de toques.');
    $mensajes[] = ['emoji' => '✍️', 'titulo' => 'Hoy aún no has registrado nada', 'detalle' => $texto, 'tono' => 'info', 'accion' => 'registrar', 'boton' => 'Registrar gasto'];
}
if ($presupuesto['existe'] && $presupuesto['total'] > 0) {
    $uso = $presupuesto['porcentajeUsado'];
    if ($presupuesto['pagado'] > $presupuesto['total']) {
        $mensajes[] = ['emoji' => '🚨', 'titulo' => 'Superaste el presupuesto por ' . pesos($presupuesto['pagado'] - $presupuesto['total']), 'detalle' => 'Revisa en qué categorías se fue más y ajusta lo que queda del mes.' . ($presupuesto['libre'] < 0 ? ' Contando lo previsto, te pasarías por ' . pesos(-$presupuesto['libre']) . '.' : ''), 'tono' => 'alerta', 'accion' => 'ver_presupuesto', 'boton' => 'Ver presupuesto'];
    } elseif (($umbral = parametroApp('porcentaje_alerta_presupuesto')) > 0 && $uso * 100 >= $umbral) {
        $mensajes[] = ['emoji' => '⚠️', 'titulo' => 'Ya usaste el ' . round($uso * 100) . '% del presupuesto', 'detalle' => 'Tu aviso está en ' . $umbral . '%. Te quedan ' . pesos(max(0, $presupuesto['total'] - $presupuesto['pagado'])) . ' para el resto del mes.', 'tono' => 'alerta', 'accion' => 'ver_presupuesto', 'boton' => 'Ver presupuesto'];
    } elseif ($esMesActual && $diaActual >= 5 && $uso > $presupuesto['porcentajeMes'] + 0.15) {
        $cierre = (float)($presupuesto['proyeccionCierre'] ?? $presupuesto['pagado']);
        $titulo = round($uso * 100) . '% del presupuesto en el ' . round($presupuesto['porcentajeMes'] * 100) . '% del mes';
        if ($cierre > $presupuesto['total']) {
            $mensajes[] = ['emoji' => '📈', 'titulo' => 'Vas rápido: ' . $titulo, 'detalle' => 'Con lo ya pagado y lo que te falta por pagar (' . pesos($presupuesto['porPagar']) . ') cerrarías cerca de ' . pesos($cierre) . ', ' . pesos($cierre - $presupuesto['total']) . ' por encima de tu presupuesto.', 'tono' => 'alerta', 'accion' => 'ver_presupuesto', 'boton' => 'Ver detalle'];
        } elseif ($cierre > $presupuesto['total'] * 0.9) {
            $mensajes[] = ['emoji' => '📈', 'titulo' => 'Vas ajustado: ' . $titulo, 'detalle' => 'Con lo que te falta por pagar (' . pesos($presupuesto['porPagar']) . ') cerrarías cerca de ' . pesos($cierre) . ', casi todo tu presupuesto. Cualquier gasto nuevo te haría pasar.', 'tono' => 'alerta', 'accion' => 'ver_presupuesto', 'boton' => 'Ver detalle'];
        } else {
            $mensajes[] = ['emoji' => '🧾', 'titulo' => 'Pagaste temprano: ' . $titulo, 'detalle' => 'Es normal si ya pagaste lo grande. Con lo que te falta por pagar (' . pesos($presupuesto['porPagar']) . ') cerrarías cerca de ' . pesos($cierre) . ', dentro de tu presupuesto.', 'tono' => 'info', 'accion' => 'ver_presupuesto', 'boton' => 'Ver detalle'];
        }
    } elseif ($esMesActual && $diaActual >= 5 && $presupuesto['pagado'] > 0 && $uso <= $presupuesto['porcentajeMes']) {
        $mensajes[] = ['emoji' => '👏', 'titulo' => 'Vas por buen camino', 'detalle' => 'Llevas el ' . round($uso * 100) . '% del presupuesto y el mes va en el ' . round($presupuesto['porcentajeMes'] * 100) . '%.', 'tono' => 'ok', 'accion' => 'ver_presupuesto', 'boton' => 'Ver presupuesto'];
    }
    // Si ya se superó lo pagado, esa cifra va dentro del aviso «Superaste…» (un solo mensaje, no dos casi iguales).
    if ($presupuesto['libre'] < 0 && $presupuesto['pagado'] <= $presupuesto['total']) {
        $mensajes[] = ['emoji' => '⚖️', 'titulo' => 'Tus gastos previstos superan el presupuesto en ' . pesos(-$presupuesto['libre']), 'detalle' => 'Ajusta el presupuesto o recorta gastos previstos.', 'tono' => 'info', 'accion' => 'ver_presupuesto', 'boton' => 'Ajustar'];
    }
}
if ($presupuesto['ahorrado'] > 0) {
    $mensajes[] = ['emoji' => '🏦', 'titulo' => 'Has apartado ' . pesos($presupuesto['ahorrado']) . ' este mes', 'detalle' => 'Ahorro y provisiones que ya tienes cubiertos. ¡Sigue así!', 'tono' => 'ok', 'accion' => 'ver_presupuesto', 'boton' => 'Ver'];
}
if ($deudas['cantidad'] === 0) {
    $mensajes[] = ['emoji' => '💳', 'titulo' => 'Registra tus tarjetas y deudas', 'detalle' => 'Así sabrás cuánto debes en total y cuándo toca pagar.', 'tono' => 'info', 'accion' => 'ver_deudas', 'boton' => 'Registrar'];
}
if (!$mensajes) {
    $mensajes[] = ['emoji' => '✅', 'titulo' => 'Todo al día', 'detalle' => 'Tu registro está completo. Revisa tu progreso o adelanta algo del mes.', 'tono' => 'ok', 'accion' => 'ver_presupuesto', 'boton' => 'Ver presupuesto'];
}
$mensajes = array_slice($mensajes, 0, 4);

echo json_encode([
    'fecha' => $hoyTxt, 'mes' => $mes, 'anho' => $anho, 'esMesActual' => $esMesActual,
    'presupuesto' => $presupuesto, 'categorias' => $categorias, 'tendencia' => $tendencia,
    'deudas' => $deudas, 'obligaciones' => $obligaciones, 'inversiones' => $inversiones,
    'agenda' => $agenda, 'agendaTotal' => $agendaTotal, 'registro' => $registro, 'mensajes' => $mensajes,
    'cierrePendiente' => $cierrePendiente,
], JSON_UNESCAPED_UNICODE);
