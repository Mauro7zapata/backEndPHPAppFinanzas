<?php
// Router para «php -S»: hace lo mismo que MCP/.htaccess (todo a MCP/index.php; lib/ y la configuración, 403).
//   APPFINANZAS_CONFIG=… APPFINANZAS_MCP_CONFIG=… php -S 127.0.0.1:8095 -t . tests/mcp_router.php
$ruta = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($ruta === '/MCP' || strpos($ruta, '/MCP/') === 0) {
    if (preg_match('#^/MCP/(lib/|config\.|.*\.local\.php$)#', $ruta)) { http_response_code(403); exit; }
    $_SERVER['SCRIPT_NAME'] = '/MCP/index.php';
    $_SERVER['SCRIPT_FILENAME'] = realpath(__DIR__ . '/../MCP/index.php');
    chdir(__DIR__ . '/../MCP');
    require __DIR__ . '/../MCP/index.php';
    return true;
}
return false;
