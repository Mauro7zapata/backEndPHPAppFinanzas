<?php
/**
 * Configuración del conector y validación de sus tokens de acceso.
 * Lo usan MCP/index.php y AppFinanzas/db.php (cuando llega «Authorization: Bearer mcp_…»).
 *
 * Un token del conector solo sirve para LEER (GET) dos archivos de la API: Inicio/Dashboard.php y
 * Presupuesto/Gastos.php, y solo para los usuarios de 'usuarios_permitidos'. Con 'activo' => false no vale ninguno.
 */

const MCP_ALCANCE = 'presupuesto.leer';
const MCP_API_PERMITIDA = ['Inicio/Dashboard.php', 'Presupuesto/Gastos.php'];

/** config.mcp.local.php (fuera de git). Sin archivo, el conector está apagado. */
function mcp_config()
{
    static $config = null;
    if ($config === null) {
        $ruta = getenv('APPFINANZAS_MCP_CONFIG') ?: __DIR__ . '/../config.mcp.local.php';
        $config = is_file($ruta) ? (require $ruta) : [];
        if (!is_array($config)) $config = [];
    }
    return $config;
}

function mcp_activo()
{
    return !empty(mcp_config()['activo']);
}

function mcp_usuario_permitido($idUsuario)
{
    $permitidos = array_map('intval', (array)(mcp_config()['usuarios_permitidos'] ?? []));
    return $idUsuario > 0 && in_array((int)$idUsuario, $permitidos, true);
}

/** IdUsuario dueño de un token de acceso vigente del conector, o 0 si no vale (o si falta la migración 030). */
function mcp_usuario_de_token($mysql, $token)
{
    $token = (string)$token;
    if (!mcp_activo() || strpos($token, 'mcp_') !== 0 || strlen($token) > 200) return 0;
    $hash = hash('sha256', $token);
    try {
        $q = $mysql->prepare("SELECT t.IdUsuario FROM mcp_tokens t INNER JOIN usuarios u ON u.IdUsuario = t.IdUsuario
                              WHERE t.TokenHash = ? AND t.Tipo = 'acceso' AND t.Revocado = 0 AND t.Expira > NOW() AND u.Activo = 1 LIMIT 1");
        $q->bind_param('s', $hash);
        $q->execute();
        $fila = $q->get_result()->fetch_assoc();
        $q->close();
    } catch (mysqli_sql_exception $e) {
        error_log('[AppFinanzas MCP] No se pudo validar el token (¿falta la migración 030?): ' . $e->getMessage());
        return 0;
    }
    $uid = $fila ? (int)$fila['IdUsuario'] : 0;
    return mcp_usuario_permitido($uid) ? $uid : 0;
}

/**
 * Para AppFinanzas/db.php: devuelve el usuario del token del conector o responde 401/403 y termina.
 * Solo GET y solo los archivos de MCP_API_PERMITIDA.
 */
function mcp_usuario_para_api($mysql, $token)
{
    $uid = mcp_usuario_de_token($mysql, $token);
    if ($uid <= 0) appfinanzas_responder_error(401, 'Sesión expirada');
    $api = str_replace('\\', '/', (string)realpath(__DIR__ . '/../../AppFinanzas'));
    $script = str_replace('\\', '/', (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')));
    $relativo = ($api !== '' && strpos($script, $api . '/') === 0) ? substr($script, strlen($api) + 1) : '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !in_array($relativo, MCP_API_PERMITIDA, true)) {
        appfinanzas_responder_error(403, 'El token del conector solo permite consultas de lectura');
    }
    return $uid;
}
