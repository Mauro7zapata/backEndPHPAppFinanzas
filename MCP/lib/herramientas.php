<?php
/**
 * Herramientas del conector (solo lectura). Mismas cuentas que el servidor MCP local (mcp/servidor_appfinanzas.py
 * del repositorio de la app): consultan la API de AppFinanzas con el mismo token del conector, que la API solo
 * acepta en GET de Inicio/Dashboard.php y Presupuesto/Gastos.php.
 * No exponen deudas, inversiones, movimientos sueltos, observaciones ni datos de la cuenta.
 */

class McpErrorHerramienta extends Exception {}

function mcp_definir_herramientas()
{
    $periodo = [
        'type' => 'object',
        'properties' => [
            'mes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'description' => 'Mes (1-12). Por defecto, el mes actual.'],
            'anho' => ['type' => 'integer', 'minimum' => 2000, 'maximum' => 2100, 'description' => 'Año de cuatro cifras. Por defecto, el actual.'],
        ],
        'additionalProperties' => false,
    ];
    $lectura = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    return [
        ['name' => 'gastos_por_mes', 'title' => 'Gastos del mes', 'inputSchema' => $periodo, 'annotations' => $lectura,
            'description' => 'Lista los gastos del presupuesto de un mes con su categoría, estado, lo previsto, lo pagado y lo que falta.'],
        ['name' => 'gastos_por_categoria', 'title' => 'Gastos por categoría', 'inputSchema' => $periodo, 'annotations' => $lectura,
            'description' => 'Agrupa los gastos de un mes por categoría: previsto, pagado, lo que falta y el porcentaje de lo pagado.'],
        ['name' => 'saldo', 'title' => 'Saldo del mes', 'inputSchema' => $periodo, 'annotations' => $lectura,
            'description' => 'Saldo del mes: presupuesto total, lo pagado, lo que queda, lo que falta por pagar y lo ahorrado (mismas cifras que la pantalla de Inicio).'],
        ['name' => 'presupuesto_vs_real', 'title' => 'Presupuesto frente a lo real', 'inputSchema' => $periodo, 'annotations' => $lectura,
            'description' => 'Compara el presupuesto del mes con lo real y muestra qué gastos y categorías se pasaron.'],
    ];
}

function mcp_ejecutar_herramienta($nombre, $args, $token)
{
    if (!is_array($args)) $args = [];
    $sobrantes = array_diff(array_keys($args), ['mes', 'anho']);
    if ($sobrantes) throw new McpErrorHerramienta('Parámetros no admitidos: ' . implode(', ', $sobrantes));
    [$mes, $anho] = mcp_periodo($args['mes'] ?? null, $args['anho'] ?? null);
    switch ($nombre) {
        case 'gastos_por_mes': return mcp_h_gastos_por_mes($mes, $anho, $token);
        case 'gastos_por_categoria': return mcp_h_gastos_por_categoria($mes, $anho, $token);
        case 'saldo': return mcp_h_saldo($mes, $anho, $token);
        case 'presupuesto_vs_real': return mcp_h_presupuesto_vs_real($mes, $anho, $token);
    }
    throw new McpErrorHerramienta("Herramienta desconocida: $nombre");
}

function mcp_periodo($mes, $anho)
{
    $mes = $mes === null ? (int)date('n') : $mes;
    $anho = $anho === null ? (int)date('Y') : $anho;
    if (!is_int($mes) || $mes < 1 || $mes > 12) throw new McpErrorHerramienta('El mes debe ser un número entre 1 y 12.');
    if (!is_int($anho) || $anho < 2000 || $anho > 2100) throw new McpErrorHerramienta('El año no es válido.');
    return [$mes, $anho];
}

