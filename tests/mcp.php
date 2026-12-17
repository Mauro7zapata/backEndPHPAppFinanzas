<?php
// Pruebas del conector MCP remoto (OAuth + herramientas) contra una base DESECHABLE y servidores locales.
// Nunca contra DEV ni PRD: solo 127.0.0.1 y una base cuyo nombre empiece por «aud», con la migración 030.
//
//   APPFINANZAS_CONFIG=cfg.php APPFINANZAS_MCP_CONFIG=mcp.php  php -S 127.0.0.1:8094 -t .
//   APPFINANZAS_CONFIG=cfg.php APPFINANZAS_MCP_CONFIG=mcp.php  php -S 127.0.0.1:8095 -t . tests/mcp_router.php
//   APPFINANZAS_CONFIG=cfg.php APPFINANZAS_MCP_CONFIG=mcp.php  php tests/mcp.php http://127.0.0.1:8094/AppFinanzas http://127.0.0.1:8095/MCP
//
// La prueba ESCRIBE el archivo de APPFINANZAS_MCP_CONFIG (con un secreto de prueba). Sale con código 1 si algo falla.

date_default_timezone_set('America/Bogota');
$api = rtrim($argv[1] ?? '', '/');
$mcp = rtrim($argv[2] ?? '', '/');
foreach ([$api, $mcp] as $u) if (parse_url($u, PHP_URL_HOST) !== '127.0.0.1') { fwrite(STDERR, "Solo se permite 127.0.0.1\n"); exit(2); }
$cfg = require getenv('APPFINANZAS_CONFIG');
$rutaMcp = getenv('APPFINANZAS_MCP_CONFIG');
if (strpos($cfg['host'], '127.0.0.1') !== 0 || strpos($cfg['db'], 'aud') !== 0 || !$rutaMcp) { fwrite(STDERR, "Base local aud* y APPFINANZAS_MCP_CONFIG obligatorios\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$bd = new mysqli($cfg['host'], $cfg['user'], $cfg['password'], $cfg['db'], $cfg['port'] ?? (int)ini_get('mysqli.default_port'));
$bd->set_charset('utf8mb4');
$logDir = sys_get_temp_dir() . '/mcp-prueba-logs-' . getmypid();

$fallos = 0; $total = 0;
function ok($cond, $nombre, $detalle = '') {
    global $fallos, $total;
    $total++;
    if (!$cond) $fallos++;
    echo ($cond ? '  ok    ' : '  FALLA ') . $nombre . ($cond || $detalle === '' ? '' : "\n         $detalle") . "\n";
}
function casi($a, $b) { return is_numeric($a) && is_numeric($b) && abs($a - $b) < 0.006; }
/** Petición HTTP sin seguir redirecciones: [código, cabeceras (minúsculas), cuerpo, json]. */
function http($metodo, $url, $cuerpo = null, $cab = []) {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false]);
    if ($cuerpo !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $cuerpo);
    curl_setopt($c, CURLOPT_HTTPHEADER, $cab);
    $r = (string)curl_exec($c);
    $codigo = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    $tam = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    curl_close($c);
    $cabeceras = [];
    foreach (explode("\r\n", substr($r, 0, $tam)) as $l) {
        if (strpos($l, ':') !== false) { [$k, $v] = explode(':', $l, 2); $cabeceras[strtolower(trim($k))][] = trim($v); }
    }
    $texto = substr($r, $tam);
    return [$codigo, $cabeceras, $texto, json_decode($texto, true)];
}
function form($url, $datos, $cab = []) { return http('POST', $url, http_build_query($datos), array_merge(['Content-Type: application/x-www-form-urlencoded'], $cab)); }
function b64url($b) { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
function escribirConfig($cambios = []) {
    global $rutaMcp, $mcp, $api, $uid, $logDir;
    $c = $cambios + ['activo' => true, 'url_base' => $mcp, 'api_interna' => $api, 'usuarios_permitidos' => [$uid], 'cliente_id' => 'cliente-prueba',
        'cliente_secreto_hash' => hash('sha256', 'secreto-de-prueba'), 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'log_dir' => $logDir];
    file_put_contents($rutaMcp, '<?php return ' . var_export($c, true) . ';');
}
$REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
$SECRETO = 'secreto-de-prueba';
$clienteOk = ['client_id' => 'cliente-prueba', 'client_secret' => $SECRETO];

/** Flujo de autorización completo: devuelve [code, verifier]. */
function autorizar($correo, $clave, $estado = 'estado-1') {
    global $mcp, $REDIRECT;
    $verificador = b64url(random_bytes(40));
    $q = ['response_type' => 'code', 'client_id' => 'cliente-prueba', 'redirect_uri' => $REDIRECT, 'state' => $estado,
        'code_challenge' => b64url(hash('sha256', $verificador, true)), 'code_challenge_method' => 'S256', 'resource' => "$mcp/mcp", 'scope' => 'presupuesto.leer'];
    [$c, $h, $html] = http('GET', "$mcp/authorize?" . http_build_query($q));
    preg_match('/mcp_csrf=([0-9a-f]+)/', implode(';', $h['set-cookie'] ?? []), $m);
    preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $m2);
    [$c2, $h2, $html2] = form("$mcp/authorize", $q + ['csrf' => $m2[1] ?? '', 'correo' => $correo, 'clave' => $clave, 'decision' => 'permitir'], ['Cookie: mcp_csrf=' . ($m[1] ?? '')]);
    $loc = $h2['location'][0] ?? '';
    parse_str((string)parse_url($loc, PHP_URL_QUERY), $vuelta);
    return [$vuelta['code'] ?? null, $verificador, $c2, $html2, $vuelta, $c, $html];
}
function tokens($code, $verificador) {
    global $mcp, $REDIRECT, $clienteOk;
    return form("$mcp/token", $clienteOk + ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $REDIRECT, 'code_verifier' => $verificador, 'resource' => "$mcp/mcp"]);
}
function rpc($token, $metodo, $params = [], $id = 1) {
    global $mcp;
    $cuerpo = ['jsonrpc' => '2.0', 'method' => $metodo, 'params' => $params];
    if ($id !== null) $cuerpo['id'] = $id;
    return http('POST', "$mcp/mcp", json_encode($cuerpo), ['Content-Type: application/json', 'Accept: application/json, text/event-stream', "Authorization: Bearer $token"]);
}
function herramienta($token, $nombre, $args = []) { return rpc($token, 'tools/call', ['name' => $nombre, 'arguments' => (object)$args])[3]['result'] ?? null; }
function apiGet($ruta, $token) { global $api; return http('GET', "$api/$ruta", null, ["Authorization: Bearer $token"]); }

