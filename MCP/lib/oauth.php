<?php
/**
 * OAuth 2.1 del conector: metadatos (RFC 9728 y RFC 8414), autorización con la cuenta de AppFinanzas y tokens.
 *  - Un solo cliente, registrado en la configuración (cliente_id + hash del secreto). No hay registro dinámico.
 *  - PKCE S256 obligatorio; códigos de un solo uso que vencen en 5 minutos; redirect_uri exacto de la lista.
 *  - Acceso mcp_… (1 hora) y renovación mcpr_… (30 días) que rota en cada uso; si se reutiliza uno ya usado, se
 *    revoca toda la familia. En la base solo queda el hash SHA-256.
 */

const MCP_CODIGO_SEGUNDOS = 300;
const MCP_ACCESO_SEGUNDOS = 3600;
const MCP_RENOVACION_SEGUNDOS = 30 * 86400;

function mcp_metadatos_recurso()
{
    mcp_json(200, [
        'resource' => mcp_url_recurso(),
        'authorization_servers' => [mcp_url_base()],
        'scopes_supported' => [MCP_ALCANCE],
        'bearer_methods_supported' => ['header'],
        'resource_name' => 'AppFinanzas DEV (solo lectura)',
    ]);
}

function mcp_metadatos_autorizacion()
{
    $b = mcp_url_base();
    mcp_json(200, [
        'issuer' => $b,
        'authorization_endpoint' => $b . '/authorize',
        'token_endpoint' => $b . '/token',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'],
        'scopes_supported' => [MCP_ALCANCE],
        'authorization_response_iss_parameter_supported' => true,
    ]);
}

// ------------------------------------------------------------------------------------------- Autorización

function mcp_redirect_permitido($uri)
{
    return in_array((string)$uri, (array)(mcp_config()['redirect_uris'] ?? []), true);
}

function mcp_cliente_valido($id)
{
    $esperado = (string)(mcp_config()['cliente_id'] ?? '');
    return $esperado !== '' && hash_equals($esperado, (string)$id);
}

/** El recurso pedido (si viene) debe ser este servidor. */
function mcp_recurso_valido($recurso)
{
    return $recurso === null || $recurso === '' || rtrim((string)$recurso, '/') === rtrim(mcp_url_recurso(), '/');
}

function mcp_volver_con_error($redirect, $estado, $error, $descripcion)
{
    $q = ['error' => $error, 'error_description' => $descripcion, 'iss' => mcp_url_base()];
    if ($estado !== '') $q['state'] = $estado;
    header('Cache-Control: no-store');
    header('Location: ' . $redirect . (strpos($redirect, '?') === false ? '?' : '&') . http_build_query($q), true, 302);
    exit;
}

