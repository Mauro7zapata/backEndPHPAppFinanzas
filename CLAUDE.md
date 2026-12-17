# AppFinanzas — backend PHP

PHP 8.1 + MySQL en Hostinger (hosting compartido: sin daemons ni Node). La app Android está en otro repo (`AppPresupuestoPersonal`).
Responde en español. Se trabaja sobre `dev`; PRD (carpeta `/PRD/`, su base y la rama `master`/`prd`) solo con OK explícito.

## Mapa de carpetas
| Carpeta | Qué hay |
|---|---|
| `AppFinanzas/` | API REST. `db.php` (conexión y sesión: Bearer de la app o `mcp_`), `lib.php`, `libAuth.php`, `libInversiones.php` |
| `AppFinanzas/Auth/` | Login, registro, Google, refresh, cambiar clave, eliminar cuenta |
| `AppFinanzas/Presupuesto/` | Presupuestos, gastos, categorías, movimientos, ingresos extra, plantilla |
| `AppFinanzas/Deudas/`, `Inversiones/` | Deudas, obligaciones, alertas; fondos, aportes, cuotas, valor |
| `AppFinanzas/Inicio/`, `Configuracion/` | Dashboard y detalle de cifras; parámetros, exportar, comentarios |
| `AppFinanzas/Inteligencia/` | `Sugerencias.php` (reglas, sin IA externa) |
| `MCP/` | Conector MCP remoto para Claude (OAuth 2.1, solo lectura, solo DEV). `lib/` y `config.*` bloqueados por `.htaccess` |
| `sql/` | Migraciones numeradas (`NNN_nombre.sql`, idempotentes). Antes de correr una en DEV: copia de la base |
| `tests/` | `run.php` (lógica pura), `integracion.php` (solo base local `aud*`), `mcp.php` + `mcp_router.php` |
| `scripts/` | `desplegar-dev.sh`: sube `dev` a DEV con copia previa y verifica los 403 |
| `.htaccess` (raíz) | En el servidor solo deja pasar `AppFinanzas/` y `MCP/` |

## Comandos
```
php tests/run.php
php tests/mcp.php
bash scripts/desplegar-dev.sh      # necesita scripts/desplegar-dev.local (fuera de git)
```

## No tocar ni subir
`config.local.php`, `MCP/config.mcp.local.php`, `*.local.php`, `scripts/desplegar-dev.local`. No leas ni muestres sus claves.
No toques `public_html/.well-known` ni nada compartido con PRD.
