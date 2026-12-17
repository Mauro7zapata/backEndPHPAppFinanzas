<?php
/**
 * Conector MCP remoto de AppFinanzas (solo lectura, solo DEV).
 *
 *   POST {base}/mcp                                   JSON-RPC del protocolo MCP (Streamable HTTP, sin estado, sin SSE)
 *   GET  {base}/.well-known/oauth-protected-resource  metadatos del recurso (RFC 9728)
 *   GET  {base}/.well-known/oauth-authorization-server y /.well-known/openid-configuration  metadatos OAuth (RFC 8414)
 *   GET/POST {base}/authorize                         inicio de sesión con la cuenta de AppFinanzas y permiso
 *   POST {base}/token                                 códigos y renovación de tokens
 *
 * Configuración: config.mcp.local.php (fuera de git, ver config.mcp.example.php). Logs en 'log_dir'.
 */
define('APPFINANZAS_SIN_SESION', true);
require_once __DIR__ . '/../AppFinanzas/db.php';
require_once __DIR__ . '/../AppFinanzas/libAuth.php';
require_once __DIR__ . '/lib/acceso.php';
require_once __DIR__ . '/lib/comun.php';
require_once __DIR__ . '/lib/oauth.php';
require_once __DIR__ . '/lib/herramientas.php';

const MCP_VERSIONES = ['2025-11-25', '2025-06-18', '2025-03-26'];

// Ruta pedida, relativa a la carpeta MCP (funciona con PATH_INFO o con la reescritura del .htaccess).
$carpeta = rtrim(str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME'])), '/');
$ruta = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($carpeta !== '' && strpos($ruta, $carpeta) === 0) $ruta = substr($ruta, strlen($carpeta));
$ruta = '/' . trim(preg_replace('#^/index\.php#', '', $ruta), '/');

switch ($ruta) {
    case '/.well-known/oauth-protected-resource':
    case '/.well-known/oauth-protected-resource/mcp':
        mcp_metadatos_recurso();
    case '/.well-known/oauth-authorization-server':
    case '/.well-known/openid-configuration':
        mcp_metadatos_autorizacion();
    case '/authorize':
        mcp_autorizar($mysql);
    case '/token':
        mcp_token($mysql);
    case '/mcp':
        mcp_servidor($mysql);
    case '/':
        mcp_json(200, ['nombre' => 'AppFinanzas MCP (DEV, solo lectura)', 'servidor' => mcp_url_recurso()]);
}
mcp_json(404, ['error' => 'not_found']);

// ------------------------------------------------------------------------------------------- MCP (JSON-RPC)

function mcp_no_autorizado($descripcion)
{
    mcp_json(401, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => $descripcion]], [
        'WWW-Authenticate: Bearer resource_metadata="' . mcp_url_metadatos_recurso() . '", scope="' . MCP_ALCANCE . '"' .
        ($descripcion === 'Falta el token' ? '' : ', error="invalid_token"'),
    ]);
}

function mcp_servidor($mysql)
{
    $metodoHttp = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($metodoHttp !== 'POST') mcp_json(405, ['error' => 'Usa POST (este servidor no abre flujos SSE)'], ['Allow: POST']);
    // Protección contra DNS rebinding: un navegador solo puede llamar desde los orígenes de Claude.
    $origen = mcp_cabecera('Origin');
    if ($origen !== '' && !in_array($origen, ['https://claude.ai', 'https://claude.com'], true)) mcp_json(403, ['error' => 'Origen no permitido']);

    $auth = mcp_cabecera('Authorization');
    if (stripos($auth, 'Bearer ') !== 0) mcp_no_autorizado('Falta el token');
    $token = trim(substr($auth, 7));
    $uid = mcp_usuario_de_token($mysql, $token);
    if ($uid <= 0) mcp_no_autorizado('Token vencido o no válido');

    $peticion = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($peticion)) mcp_json(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'JSON no válido']]);
    $lote = array_keys($peticion) === range(0, count($peticion) - 1) && $peticion !== [];
    $respuestas = [];
    foreach ($lote ? $peticion : [$peticion] as $m) {
        $r = mcp_atender($m, $token, $uid);
        if ($r !== null) $respuestas[] = $r;
    }
    if (!$respuestas) { http_response_code(202); exit; }   // solo notificaciones
    mcp_json(200, $lote ? $respuestas : $respuestas[0]);
}

function mcp_atender($m, $token, $uid)
{
    if (!is_array($m) || ($m['jsonrpc'] ?? '') !== '2.0' || !isset($m['method']) || !is_string($m['method'])) {
        return ['jsonrpc' => '2.0', 'id' => $m['id'] ?? null, 'error' => ['code' => -32600, 'message' => 'Petición no válida']];
    }
    if (!array_key_exists('id', $m)) return null;   // notificación (p. ej. notifications/initialized)
    $id = $m['id'];
    $p = is_array($m['params'] ?? null) ? $m['params'] : [];
    $ok = function ($resultado) use ($id) { return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $resultado]; };
    switch ($m['method']) {
        case 'initialize':
            $pedida = (string)($p['protocolVersion'] ?? '');
            return $ok([
                'protocolVersion' => in_array($pedida, MCP_VERSIONES, true) ? $pedida : MCP_VERSIONES[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'appfinanzas-dev', 'title' => 'AppFinanzas (DEV, solo lectura)', 'version' => MCP_VERSION],
                'instructions' => 'Consultas de solo lectura al presupuesto de AppFinanzas (ambiente DEV). Montos en pesos colombianos (COP). '
                    . '«pagado» es lo registrado en movimientos; «falta» lo que queda por pagar de cada gasto.',
            ]);
        case 'ping':
            return $ok(new stdClass());
        case 'tools/list':
            return $ok(['tools' => mcp_definir_herramientas()]);
        case 'tools/call':
            $nombre = (string)($p['name'] ?? '');
            $inicio = microtime(true);
            try {
                $datos = mcp_ejecutar_herramienta($nombre, $p['arguments'] ?? [], $token);
                mcp_log('index', "Usuario $uid: $nombre en " . round((microtime(true) - $inicio) * 1000) . ' ms');
                return $ok(['content' => [['type' => 'text', 'text' => json_encode($datos, JSON_UNESCAPED_UNICODE)]],
                    'structuredContent' => $datos, 'isError' => false]);
            } catch (McpErrorHerramienta $e) {
                mcp_log('index', "Usuario $uid: $nombre falló: " . $e->getMessage());
                return $ok(['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
            }
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Método no admitido: ' . $m['method']]];
}
