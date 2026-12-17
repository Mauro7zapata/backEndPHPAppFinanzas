<?php
// Copia este archivo como config.mcp.local.php en esta misma carpeta (queda fuera de git) y llénalo.
// El conector solo funciona en DEV: url_base debe ser HTTPS y contener /DEV/ (o un servidor local de pruebas).
return [
    'activo' => false,                    // false = nadie puede usar el conector (todos los tokens dejan de servir)
    'url_base' => 'https://<sitio>/DEV/BackEnd_PresupuestosApp/MCP',
    'api_interna' => 'https://<sitio>/DEV/BackEnd_PresupuestosApp/AppFinanzas',
    'usuarios_permitidos' => [],          // IdUsuario de las cuentas que pueden autorizar el conector
    'cliente_id' => 'appfinanzas-claude',
    'cliente_secreto_hash' => '',         // hash('sha256', <secreto>) en hexadecimal; el secreto solo lo tiene Claude
    'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'],
    'log_dir' => '',                      // carpeta FUERA de public_html, p. ej. /home/<usuario>/logs-mcp
];