function mcp_autorizar($mysql)
{
    $p = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
    $cliente = (string)($p['client_id'] ?? '');
    $redirect = (string)($p['redirect_uri'] ?? '');
    $estado = substr((string)($p['state'] ?? ''), 0, 500);
    // Con un cliente o un redirect_uri desconocidos no se redirige a ninguna parte.
    if (!mcp_cliente_valido($cliente) || !mcp_redirect_permitido($redirect)) {
        mcp_log('oauth', 'Autorización rechazada: cliente o redirect_uri no registrados');
        mcp_pagina(400, 'No se puede conectar', '<p>Esta solicitud no viene de un cliente autorizado.</p>');
    }
    if (!mcp_activo()) mcp_volver_con_error($redirect, $estado, 'access_denied', 'El conector está apagado');
    if (($p['response_type'] ?? '') !== 'code') mcp_volver_con_error($redirect, $estado, 'unsupported_response_type', 'Solo se admite code');
    $desafio = (string)($p['code_challenge'] ?? '');
    if (($p['code_challenge_method'] ?? '') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $desafio)) {
        mcp_volver_con_error($redirect, $estado, 'invalid_request', 'Falta PKCE (code_challenge con S256)');
    }
    if (!mcp_recurso_valido($p['resource'] ?? null)) mcp_volver_con_error($redirect, $estado, 'invalid_target', 'Recurso desconocido');

    $ocultos = ['client_id' => $cliente, 'redirect_uri' => $redirect, 'state' => $estado, 'response_type' => 'code',
        'code_challenge' => $desafio, 'code_challenge_method' => 'S256', 'resource' => (string)($p['resource'] ?? ''), 'scope' => MCP_ALCANCE];

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') mcp_formulario($ocultos, '');

    // Protección CSRF: el valor del formulario debe coincidir con la cookie que puso la página.
    $csrf = (string)($_POST['csrf'] ?? '');
    if ($csrf === '' || !hash_equals((string)($_COOKIE['mcp_csrf'] ?? ''), $csrf)) mcp_formulario($ocultos, 'La página venció. Vuelve a intentarlo.');
    if (($_POST['decision'] ?? '') !== 'permitir') {
        mcp_log('oauth', 'La persona no permitió el acceso');
        mcp_volver_con_error($redirect, $estado, 'access_denied', 'Acceso no permitido');
    }

    // Mismo inicio de sesión que Auth/Login.php (límite de intentos y tiempo constante), sin crear sesiones de la app.
    $correo = authNormalizarCorreo($_POST['correo'] ?? '');
    $clave = (string)($_POST['clave'] ?? '');
    if ($correo === '' || $clave === '' || strlen($clave) > 1024) mcp_formulario($ocultos, 'Escribe tu correo y contraseña.');
    if (authIntentos($correo, 'correo', 15) >= 5 || authIntentos(authIp(), 'ip', 15) >= 30) {
        mcp_formulario($ocultos, 'Demasiados intentos. Espera unos minutos.');
    }
    $u = authBuscarPorCorreo($correo);
    $hashBase = ($u && !empty($u['ClaveHash'])) ? $u['ClaveHash'] : '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    $ok = password_verify($clave, $hashBase) && $u && !empty($u['ClaveHash']) && (int)$u['Activo'] === 1;
    if (!$ok) {
        authFalloIntento($correo);
        mcp_log('oauth', 'Inicio de sesión fallido en la autorización');
        mcp_formulario($ocultos, 'Correo o contraseña incorrectos.');
    }
    authLimpiarIntentos($correo, 'correo');
    $uid = (int)$u['IdUsuario'];
    if (!mcp_usuario_permitido($uid)) {
        mcp_log('oauth', "Usuario $uid sin permiso para el conector");
        mcp_formulario($ocultos, 'Esta cuenta no tiene acceso al conector.');
    }

    $codigo = bin2hex(random_bytes(32));
    $hash = hash('sha256', $codigo);
    $familia = bin2hex(random_bytes(16));
    $alcance = MCP_ALCANCE;
    $q = $mysql->prepare("INSERT INTO mcp_codigos (CodigoHash, Familia, IdUsuario, ClienteId, RedirectUri, Desafio, Alcance, Expira)
                          VALUES (?, ?, ?, ?, ?, ?, ?, NOW() + INTERVAL " . MCP_CODIGO_SEGUNDOS . " SECOND)");
    $q->bind_param('ssissss', $hash, $familia, $uid, $cliente, $redirect, $desafio, $alcance);
    $q->execute();
    $q->close();
    mcp_log('oauth', "Autorización concedida al usuario $uid (familia " . substr($familia, 0, 8) . '…)');
    setcookie('mcp_csrf', '', ['expires' => time() - 3600, 'path' => mcp_ruta_cookie(), 'secure' => mcp_https(), 'httponly' => true, 'samesite' => 'Strict']);
    $q = ['code' => $codigo, 'iss' => mcp_url_base()];
    if ($estado !== '') $q['state'] = $estado;
    header('Cache-Control: no-store');
    header('Location: ' . $redirect . (strpos($redirect, '?') === false ? '?' : '&') . http_build_query($q), true, 302);
    exit;
}