// ------------------------------------------------------------------ Datos de prueba (usuario nuevo con presupuesto)
$bd->query("DELETE FROM intentos_acceso WHERE Clave IN ('mcp-cliente', '127.0.0.1')");
$correo = 'aud-mcp-' . bin2hex(random_bytes(4)) . '@example.com';
$clave = bin2hex(random_bytes(6)) . 'a1';
[, , , $r] = http('POST', "$api/Auth/Registro.php", json_encode(['correo' => $correo, 'clave' => $clave, 'nombre' => 'Prueba MCP']), ['Content-Type: application/json']);
$tApp = $r['accessToken'] ?? null;
if (!$tApp) { fwrite(STDERR, "No se pudo registrar el usuario\n"); exit(2); }
$uid = (int)$bd->query("SELECT IdUsuario FROM usuarios WHERE Correo = '$correo'")->fetch_row()[0];
$M = (int)date('n'); $A = (int)date('Y'); $hoy = date('Y-m-d');
$bd->query("INSERT INTO presupuestos (ValorPresupuesto, ExtrasMes, Anho, Mes, IdUsuario) VALUES (2000000, 0, $A, $M, $uid)");
$estPend = (int)$bd->query("SELECT idEstado FROM estados WHERE IdUsuario = $uid AND TipoEstado = 'Gastos' AND NombreEstado = 'Pendiente'")->fetch_row()[0];
$cat = (int)$bd->query("SELECT MIN(idCategoriaGastos) FROM categoriagastos WHERE IdUsuario = $uid")->fetch_row()[0];
foreach ([['Mercado', 500000, 620000], ['Internet', 120000, 0], ['Arriendo', 900000, 900000]] as [$n, $prev, $pag]) {
    form("$api/Presupuesto/Gastos.php", ['accion' => 'insertar', 'NombreGasto' => $n, 'CostoPrevisto' => $prev, 'CostoReal' => 0, 'FechaLimite' => date('Y-m-d', strtotime('+20 days')),
        'Mes' => $M, 'Anho' => $A, 'Observaciones' => '', 'IdEstado' => $estPend, 'IdCategoria' => $cat, 'FechaPago' => ''], ["Authorization: Bearer $tApp"]);
    $idG = (int)$bd->query("SELECT MAX(g.idGastos) FROM gastos g JOIN presupuestos p ON p.idPresupuesto = g.idPresupuesto WHERE p.IdUsuario = $uid")->fetch_row()[0];
    if ($pag > 0) http('POST', "$api/Presupuesto/Movimientos.php", json_encode(['accion' => 'crear', 'tipoMovimiento' => 'Gasto', 'valorMovimiento' => $pag, 'nombreGasto' => $n,
        'observacionMovimiento' => '', 'fechaMovimiento' => $hoy, 'idGasto' => $idG]), ['Content-Type: application/json', "Authorization: Bearer $tApp"]);
}
escribirConfig();