/** GET a la API de DEV con el token del conector. */
function mcp_api($ruta, $parametros, $token)
{
    $base = rtrim((string)(mcp_config()['api_interna'] ?? ''), '/');
    if ($base === '' || stripos($base . '/', '/prd/') !== false) throw new McpErrorHerramienta('El conector no tiene configurada la API de DEV.');
    $c = curl_init($base . '/' . $ruta . '?' . http_build_query($parametros));
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'User-Agent: AppFinanzas-MCP/' . MCP_VERSION]]);
    $cuerpo = curl_exec($c);
    $codigo = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    $error = curl_error($c);
    curl_close($c);
    if ($cuerpo === false) {
        mcp_log('herramientas', "Sin respuesta de la API en $ruta: $error");
        throw new McpErrorHerramienta('No se pudo consultar AppFinanzas en este momento.');
    }
    $datos = json_decode((string)$cuerpo, true);
    if ($codigo !== 200 || $datos === null) {
        mcp_log('herramientas', "La API respondió $codigo en $ruta");
        throw new McpErrorHerramienta("AppFinanzas respondió $codigo al consultar $ruta.");
    }
    return $datos;
}

function mcp_numero($v) { return is_numeric($v) ? round((float)$v, 2) : 0.0; }

/** Lo que falta de un gasto, con la regla de la app: un gasto Pagado no debe nada aunque haya devoluciones. */
function mcp_falta($estado, $previsto, $pagado)
{
    if ($estado === 'Pagado' && $pagado < $previsto) return 0.0;
    return round(max($previsto - $pagado, 0.0), 2);
}

function mcp_gastos($mes, $anho, $token)
{
    $datos = mcp_api('Presupuesto/Gastos.php', ['mes' => $mes, 'anho' => $anho, 'detalle' => 'completo'], $token);
    if (!is_array($datos) || ($datos && !isset($datos[0]))) throw new McpErrorHerramienta('Formato inesperado de los gastos.');
    $res = [];
    foreach ($datos as $g) {
        $previsto = mcp_numero($g['CostoPrevisto'] ?? null);
        $pagado = mcp_numero($g['valorGastosMovimiento'] ?? null);
        $estado = (string)($g['NombreEstado'] ?? '');
        $res[] = ['id' => (int)($g['idGastos'] ?? 0), 'nombre' => (string)($g['NombreGasto'] ?? ''),
            'categoria' => (string)(($g['NombreCategoria'] ?? '') ?: 'Sin categoría'), 'estado' => $estado,
            'previsto' => $previsto, 'pagado' => $pagado, 'falta' => mcp_falta($estado, $previsto, $pagado)];
    }
    return $res;
}

function mcp_tablero($mes, $anho, $token)
{
    $t = mcp_api('Inicio/Dashboard.php', ['mes' => $mes, 'anho' => $anho], $token);
    if (!is_array($t) || !isset($t['presupuesto']) || !is_array($t['presupuesto'])) throw new McpErrorHerramienta('Formato inesperado del resumen del mes.');
    return $t['presupuesto'];
}

function mcp_suma($lista, $campo) { return round(array_sum(array_column($lista, $campo)), 2); }

function mcp_h_gastos_por_mes($mes, $anho, $token)
{
    $g = mcp_gastos($mes, $anho, $token);
    return ['mes' => $mes, 'anho' => $anho, 'cantidad' => count($g), 'totalPrevisto' => mcp_suma($g, 'previsto'),
        'totalPagado' => mcp_suma($g, 'pagado'), 'totalFalta' => mcp_suma($g, 'falta'), 'gastos' => $g];
}

function mcp_h_gastos_por_categoria($mes, $anho, $token)
{
    $grupos = [];
    foreach (mcp_gastos($mes, $anho, $token) as $g) {
        $c = $g['categoria'];
        if (!isset($grupos[$c])) $grupos[$c] = ['categoria' => $c, 'gastos' => 0, 'previsto' => 0.0, 'pagado' => 0.0, 'falta' => 0.0];
        $grupos[$c]['gastos']++;
        $grupos[$c]['previsto'] += $g['previsto'];
        $grupos[$c]['pagado'] += $g['pagado'];
        $grupos[$c]['falta'] += $g['falta'];
    }
    $total = array_sum(array_column($grupos, 'pagado'));
    usort($grupos, function ($a, $b) { return $b['pagado'] <=> $a['pagado']; });
    foreach ($grupos as &$c) {
        foreach (['previsto', 'pagado', 'falta'] as $k) $c[$k] = round($c[$k], 2);
        $c['porcentajePagado'] = $total > 0 ? round($c['pagado'] / $total, 4) : 0.0;
    }
    unset($c);
    return ['mes' => $mes, 'anho' => $anho, 'totalPagado' => round($total, 2), 'categorias' => array_values($grupos)];
}