function mcp_https() { return parse_url(mcp_url_base(), PHP_URL_SCHEME) === 'https'; }
function mcp_ruta_cookie() { return (string)parse_url(mcp_url_base(), PHP_URL_PATH) . '/'; }

function mcp_formulario($ocultos, $error)
{
    $csrf = bin2hex(random_bytes(16));
    setcookie('mcp_csrf', $csrf, ['expires' => time() + 900, 'path' => mcp_ruta_cookie(), 'secure' => mcp_https(), 'httponly' => true, 'samesite' => 'Strict']);
    $h = function ($t) { return htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); };
    $campos = '';
    foreach ($ocultos as $k => $v) $campos .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">';
    $aviso = $error !== '' ? '<p class="error">' . $h($error) . '</p>' : '';
    mcp_pagina($error !== '' ? 400 : 200, 'Conectar Claude con AppFinanzas', $aviso . '
<p>Claude podrá <b>leer</b> tu presupuesto de AppFinanzas (ambiente DEV): gastos del mes, categorías, saldo y presupuesto frente a lo real.
No podrá crear, cambiar ni borrar nada.</p>
<form method="post" action="' . $h(mcp_url_base() . '/authorize') . '">' . $campos . '
<input type="hidden" name="csrf" value="' . $h($csrf) . '">
<label>Correo<input type="email" name="correo" autocomplete="username" required></label>
<label>Contraseña<input type="password" name="clave" autocomplete="current-password" required></label>
<button type="submit" name="decision" value="permitir">Permitir solo lectura</button>
<button type="submit" name="decision" value="negar" class="sec" formnovalidate>Cancelar</button>
</form>');
}

