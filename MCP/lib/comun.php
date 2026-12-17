<?php
/** Utilidades del conector: log con el formato del proyecto, respuestas JSON y direcciones públicas. */

const MCP_VERSION = '1.0.0';
const MCP_LOG_DIAS = 30;

/** «(dd/mm/aaaa HH:MM:SS) Tarea: PHP-<archivo> | <mensaje>» en log_dir (fuera de public_html). Nunca tokens ni claves. */
function mcp_log($archivo, $mensaje)
{
    $linea = '(' . date('d/m/Y H:i:s') . ') Tarea: PHP-' . $archivo . ' | ' . str_replace(["\r", "\n"], ' ', (string)$mensaje);
    $dir = (string)(mcp_config()['log_dir'] ?? '');
    if ($dir === '' || (!is_dir($dir) && !@mkdir($dir, 0700, true))) {
        error_log('[AppFinanzas MCP] ' . $linea);
        return;
    }
    @file_put_contents($dir . '/mcp-' . date('Y-m-d') . '.log', $linea . "\n", FILE_APPEND | LOCK_EX);
    if (random_int(1, 50) === 1) {
        foreach ((array)glob($dir . '/mcp-*.log') as $f) {
            if (is_file($f) && filemtime($f) < time() - MCP_LOG_DIAS * 86400) @unlink($f);
        }
    }
}

function mcp_json($codigo, $datos, $cabeceras = [])
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($cabeceras as $c) header($c);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** URL pública de la carpeta MCP (sin barra final). Solo DEV o un servidor local de pruebas. */
function mcp_url_base()
{
    $url = rtrim((string)(mcp_config()['url_base'] ?? ''), '/');
    $host = (string)parse_url($url, PHP_URL_HOST);
    $local = in_array($host, ['127.0.0.1', 'localhost'], true);
    $ruta = strtolower((string)parse_url($url, PHP_URL_PATH)) . '/';
    if ($url === '' || strpos($ruta, '/prd/') !== false || (!$local && (parse_url($url, PHP_URL_SCHEME) !== 'https' || strpos($ruta, '/dev/') === false))) {
        mcp_log('comun', 'url_base no válida: el conector solo funciona en DEV con HTTPS');
        mcp_json(503, ['error' => 'temporarily_unavailable', 'error_description' => 'Conector sin configurar']);
    }
    return $url;
}

/** Dirección del servidor MCP (la que se pega en Claude) y del documento de metadatos del recurso. */
function mcp_url_recurso() { return mcp_url_base() . '/mcp'; }
function mcp_url_metadatos_recurso() { return mcp_url_base() . '/.well-known/oauth-protected-resource'; }

function mcp_cabecera($nombre)
{
    $clave = 'HTTP_' . strtoupper(str_replace('-', '_', $nombre));
    foreach ([$clave, 'REDIRECT_' . $clave] as $k) {
        if (!empty($_SERVER[$k])) return (string)$_SERVER[$k];
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $n => $v) if (strcasecmp($n, $nombre) === 0) return (string)$v;
    }
    return '';
}

function mcp_base64url($bytes) { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