echo "1. Metadatos y descubrimiento\n";
[$c, , , $j] = http('GET', "$mcp/.well-known/oauth-protected-resource");
ok($c === 200 && ($j['resource'] ?? '') === "$mcp/mcp" && ($j['authorization_servers'][0] ?? '') === $mcp, 'metadatos del recurso (RFC 9728)');
[$c, , , $j] = http('GET', "$mcp/.well-known/oauth-authorization-server");
ok($c === 200 && ($j['issuer'] ?? '') === $mcp && ($j['code_challenge_methods_supported'] ?? []) === ['S256'] && ($j['token_endpoint'] ?? '') === "$mcp/token", 'metadatos del servidor de autorización (RFC 8414)');
[$c, , , $j2] = http('GET', "$mcp/.well-known/openid-configuration");
ok($c === 200 && $j2 === $j, 'también en /.well-known/openid-configuration (issuer con ruta)');
[$c, $h] = http('POST', "$mcp/mcp", json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize']), ['Content-Type: application/json']);
ok($c === 401 && strpos($h['www-authenticate'][0] ?? '', 'resource_metadata="' . $mcp . '/.well-known/oauth-protected-resource"') !== false, 'sin token: 401 con resource_metadata');
[$c] = http('GET', "$mcp/lib/acceso.php");
ok($c === 403, 'lib/ no se sirve');

echo "2. Autorización\n";
[$c, $h, $html] = http('GET', "$mcp/authorize?" . http_build_query(['response_type' => 'code', 'client_id' => 'cliente-prueba', 'redirect_uri' => 'https://atacante.example/cb', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']));
ok($c === 400 && empty($h['location']), 'redirect_uri desconocido: error sin redirigir');
[$c, $h] = http('GET', "$mcp/authorize?" . http_build_query(['response_type' => 'code', 'client_id' => 'cliente-prueba', 'redirect_uri' => $REDIRECT, 'state' => 's']));
ok($c === 302 && strpos($h['location'][0] ?? '', 'error=invalid_request') !== false, 'sin PKCE: vuelve a Claude con invalid_request');
[, $verif, $c2, $html2, , $c1, $html1] = autorizar($correo, 'clave-equivocada');
ok($c1 === 200 && strpos($html1, 'Permitir solo lectura') !== false, 'muestra la página de inicio de sesión');
ok($c2 === 400 && strpos($html2, 'Correo o contraseña incorrectos') !== false, 'contraseña equivocada: no da código');
escribirConfig(['usuarios_permitidos' => []]);
[$code, , $c2, $html2] = autorizar($correo, $clave);
ok($code === null && strpos($html2, 'no tiene acceso') !== false, 'usuario fuera de la lista: no da código');
escribirConfig();
[$q] = [['response_type' => 'code', 'client_id' => 'cliente-prueba', 'redirect_uri' => $REDIRECT, 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']];
[$c, , $html] = form("$mcp/authorize", $q + ['csrf' => 'falso', 'correo' => $correo, 'clave' => $clave, 'decision' => 'permitir'], ['Cookie: mcp_csrf=otro']);
ok($c === 400 && strpos($html, 'venció') !== false, 'sin la cookie CSRF correcta: no acepta');
[$code, $verif, $c2, , $vuelta] = autorizar($correo, $clave, 'estado-xyz');
ok($c2 === 302 && $code && ($vuelta['state'] ?? '') === 'estado-xyz' && ($vuelta['iss'] ?? '') === $mcp, 'contraseña correcta: vuelve a Claude con code, state e iss');

echo "3. Tokens\n";
[$c, , , $j] = form("$mcp/token", ['client_id' => 'cliente-prueba', 'client_secret' => 'otro', 'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $REDIRECT, 'code_verifier' => $verif]);
ok($c === 401 && ($j['error'] ?? '') === 'invalid_client', 'secreto del cliente equivocado: invalid_client');
[$codeMal, $verifMal] = autorizar($correo, $clave);
[$c, , , $j] = tokens($codeMal, b64url(random_bytes(40)));
ok($c === 400 && ($j['error'] ?? '') === 'invalid_grant', 'code_verifier equivocado (PKCE): invalid_grant');
[$c, , , $j] = form("$mcp/token", ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $REDIRECT, 'code_verifier' => $verif],
    ['Authorization: Basic ' . base64_encode('cliente-prueba:' . $SECRETO)]);
$acceso = $j['access_token'] ?? ''; $renov = $j['refresh_token'] ?? '';
ok($c === 200 && strpos($acceso, 'mcp_') === 0 && strpos($renov, 'mcpr_') === 0 && ($j['expires_in'] ?? 0) === 3600 && ($j['token_type'] ?? '') === 'Bearer', 'código correcto (cliente por Basic): tokens mcp_ y mcpr_');
ok((int)$bd->query("SELECT COUNT(*) FROM mcp_tokens WHERE TokenHash IN ('" . $bd->real_escape_string($acceso) . "', '" . $bd->real_escape_string($renov) . "')")->fetch_row()[0] === 0
    && (int)$bd->query("SELECT COUNT(*) FROM mcp_tokens WHERE TokenHash = '" . hash('sha256', $acceso) . "'")->fetch_row()[0] === 1, 'en la base solo queda el hash de los tokens');
ok(rpc($acceso, 'ping')[0] === 200, 'el token sirve');
[$c, , , $j] = tokens($code, $verif);
ok($c === 400 && ($j['error'] ?? '') === 'invalid_grant', 'código reutilizado: invalid_grant');
ok(rpc($acceso, 'ping')[0] === 401, 'y los tokens que ya dio ese código quedan revocados');

[$code, $verif] = autorizar($correo, $clave);
[, , , $j] = tokens($code, $verif);
$acceso = $j['access_token'] ?? ''; $renov = $j['refresh_token'] ?? '';

echo "4. Protocolo MCP\n";
[$c, , , $j] = rpc($acceso, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'prueba', 'version' => '1']]);
ok($c === 200 && ($j['result']['protocolVersion'] ?? '') === '2025-06-18' && isset($j['result']['capabilities']['tools']), 'initialize negocia la versión');
[$c, , $texto] = rpc($acceso, 'notifications/initialized', [], null);
ok($c === 202 && $texto === '', 'una notificación responde 202 sin cuerpo');
[, , , $j] = rpc($acceso, 'tools/list');
$nombres = array_column($j['result']['tools'] ?? [], 'name');
ok($nombres === ['gastos_por_mes', 'gastos_por_categoria', 'saldo', 'presupuesto_vs_real'], 'tools/list: las 4 herramientas');
ok(count(array_filter($j['result']['tools'] ?? [], function ($t) { return ($t['annotations']['readOnlyHint'] ?? false) === true && ($t['annotations']['destructiveHint'] ?? true) === false; })) === 4, 'todas marcadas de solo lectura');
[, , , $j] = rpc($acceso, 'resources/list');
ok(($j['error']['code'] ?? 0) === -32601, 'métodos no admitidos: -32601');
[$c] = http('GET', "$mcp/mcp", null, ["Authorization: Bearer $acceso"]);
ok($c === 405, 'GET en /mcp: 405 (sin SSE)');
[$c] = http('POST', "$mcp/mcp", '{}', ['Content-Type: application/json', "Authorization: Bearer $acceso", 'Origin: https://atacante.example']);
ok($c === 403, 'Origin ajeno: 403');

echo "5. Herramientas (mismas cifras que la API)\n";
$tablero = apiGet("Inicio/Dashboard.php?mes=$M&anho=$A", $tApp)[3]['presupuesto'] ?? [];
$gm = herramienta($acceso, 'gastos_por_mes');
ok(($gm['isError'] ?? true) === false && ($gm['structuredContent']['cantidad'] ?? 0) === 3, 'gastos_por_mes: 3 gastos del mes actual');
$s = $gm['structuredContent'] ?? [];
ok(casi($s['totalPrevisto'] ?? null, 1520000) && casi($s['totalPagado'] ?? null, 1520000) && casi($s['totalFalta'] ?? null, 120000), 'totales: previsto 1.520.000, pagado 1.520.000, falta 120.000');
$campos = array_keys($s['gastos'][0] ?? []);
ok($campos === ['id', 'nombre', 'categoria', 'estado', 'previsto', 'pagado', 'falta'], 'cada gasto solo trae id, nombre, categoría, estado, previsto, pagado y falta');
$gc = herramienta($acceso, 'gastos_por_categoria', ['mes' => $M, 'anho' => $A])['structuredContent'] ?? [];
ok(casi($gc['totalPagado'] ?? null, 1520000) && count($gc['categorias'] ?? []) === 1 && casi($gc['categorias'][0]['porcentajePagado'] ?? null, 1), 'gastos_por_categoria agrupa y calcula el porcentaje');
$sa = herramienta($acceso, 'saldo')['structuredContent'] ?? [];
ok(($sa['existePresupuesto'] ?? false) && casi($sa['restante'] ?? null, $tablero['restante'] ?? -1) && casi($sa['pagado'] ?? null, $tablero['pagado'] ?? -1), 'saldo: mismas cifras que la pantalla de Inicio');
ok(!array_key_exists('deudas', $sa), 'saldo no expone deudas');
$pv = herramienta($acceso, 'presupuesto_vs_real')['structuredContent'] ?? [];
ok(($pv['gastosExcedidos'][0]['nombre'] ?? '') === 'Mercado' && casi($pv['gastosExcedidos'][0]['exceso'] ?? null, 120000), 'presupuesto_vs_real: Mercado se pasó 120.000');
$vacio = herramienta($acceso, 'saldo', ['mes' => $M, 'anho' => 2001])['structuredContent'] ?? [];
ok(($vacio['existePresupuesto'] ?? true) === false, 'mes sin presupuesto: lo dice sin error');
$mal = herramienta($acceso, 'saldo', ['mes' => 13]);
ok(($mal['isError'] ?? false) === true, 'mes 13: error de la herramienta');
$mal = herramienta($acceso, 'saldo', ['correo' => 'x']);
ok(($mal['isError'] ?? false) === true, 'parámetros desconocidos: error');

echo "6. El token del conector en la API: solo lectura de Dashboard y Gastos\n";
ok(apiGet("Inicio/Dashboard.php?mes=$M&anho=$A", $acceso)[0] === 200, 'GET Inicio/Dashboard.php: 200');
ok(apiGet("Presupuesto/Gastos.php?mes=$M&anho=$A&detalle=completo", $acceso)[0] === 200, 'GET Presupuesto/Gastos.php: 200');
ok(apiGet("Deudas/Deudas.php", $acceso)[0] === 403, 'GET Deudas/Deudas.php: 403');
ok(apiGet("Presupuesto/Movimientos.php?mes=$M&anho=$A", $acceso)[0] === 403, 'GET Presupuesto/Movimientos.php: 403');
ok(apiGet("Configuracion/Exportar.php", $acceso)[0] === 403, 'GET Configuracion/Exportar.php: 403');
$antes = (int)$bd->query("SELECT COUNT(*) FROM gastos g JOIN presupuestos p ON p.idPresupuesto = g.idPresupuesto WHERE p.IdUsuario = $uid")->fetch_row()[0];
[$c] = form("$api/Presupuesto/Gastos.php", ['accion' => 'insertar', 'NombreGasto' => 'Intruso', 'CostoPrevisto' => 1, 'Mes' => $M, 'Anho' => $A], ["Authorization: Bearer $acceso"]);
$despues = (int)$bd->query("SELECT COUNT(*) FROM gastos g JOIN presupuestos p ON p.idPresupuesto = g.idPresupuesto WHERE p.IdUsuario = $uid")->fetch_row()[0];
ok($c === 403 && $antes === $despues, 'POST a Gastos.php con el token del conector: 403 y no crea nada');
ok(apiGet("Inicio/Dashboard.php?mes=$M&anho=$A", 'mcp_' . str_repeat('0', 64))[0] === 401, 'token del conector inventado: 401');

echo "7. Renovación\n";
[$c, , , $j] = form("$mcp/token", $clienteOk + ['grant_type' => 'refresh_token', 'refresh_token' => $renov]);
$acceso2 = $j['access_token'] ?? ''; $renov2 = $j['refresh_token'] ?? '';
ok($c === 200 && $acceso2 !== '' && $renov2 !== $renov, 'renovar da tokens nuevos (rota el de renovación)');
ok(rpc($acceso, 'ping')[0] === 401 && rpc($acceso2, 'ping')[0] === 200, 'el acceso anterior deja de servir; el nuevo sirve');
[$c, , , $j] = form("$mcp/token", $clienteOk + ['grant_type' => 'refresh_token', 'refresh_token' => $renov]);
ok($c === 400 && ($j['error'] ?? '') === 'invalid_grant', 'renovación reutilizada: invalid_grant');
ok(rpc($acceso2, 'ping')[0] === 401, 'y se revoca toda la familia (también el acceso nuevo)');
[$c, , , $j] = form("$mcp/token", $clienteOk + ['grant_type' => 'refresh_token', 'refresh_token' => $renov2]);
ok($c === 400, 'el último de renovación de la familia revocada tampoco sirve');

echo "8. Apagado y guardas\n";
[$code, $verif] = autorizar($correo, $clave);
$acceso3 = tokens($code, $verif)[3]['access_token'] ?? '';
escribirConfig(['activo' => false]);
ok(rpc($acceso3, 'ping')[0] === 401 && apiGet("Inicio/Dashboard.php?mes=$M&anho=$A", $acceso3)[0] === 401, "con 'activo' => false ningún token sirve (MCP ni API)");
escribirConfig(['usuarios_permitidos' => []]);
ok(rpc($acceso3, 'ping')[0] === 401, 'si el usuario sale de la lista, su token deja de servir');
escribirConfig(['url_base' => 'https://ejemplo.com/PRD/BackEnd_PresupuestosApp/MCP']);
ok(http('GET', "$mcp/.well-known/oauth-authorization-server")[0] === 503, 'url_base de PRD: el conector no arranca');
escribirConfig();

echo "9. Logs\n";
$log = implode('', array_map('file_get_contents', glob("$logDir/mcp-*.log") ?: []));
ok($log !== '' && preg_match('/^\(\d\d\/\d\d\/\d{4} \d\d:\d\d:\d\d\) Tarea: PHP-\w+ \| /m', $log) === 1, 'formato «(dd/mm/aaaa HH:MM:SS) Tarea: PHP-<archivo> | …»');
ok(strpos($log, 'mcp_') === false && strpos($log, 'mcpr_') === false && strpos($log, $clave) === false && strpos($log, $SECRETO) === false && strpos($log, $correo) === false, 'sin tokens, contraseñas, secreto ni correo');
array_map('unlink', glob("$logDir/*") ?: []); @rmdir($logDir);

echo "\n$total pruebas, $fallos fallas\n";
exit($fallos ? 1 : 0);