function mcp_pagina($codigo, $titulo, $cuerpo)
{
    $destinos = '';
    foreach ((array)(mcp_config()['redirect_uris'] ?? []) as $r) {
        $o = parse_url((string)$r);
        if (!empty($o['scheme']) && !empty($o['host'])) $destinos .= ' ' . $o['scheme'] . '://' . $o['host'];
    }
    http_response_code($codigo);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'$destinos; frame-ancestors 'none'; base-uri 'none'");
    $t = htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8');
    echo "<!DOCTYPE html><html lang=\"es\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>$t</title>
<style>body{font-family:system-ui,sans-serif;background:#f4f6f8;margin:0;padding:24px;color:#1d2733}main{max-width:420px;margin:40px auto;background:#fff;border-radius:12px;padding:24px;box-shadow:0 2px 10px rgba(0,0,0,.08)}
h1{font-size:20px;margin:0 0 12px}label{display:block;margin:14px 0 4px;font-size:14px}input[type=email],input[type=password]{width:100%;box-sizing:border-box;padding:10px;border:1px solid #c9d1da;border-radius:8px;font-size:16px;margin-top:4px}
button{margin-top:18px;width:100%;padding:12px;border:0;border-radius:8px;background:#1565c0;color:#fff;font-size:16px}button.sec{background:#e3e8ee;color:#1d2733;margin-top:8px}.error{color:#b3261e;font-weight:600}p{line-height:1.45}</style>
</head><body><main><h1>$t</h1>$cuerpo</main></body></html>";
    exit;
}

// ------------------------------------------------------------------------------------------- Tokens

function mcp_error_token($codigo, $error, $descripcion)
{
    mcp_json($codigo, ['error' => $error, 'error_description' => $descripcion], $codigo === 401 ? ['WWW-Authenticate: Basic realm="appfinanzas-mcp"'] : []);
}

/** Cliente del token: Basic o client_secret_post. Limita los intentos fallidos. */
function mcp_autenticar_cliente()
{
    $id = (string)($_POST['client_id'] ?? '');
    $secreto = (string)($_POST['client_secret'] ?? '');
    $auth = mcp_cabecera('Authorization');
    if (stripos($auth, 'Basic ') === 0) {
        $partes = explode(':', (string)base64_decode(substr($auth, 6), true), 2);
        if (count($partes) === 2) { $id = urldecode($partes[0]); $secreto = urldecode($partes[1]); }
    }
    if (authIntentos('mcp-cliente', 'cliente', 15) >= 10 || authIntentos(authIp(), 'ip', 15) >= 30) {
        mcp_error_token(429, 'slow_down', 'Demasiados intentos. Espera unos minutos.');
    }
    $hashEsperado = strtolower((string)(mcp_config()['cliente_secreto_hash'] ?? ''));
    if (!mcp_cliente_valido($id) || strlen($hashEsperado) !== 64 || !hash_equals($hashEsperado, hash('sha256', $secreto))) {
        authAnotarIntento('mcp-cliente', 'cliente');
        authAnotarIntento(authIp(), 'ip');
        mcp_log('oauth', 'Token rechazado: credenciales del cliente no válidas');
        mcp_error_token(401, 'invalid_client', 'Cliente no válido');
    }
    return $id;
}

function mcp_emitir_tokens($mysql, $uid, $cliente, $familia)
{
    $acceso = 'mcp_' . bin2hex(random_bytes(32));
    $renovacion = 'mcpr_' . bin2hex(random_bytes(32));
    $alcance = MCP_ALCANCE;
    $q = $mysql->prepare("INSERT INTO mcp_tokens (TokenHash, Tipo, Familia, IdUsuario, ClienteId, Alcance, Expira)
                          VALUES (?, 'acceso', ?, ?, ?, ?, NOW() + INTERVAL " . MCP_ACCESO_SEGUNDOS . " SECOND),
                                 (?, 'renovacion', ?, ?, ?, ?, NOW() + INTERVAL " . MCP_RENOVACION_SEGUNDOS . " SECOND)");
    $hA = hash('sha256', $acceso);
    $hR = hash('sha256', $renovacion);
    $q->bind_param('ssissssiss', $hA, $familia, $uid, $cliente, $alcance, $hR, $familia, $uid, $cliente, $alcance);
    $q->execute();
    $q->close();
    if (random_int(1, 20) === 1) {
        $mysql->query("DELETE FROM mcp_codigos WHERE Expira < NOW() - INTERVAL 1 DAY");
        $mysql->query("DELETE FROM mcp_tokens WHERE Expira < NOW() - INTERVAL 1 DAY");
    }
    mcp_json(200, ['access_token' => $acceso, 'token_type' => 'Bearer', 'expires_in' => MCP_ACCESO_SEGUNDOS,
        'refresh_token' => $renovacion, 'scope' => $alcance], ['Pragma: no-cache']);
}

function mcp_revocar_familia($mysql, $familia)
{
    $q = $mysql->prepare("UPDATE mcp_tokens SET Revocado = 1 WHERE Familia = ?");
    $q->bind_param('s', $familia);
    $q->execute();
    $q->close();
}

function mcp_token($mysql)
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') mcp_error_token(405, 'invalid_request', 'Usa POST');
    if (!mcp_activo()) mcp_error_token(400, 'invalid_grant', 'El conector está apagado');
    $cliente = mcp_autenticar_cliente();
    $tipo = (string)($_POST['grant_type'] ?? '');

    if ($tipo === 'authorization_code') {
        $hash = hash('sha256', (string)($_POST['code'] ?? ''));
        $q = $mysql->prepare("SELECT IdCodigo, Familia, IdUsuario, ClienteId, RedirectUri, Desafio, Usado, Expira > NOW() AS Vigente
                              FROM mcp_codigos WHERE CodigoHash = ? LIMIT 1");
        $q->bind_param('s', $hash);
        $q->execute();
        $c = $q->get_result()->fetch_assoc();
        $q->close();
        if (!$c) mcp_error_token(400, 'invalid_grant', 'Código no válido');
        $q = $mysql->prepare("UPDATE mcp_codigos SET Usado = 1 WHERE IdCodigo = ? AND Usado = 0");
        $q->bind_param('i', $c['IdCodigo']);
        $q->execute();
        $tomado = $q->affected_rows === 1;
        $q->close();
        if (!$tomado) {
            // Un código usado dos veces: alguien lo copió. Se anulan los tokens que ya dio.
            mcp_revocar_familia($mysql, $c['Familia']);
            mcp_log('oauth', 'Código reutilizado: se revocó su familia ' . substr($c['Familia'], 0, 8) . '…');
            mcp_error_token(400, 'invalid_grant', 'Código ya usado');
        }
        if (!(int)$c['Vigente'] || !hash_equals($c['ClienteId'], $cliente)) mcp_error_token(400, 'invalid_grant', 'Código vencido o de otro cliente');
        if ((string)($_POST['redirect_uri'] ?? '') !== $c['RedirectUri']) mcp_error_token(400, 'invalid_grant', 'redirect_uri no coincide');
        if (!mcp_recurso_valido($_POST['resource'] ?? null)) mcp_error_token(400, 'invalid_target', 'Recurso desconocido');
        $verificador = (string)($_POST['code_verifier'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verificador) || !hash_equals($c['Desafio'], mcp_base64url(hash('sha256', $verificador, true)))) {
            mcp_error_token(400, 'invalid_grant', 'PKCE no coincide');
        }
        $uid = (int)$c['IdUsuario'];
        if (!mcp_usuario_permitido($uid)) mcp_error_token(400, 'invalid_grant', 'Usuario sin acceso');
        mcp_log('oauth', "Tokens emitidos al usuario $uid");
        mcp_emitir_tokens($mysql, $uid, $cliente, $c['Familia']);
    }

    if ($tipo === 'refresh_token') {
        $hash = hash('sha256', (string)($_POST['refresh_token'] ?? ''));
        $q = $mysql->prepare("SELECT t.IdToken, t.Familia, t.IdUsuario, t.ClienteId, t.Usado, t.Revocado, t.Expira > NOW() AS Vigente, u.Activo
                              FROM mcp_tokens t INNER JOIN usuarios u ON u.IdUsuario = t.IdUsuario
                              WHERE t.TokenHash = ? AND t.Tipo = 'renovacion' LIMIT 1");
        $q->bind_param('s', $hash);
        $q->execute();
        $t = $q->get_result()->fetch_assoc();
        $q->close();
        if (!$t || (int)$t['Revocado']) mcp_error_token(400, 'invalid_grant', 'Token de renovación no válido');
        $q = $mysql->prepare("UPDATE mcp_tokens SET Usado = 1 WHERE IdToken = ? AND Usado = 0");
        $q->bind_param('i', $t['IdToken']);
        $q->execute();
        $tomado = $q->affected_rows === 1;
        $q->close();
        if (!$tomado) {
            mcp_revocar_familia($mysql, $t['Familia']);
            mcp_log('oauth', 'Token de renovación reutilizado: se revocó su familia ' . substr($t['Familia'], 0, 8) . '…');
            mcp_error_token(400, 'invalid_grant', 'Token de renovación ya usado');
        }
        $uid = (int)$t['IdUsuario'];
        if (!(int)$t['Vigente'] || !(int)$t['Activo'] || !hash_equals($t['ClienteId'], $cliente) || !mcp_usuario_permitido($uid)) {
            mcp_error_token(400, 'invalid_grant', 'Token de renovación vencido o sin acceso');
        }
        // El token de acceso anterior de la familia deja de servir.
        $q = $mysql->prepare("UPDATE mcp_tokens SET Revocado = 1 WHERE Familia = ? AND Tipo = 'acceso'");
        $q->bind_param('s', $t['Familia']);
        $q->execute();
        $q->close();
        mcp_log('oauth', "Tokens renovados para el usuario $uid");
        mcp_emitir_tokens($mysql, $uid, $cliente, $t['Familia']);
    }

    mcp_error_token(400, 'unsupported_grant_type', 'Tipo de concesión no admitido');
}