function mcp_h_saldo($mes, $anho, $token)
{
    $p = mcp_tablero($mes, $anho, $token);
    if (empty($p['existe'])) return ['mes' => $mes, 'anho' => $anho, 'existePresupuesto' => false, 'mensaje' => 'No hay presupuesto creado para ese mes.'];
    $r = ['mes' => $mes, 'anho' => $anho, 'existePresupuesto' => true, 'estado' => $p['estado'] ?? null];
    foreach (['valor', 'extras', 'total', 'pagado', 'restante', 'porPagar', 'libre', 'ahorrado', 'gastadoConsumo', 'separadoSaldo',
                 'gastoDiarioDisponible', 'proyeccionCierre', 'valorVencido', 'porcentajeUsado', 'diasRestantes'] as $k) {
        $r[$k] = $p[$k] ?? null;
    }
    return $r;
}

function mcp_h_presupuesto_vs_real($mes, $anho, $token)
{
    $p = mcp_tablero($mes, $anho, $token);
    if (empty($p['existe'])) return ['mes' => $mes, 'anho' => $anho, 'existePresupuesto' => false, 'mensaje' => 'No hay presupuesto creado para ese mes.'];
    $gastos = mcp_gastos($mes, $anho, $token);
    $total = mcp_numero($p['total'] ?? null);
    $previsto = mcp_numero($p['previsto'] ?? null);
    $pagado = mcp_numero($p['pagado'] ?? null);
    $excedidos = [];
    $cats = [];
    foreach ($gastos as $g) {
        if ($g['pagado'] - $g['previsto'] > 0.005) {
            $excedidos[] = ['nombre' => $g['nombre'], 'categoria' => $g['categoria'], 'previsto' => $g['previsto'], 'pagado' => $g['pagado'],
                'exceso' => round($g['pagado'] - $g['previsto'], 2)];
        }
        $c = $g['categoria'];
        if (!isset($cats[$c])) $cats[$c] = ['categoria' => $c, 'previsto' => 0.0, 'pagado' => 0.0];
        $cats[$c]['previsto'] += $g['previsto'];
        $cats[$c]['pagado'] += $g['pagado'];
    }
    usort($excedidos, function ($a, $b) { return $b['exceso'] <=> $a['exceso']; });
    foreach ($cats as &$c) {
        $c['previsto'] = round($c['previsto'], 2);
        $c['pagado'] = round($c['pagado'], 2);
        $c['diferencia'] = round($c['previsto'] - $c['pagado'], 2);
    }
    unset($c);
    $cats = array_values($cats);
    usort($cats, function ($a, $b) { return $a['diferencia'] <=> $b['diferencia']; });
    return ['mes' => $mes, 'anho' => $anho, 'existePresupuesto' => true, 'presupuestoTotal' => $total, 'previstoEnGastos' => $previsto,
        'pagado' => $pagado, 'porPagar' => mcp_numero($p['porPagar'] ?? null), 'proyeccionCierre' => $p['proyeccionCierre'] ?? null,
        'sinPlanear' => round($total - $previsto, 2), 'disponible' => round($total - $pagado, 2), 'pagadoVsPrevisto' => round($pagado - $previsto, 2),
        'porcentajeUsado' => $p['porcentajeUsado'] ?? null, 'gastosExcedidos' => $excedidos, 'categorias' => $cats];
}
