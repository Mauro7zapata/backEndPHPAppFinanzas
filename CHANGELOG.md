# Changelog · Backend

## 2026-12-17 — Conector MCP remoto (solo lectura, DEV)
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Conector MCP | MCP/ (nuevo): index.php, .htaccess, lib/, config.mcp.example.php | Servidor MCP sin estado (JSON-RPC por HTTP) con OAuth 2.1 (PKCE S256, un solo cliente registrado, login con la cuenta de AppFinanzas, lista de usuarios permitidos). 4 herramientas de lectura | Consultar el presupuesto desde Claude sin la PC encendida | Solo DEV (rechaza una `url_base` de PRD). Apagado sin `config.mcp.local.php` |
| Tokens del conector en la API | AppFinanzas/db.php | `Bearer mcp_…` solo vale para GET de `Inicio/Dashboard.php` y `Presupuesto/Gastos.php`; sin la carpeta MCP, 401 | Que el conector no pueda escribir ni leer otra cosa | Los demás tokens no cambian |
| Base de datos | sql/030_mcp_oauth.sql (nueva) | Tablas `mcp_codigos` y `mcp_tokens` (solo hashes) | | No toca tablas existentes |
| Pruebas y despliegue | tests/mcp.php, tests/mcp_router.php, scripts/desplegar-dev.sh, README.md | 53 pruebas del flujo OAuth, herramientas y límites. El despliegue sube `MCP/` y comprueba que `lib/` y la configuración den 403 | | |

## 2026-12-17 — Cerrar desde internet lo que no es la API
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Exposición de archivos | .htaccess (nuevo, raíz), scripts/desplegar-dev.sh | Solo `AppFinanzas/` y `MCP/` responden; README, CHANGELOG, AMBIENTES, `sql/`, `tests/` y `.git/` dan 403. El despliegue sube el `.htaccess` y avisa si algo de eso no da 403 | En DEV se podían descargar los `.md` y los `.sql`, y `tests/integracion.php` se ejecutaba desde la web | La API no cambia. PRD recibe el archivo solo cuando se despliegue PRD |

## 2026-12-17 — Origen de los movimientos (captura de SMS y notificaciones, fase 1)
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Origen del movimiento | sql/029_movimientos_origen.sql (nueva), AppFinanzas/lib.php, AppFinanzas/Presupuesto/Movimientos.php | Columnas `Origen` (manual, sms, notificacion) y `HuellaCaptura` (SHA-256, índice único). `crear` acepta `origen` y `huellaCaptura`; si la huella ya existe responde `{id, duplicado:true}` sin insertar. Las consultas devuelven `origen` | Registrar los movimientos que la app detecta en avisos del banco sin duplicarlos | Sin la migración todo sigue igual (lo manual no cambia; pedir otro origen da un error claro). No cambia ningún cálculo |
| Pruebas | tests/integracion.php | Sección 12: origen, huella, duplicados y errores (88 comprobaciones) | | |

## 2026-12-17 — Aplicado en DEV
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Gastos antiguos «Pagado» sin movimiento | Base de DEV (una vez, con respaldo previo) | 124 movimientos con la regla de `completarPagoManual`, nota «… (corrección 2026-12-17)» | Ese dinero no contaba en lo pagado | Cambia lo gastado de noviembre 2024 a enero 2026 en DEV. Producción sin tocar |
| Devoluciones | sql/028_devoluciones_restan.sql | Ejecutada en DEV | Que la regla viva también en la base | Sin devoluciones previas: ningún total cambió |
| Pruebas | tests/integracion.php | Centavos en pesos y dólares (78 comprobaciones) | Respaldar la corrección de decimales de la app | |

## 2026-12-16 — Auditoría financiera (migración 028)
Hallazgos completos en el repositorio de la app: `docs/AUDITORIA_FINANCIERA_2026-12.md`.

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Devoluciones | lib.php (`sqlValorMovimiento`, `sincronizarGastoEstado`), sql/028_devoluciones_restan.sql | Un «Ingreso» resta de lo gastado y no reabre un gasto pagado | Sumaba como gasto | Funciona con o sin la migración 028 |
| Pagado a mano | lib.php (`completarPagoManual`, `ajustarGastoEditado`), Presupuesto/Gastos.php | Registra el movimiento que falta; subir el previsto reabre el gasto | Ese dinero no contaba ni bajaba la deuda | Solo al crear o editar; los gastos antiguos no se tocan |
| Todo o nada | lib.php (`enTransaccion`), Movimientos.php, Gastos.php | Movimiento, estado y abono en una transacción | Un corte dejaba datos a medias | |
| Ingresos extra | IngresosExtra.php, Presupuestos.php | Conserva lo anterior sin concepto (`sinConcepto`); editar no baja de la suma del detalle | Se borraban | Campo nuevo, opcional para la app |
| Obligaciones | lib.php (`cerrarCicloObligacion`), Obligaciones.php, Alertas.php | Una sola regla de cierre, `descontarSeparado`, sin doble salto de año; `crear` devuelve el id | La notificación cerraba distinto que la app | |
| Bolsillos | lib.php (`sqlSeparadoGasto`), LugaresGuardado.php | El aporte al fondo no cuenta como separado; eliminar un lugar conserva el total; «de dónde sale» suma todo | Dinero contado dos veces o creado | |
| Deudas | lib.php (`pagoCicloCubierto`), Deudas.php | Cubierto desde el 90 % de la cuota; tope de mil millones; no paga desde un Acumulado | Un abono pequeño apagaba el aviso | Puede reaparecer algún aviso |
| Inversiones | libInversiones.php, Fondo.php | Día de cobro en meses cortos, ampliar plazo, cobro repetido, `comprometido` y `sinCobrar`, tope de retiro | Cuotas corridas y patrimonio incompleto | Las cuotas ya creadas no cambian |
| Reportes | Dashboard.php, DetalleCifra.php, Sugerencias.php, Exportar.php | Mismas cifras en todas partes, `deudas.totalUsd`, agenda sin repetidos | Las pantallas se contradecían | Campos nuevos, opcionales |
| Pruebas | tests/integracion.php (nuevo), tests/run.php | 71 comprobaciones de extremo a extremo | No había | Solo corre contra una base local `aud*` |

## 2026-12-15 — Excedente de gastos sale del bolsillo y plantilla sin pago
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Excedente | lib.php (`sqlExcedenteGasto`, `saldoSeparadoPorLugar`) | En gastos con lugar en estado Guardado o Pagado, lo que los movimientos superan al previsto se descuenta del saldo del lugar: saldo = guardado + acumulado + ajuste − usado − excedente | Lo gastado de más se perdía (Guardado pasa a Pagado y el separado se topaba en 0) | En DEV hoy: Velonet −9.000 y EmergenciaPadres −39.113 |
| Detalle | Presupuesto/LugaresGuardado.php (`detalleLugares`, `origenLugar`), Inicio/DetalleCifra.php | Nuevo campo `excedente` por lugar y por gasto; «de dónde sale» incluye los gastos que se pasaron (aporte negativo); el detalle de la cifra dice «− gastado de más X» | Que el saldo cuadre con lo que se ve | Clientes viejos ignoran el campo |
| Plantilla y provisiones | Presupuesto/Plantilla.php (`aplicarPlantilla`), lib.php (`provisionarAporteFondo`, `provisionarObligaciones`) | Los gastos nuevos nacen con `CostoReal = 0` y `FechaPago = '0000-00-00'` | Antes copiaban el valor y la fecha como si ya estuvieran pagados | Solo gastos creados desde ahora |

## 2026-12-12 — Ajustar saldo de tarjetas y deudas al del banco (migración 027)
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Tipo de movimiento | sql/027_ajuste_saldo_deuda.sql (nuevo) | `movimientos_deuda.Tipo` admite `'Ajuste'`. No usa `information_schema` | Poder cuadrar el saldo con el banco cuando se pierde la traza | **Ejecutar con respaldo**; las filas existentes no cambian |
| Ajustar saldo | Deudas/Deudas.php (acción `ajustarSaldo`) | Recibe `saldoBanco` (y `moneda` COP/USD, `fecha`, `nota` opcionales); calcula la diferencia con el saldo de la app en esa moneda y la guarda como `Ajuste` con signo (+ sube, − baja). Si ya cuadra no registra nada. Nota por defecto: «Ajuste al saldo del banco (la app calculaba $X)» | Igual que «Corregir saldo» de los lugares de guardado | Responde `{id, ajuste, saldo, moneda}`. USD solo en tarjetas y con la migración 018. Sin la 027 responde un error claro |
| No es pago ni gasto | lib.php (`fechasCicloActual`), Deudas.php | El ajuste no cuenta para «pago cubierto» (solo `Abono`), no crea movimiento en el presupuesto y no entra en `totalAbonos` ni en `totalCargos` | Un ajuste no debe silenciar la alerta del próximo pago ni mover el presupuesto | El saldo y el historial sí lo incluyen |
| Listado | Deudas.php (`seleccionDeuda`, `formatearDeuda`), lib.php (`progresoDeuda`, `diferenciaAjusteSaldo`, `deudaTieneAjuste`) | Nuevo campo `totalAjustes` (neto, pesos). `progreso` se calcula como (base − saldo) / base, con base = inicial + cargos + ajustes que subieron la deuda | Sin ajustes da exactamente lo mismo que antes | Sin cambio para quien no use ajustes |
| Corregir/eliminar | Deudas.php (`actualizarMovimiento`) | Un ajuste no se edita (se elimina y se vuelve a ajustar); eliminarlo funciona como cualquier movimiento manual | Editarlo dejaría la diferencia sin sentido | — |
| Pruebas | tests/run.php | 12 pruebas nuevas de `diferenciaAjusteSaldo` y `progresoDeuda` | — | `php tests/run.php`: 49 pruebas |

## 2026-11-05 — Plantilla: solo lo que falta y sin duplicar provisiones
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Sugerencias | Presupuesto/Plantilla.php (`gastosFrecuentes`, `clavesDelPresupuesto`) | Descarta los gastos que el presupuesto destino ya tiene (nombre+categoría) y las provisiones antiguas «Provisión: …» | Con el presupuesto creado se mostraba toda la plantilla como pendiente | La hoja solo lista lo que realmente falta |
| Provisiones | lib.php (`provisionarObligaciones`) | Además de `idObligacion`, omite si ya existe un gasto con el mismo nombre de provisión (cualquier estado, p. ej. Acumulado) | Se recreaban provisiones ya existentes | No se duplican; sin cambio de BD |

## 2026-11-02 — Movimientos del presupuesto en dólares (migración 026)
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Columnas | sql/026_movimientos_moneda.sql (nuevo) | `movimientos.Moneda`, `ValorOriginal`, `TasaCambio` (idempotente) | Registrar gastos en dólares con su equivalente en pesos | **Ejecutar con respaldo**; los movimientos existentes quedan en COP |
| API | Presupuesto/Movimientos.php | Crear/actualizar aceptan `moneda` y `valorOriginal`; la tasa la calcula el servidor (pesos/dólares); los listados devuelven los 3 campos. Sin la migración, USD se rechaza con aviso claro | Datos confiables | `valorMovimiento` sigue en pesos: ningún cálculo del presupuesto cambia |
| Abono a tarjeta | lib.php (`sincronizarAbonoMovimiento`, `deudaEsTarjeta`, `movimientosTieneMoneda`) | Si el movimiento es en dólares y el gasto está vinculado a una tarjeta, el abono queda en DÓLARES en la tarjeta (baja su saldo en USD); otras deudas reciben pesos | Ver en la tarjeta lo pagado en dólares | Requiere migraciones 018 y 026 |

## 2026-11-02 — No crear presupuesto con uno anterior sin finalizar
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Bloqueo al crear | AppFinanzas/lib.php (`presupuestoPendienteDeCierre($mes,$anho)`), Presupuesto/Presupuestos.php | Antes solo bloqueaba si existía un mes ya terminado sin finalizar; ahora, al crear, bloquea si hay cualquier presupuesto anterior al nuevo (con gastos) sin finalizar, aunque su mes siga en curso | Permitía crear el siguiente sin cerrar el anterior | Los meses se cierran en orden; no se puede preparar el mes siguiente por adelantado. El tablero no cambia (sin argumentos se comporta igual) |

## 2026-11-02 — Notas rápidas (solo app)
Sin cambios en el servidor: las notas rápidas se guardan localmente en el teléfono (ver CHANGELOG de la app). Sincronizarlas entre dispositivos requeriría una tabla `notas_rapidas` por usuario.

## 2026-10-28 — «Por pagar» y «Previsto» correctos
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Por pagar / Previsto | Inicio/Dashboard.php | «Por pagar» ahora suma lo que falta de cada gasto (previsto − pagado, mínimo 0) y ya no resta el total previsto del total pagado; los gastos «No aplica» no cuentan en Previsto ni en Por pagar | Mostraba $109,429 aunque solo faltaba aceite ($25,000): los gastos pagados de más compensaban a los pendientes y «No aplica» se sumaba al previsto | Cambian las cifras de Por pagar, Previsto, margen diario y proyección de cierre. Subir Dashboard.php |

## 2026-10-28 — Pago de tarjeta desde bolsillos con saldo
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Lista de bolsillos | Deudas/Deudas.php (GET `?bolsillos=1`) | Solo devuelve gastos «Guardado» sin deuda con saldo (previsto − gastado > 0), con `restante`, y `banco`/`tipo` del lugar (migración 024). El POST rechaza un pago mayor al saldo del bolsillo. La observación del movimiento queda «💳 Pago de <deuda> desde este bolsillo · <nota>» | Mostrar solo bolsillos con plata y que el movimiento sea identificable en el presupuesto | Subir Deudas.php. Acumulado/Pendiente ya no aparecen como bolsillo |

## 2026-10-27 — Administrador por rol (reemplaza el código)
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Rol de administrador | sql/025_usuarios_es_admin.sql, Configuracion/Comentarios.php (`usuarioEsAdmin`), db.php, config.example.php | `admin_validar`/`admin_listar`/`admin_estado` y las imágenes ajenas (cabecera `X-Modo-Admin`) exigen `usuarios.EsAdmin = 1`, comprobado en cada llamada. Sin rol: error genérico «Función no disponible», máx. 5 intentos/15 min y log de auditoría. Se elimina `codigo_admin_sha256` | El código se perdía y no daba trazabilidad; el rol queda ligado a la cuenta | Requiere migración 025 y asignar el rol por SQL. Subir Comentarios.php y db.php; quitar `codigo_admin_sha256` de config.local.php (ya no se lee). La app anterior deja de poder administrar |

## 2026-10-27 — Lugares de guardado: banco y tipo
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Clasificación de lugares | Presupuesto/LugaresGuardado.php, sql/024_lugares_banco_tipo.sql | Cada lugar tiene `banco` (o «Físico») y `tipo` (Bolsillo/Meta/Otro); el listado devuelve saldo y total; crear/editar los recibe. Los ajustes de saldo siguen en `separado_usos` (historial) | Ubicar el dinero cuando hay muchos lugares y poder reajustar si se pierde la traza | Requiere migración 024 (idempotente) y subir LugaresGuardado.php. Sin migración sigue funcionando sin clasificar |

## 2026-10-27 — Pagar una deuda «desde un bolsillo»
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Abono desde un bolsillo | Deudas/Deudas.php (`movimiento` con `desdeBolsillo`, GET `?bolsillos=1&fecha=`), lib.php (`sincronizarAbonoMovimiento`) | Un abono puede descontarse de CUALQUIER gasto del mes que no esté vinculado a una deuda (p. ej. Mercado): se crea un solo movimiento en ese gasto y un solo abono a la deuda. El gasto no queda atado a la deuda; si se edita o borra el movimiento, el abono lo sigue | Compras con tarjeta pagadas con plata guardada: antes se contaban dos veces y subía el presupuesto | Sin migración. Un pago repartido entre varios gastos = varios abonos. El gasto «Pago tarjeta» queda con menos pagado: conviene bajar su previsto |

## 2026-10-17 — Provisiones de obligaciones «Pendiente» y aporte mensual al fondo
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Provisión de obligaciones | lib.php (`provisionarObligaciones`, `sincronizarGastoEstado`) | El gasto «Provisión: …» nace **Pendiente** (antes Acumulado). Al registrar el primer movimiento pasa a Acumulado (lo apartado cuenta como ahorro de la obligación); si se borran los movimientos vuelve a Pendiente | Lo correcto: hasta que no apartas la plata, es un pago pendiente del mes | Presupuestos ya creados no cambian solos: ver script opcional en 023 |
| Aporte mensual al fondo | lib.php (`provisionarAporteFondo`, `categoriaAporteFondo`, parámetro `aporte_fondo_mensual`), Presupuesto/Plantilla.php, libInversiones.php (`invTotalesFondo`, `invCalcularFondo`), sql/023 | Si el usuario fija un aporte, cada presupuesto nuevo crea el gasto Pendiente «Aporte al fondo de inversión». Lo pagado de ese gasto entra al fondo como ingreso (COP). Los ingresos manuales quedan como «externos» (dinero que no pasó por el presupuesto). El fondo devuelve `ingresosPresupuesto` y `aporteMensual` | Que el dinero del presupuesto llegue al fondo con trazabilidad, sin doble digitación | Requiere migración 023. Borrar el gasto quita ese ingreso. Solo COP |
| Dependencias | libInversiones.php | Ahora hace `require_once` de lib.php | Usa parámetros y el aporte al fondo | Ninguno |

## 2026-10-17 — Invertir exige dinero en el fondo
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Restricción de fondo | libInversiones.php (`invValidarFondo`), Inversiones/inversion.php, Inversiones/Aportes.php | Crear una inversión, subir su capital o agregar/subir un aporte se rechaza si el valor nuevo supera el disponible del fondo (misma moneda). Mensaje: cuánto falta y cuánto ingresar. Sin movimientos en el fondo pide declararlo primero | Que el fondo nunca quede en descubierto | No aplica a reinversión de dividendos, bajar capital ni editar sin subir capital. Sin migración 011 no se valida. La app ya muestra el error del servidor (sin cambios en Android) |

## 2026-10-14 — Pruebas y documentación
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Pruebas automáticas | tests/run.php | 37 pruebas de `invSumarMeses`, `invFecha`, `proximaFechaDia`, `corteAnteriorA`, `fechaDiaEnPeriodo`, `mesFinanciero`, `periodoFinanciero` e `invResumen` (`php tests/run.php`) | Evitar regresiones en fechas, ciclos de tarjeta e inversiones | Solo desarrollo; no se sube al servidor |
| Documentación | README.md | Estructura, endpoints, migraciones 001–022, instalación y rotación de claves actualizados; se quita `PlanPagos.php` | El README estaba desactualizado | Ninguno en ejecución |


## 2026-10-12 — Inicio: «Próximo pago» ya no avisa de lo pagado
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Pago cubierto en el Inicio | Inicio/Dashboard.php | Si hay abonos desde el corte (`fechasCicloActual()['cubierto']`), el próximo pago y la agenda saltan al del mes siguiente en vez de avisar «en 3 días» | La tarjeta MasterCard 5119 ya estaba pagada y el Inicio seguía avisando | Inicio y Deudas usan ahora la misma regla |
| Reutilización | lib.php, Deudas/Deudas.php | `fechaDiaEnPeriodo()` y `fechasCicloActual()` pasan de Deudas.php a lib.php | Evitar duplicar la lógica del ciclo | Sin cambios de comportamiento en Deudas |


## 2026-10-12 — Origen del saldo separado por lugar
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| `LugaresGuardado.php?origen=1&idLugar=ID` | Presupuesto/LugaresGuardado.php (`origenLugar`) | Devuelve los gastos Guardado/Acumulado que aportan (con mes/año y aporte), los usos y ajustes, y el total; usa la misma fórmula `sqlSeparadoGasto` que el saldo | Mostrar de dónde sale cada peso del saldo separado | Endpoint nuevo; el resto no cambia (el GET `historial` queda disponible aunque la app ya no lo use) |


## 2026-10-12 — Fecha real editable en cuotas cobradas
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| `fechaReal` en `actualizar` | Inversiones/Cuotas.php | Acepta `fechaReal` (AAAA-MM-DD) y actualiza FechaRealPago solo si la cuota ya está cobrada | Corregir el día real del cobro | Campo opcional; compatible con la app anterior |


## 2026-10-12 — `detalle` en el resumen de inversiones
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Cuotas que componen los KPI | libInversiones.php (`invCalcularResumen`) | Devuelve `detalle.interesMes` y `detalle.porCobrar` (idInversion, nombre, nroCuota, fecha, interés, capital, dividendo, vencida) con exactamente las mismas cuotas que suman `interesMes` y `porCobrar30` | La app lista las cuotas al tocar esas tarjetas | Campo nuevo; no cambia los existentes |


## 2026-10-11 — Corrección: el código de administrador nunca se leía
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Código de administrador | AppFinanzas/db.php, Configuracion/Comentarios.php | El hash se expone en `$appConfig['codigo_admin_sha256']` y Comentarios.php lo lee de ahí (antes usaba `$config`, que db.php borra con `unset`) | Error mío: el hash siempre llegaba vacío y se rechazaba cualquier código | **Subir `db.php` y `Comentarios.php`**. Con `'depurar' => true` el rechazo indica el motivo exacto |

## 2026-10-11 — Código de administrador: nuevo código y campo visible
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Código nuevo | Configuracion/Comentarios.php, config.local.php | Nuevo `codigo_admin_sha256`; la comparación ignora espacios, guiones y mayúsculas | El anterior no se podía recuperar/escribir | **Subir `config.local.php` y `Comentarios.php` al servidor** |

## 2026-10-11 — Depuración de endpoints y funciones sin uso
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Endpoint antiguo de cuotas | AppFinanzas/Inversiones/PlanPagos.php | Eliminado (lo reemplazó `Cuotas.php`) | La app ya no lo llama | **Borrarlo también del servidor** |
| Perfil | AppFinanzas/Auth/Perfil.php | Eliminado | La app no lo usa | Borrarlo del servidor |
| Diagnóstico | AppFinanzas/diag.php, AppFinanzas/probar_login.html | Eliminados del repositorio | Herramientas temporales de pruebas; exponían información del servidor | **Borrarlos del servidor** |
| Funciones sin uso | Presupuesto/Gastos.php (`consultarGastos`), Inversiones/Aportes.php (`aporteJson`) | Eliminadas | Código muerto | Sin cambio de comportamiento |


## 2026-10-11 — Código de administrador para exportar y gestionar reportes
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Acceso de administrador | AppFinanzas/Configuracion/Comentarios.php | Acciones POST `admin_validar`, `admin_listar` (todos los reportes con versión, dispositivo, ambiente e imágenes) y `admin_estado` (cambia estado y respuesta). El código se compara con `config.local.php → codigo_admin_sha256` (SHA-256, comparación en tiempo constante) | Solo el dueño debe poder exportar los reportes y cambiar sus estados | Sin migración. Si la clave no existe, la administración queda desactivada |
| Imágenes para el administrador | Comentarios.php (`enviarImagen`) | Con la cabecera `X-Codigo-Admin` válida se pueden descargar las imágenes de cualquier reporte; sin ella, solo las propias (como antes) | Poder exportar imágenes junto al texto | La privacidad de usuarios normales no cambia |
| Protección | Comentarios.php | Máx. 5 códigos erróneos cada 15 min por usuario (archivo temporal), retardo de 0,8 s por fallo y mensaje de bloqueo | Evitar adivinar el código | — |
| Auditoría | Comentarios.php | Cada validación, listado y cambio de estado escribe `[AppFinanzas][AUDITORIA]` en el log (usuario, reporte, estado anterior → nuevo) | Trazabilidad | Se ve en `error_log` |
| Configuración | config.example.php, config.local.php | Nueva clave `codigo_admin_sha256` | Guardar solo el hash | **Subir `config.local.php` a DEV y PRD** (no va a git) |

## 2026-10-11 · Tablero de la comunidad en Sugerencias y errores
**Requiere ejecutar `sql/022_comentarios_comunidad.sql` (con copia de seguridad).**
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Visibilidad y apoyos | sql/022_comentarios_comunidad.sql | Columna `comentarios_app.Publico` (los existentes quedan privados) y tabla `comentarios_apoyos` («Tambien» y «Reabrir», con nota) | Que todos vean y se sumen sin exponer datos | Idempotente |
| Tablero y acciones | Configuracion/Comentarios.php | `GET ?tablero=1` (públicos + míos, sin datos del autor); POST `apoyar`, `quitarApoyo`, `reabrir` (Resuelto/Descartado → Nuevo), `visibilidad`; `crear` acepta `publico`; no se elimina un reporte con apoyos de otros | Comunidad, reabrir y privacidad | Sin la 022 todo sigue como antes salvo el tablero |


## 2026-10-11 · Un solo aviso de presupuesto superado
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Mensajes del Inicio | Inicio/Dashboard.php | «Superaste el presupuesto» incluye lo previsto («Contando lo previsto, te pasarías por $X») y ya no se envía aparte «Tus gastos previstos superan…» cuando ya se superó | Dos tarjetas casi iguales | Una tarjeta menos |


## 2026-10-11 · Imágenes en «Sugerencias y errores»
**Requiere ejecutar `sql/021_comentarios_imagenes.sql` (con copia de seguridad).**
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Adjuntar imágenes | sql/021_comentarios_imagenes.sql, Configuracion/Comentarios.php | Tabla `comentarios_app_imagenes` (BLOB, en cascada con el reporte). `crear` acepta hasta 3 imágenes en base64 (JPG/PNG/WebP, ≤ 1,5 MB c/u, validadas con `getimagesizefromstring`); `GET ?imagen=ID` la entrega solo a su dueño; la lista trae los ids | Poder mandar fotos del error | Sin la migración, enviar con imagen responde «Falta ejecutar la migración 021»; sin imágenes todo igual |


## 2026-10-11 · Ingresos extra con concepto
**Requiere ejecutar `sql/020_ingresos_extra.sql` (con copia de seguridad).**
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Detalle de ingresos extra | sql/020_ingresos_extra.sql | Tabla `presupuesto_ingresos_extra` (concepto, valor, fecha). Los extras que ya existían quedan como «Ingreso extra (sin detalle)» | Saber de dónde salió cada extra | Idempotente; no cambia `ExtrasMes` |
| Endpoint | Presupuesto/IngresosExtra.php (nuevo) | GET lista; POST crear/eliminar. Tras cada cambio deja `presupuestos.ExtrasMes` = suma del detalle | Dashboard, sugerencias y exportación siguen leyendo `ExtrasMes` sin cambios | Sin la migración responde «Falta ejecutar la migración 020» |
| Eliminar presupuesto | Presupuesto/Presupuestos.php | Borra también su detalle de extras (ignora si la tabla no existe) | No dejar filas huérfanas | Ninguno |


## 2026-10-11 · Tarjeta con abono ya cubre el pago aunque falten días
| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Pastilla «Pago … ✓ pagado» | Deudas/Deudas.php (`fechasCicloActual`) | `pagoCubierto` se calcula también cuando la fecha de pago aún no llega (antes solo si ya había pasado) | Una tarjeta con abonos desde el corte seguía en amarillo «en 4 días» | Solo etiqueta; sin cambios en saldos |

## 2026-10-11 · Historial de capital en la calle
**No requiere migración.** Subir `libInversiones.php` e `Inversiones/Resumen.php` (y `Deudas/Deudas.php` si no lo subiste).
- `libInversiones.php`: `invCalcularResumen()` devuelve `historial` [{fecha, saldo}] con el capital en la calle (capital puesto − capital recuperado hasta cada fecha, solo inversiones desembolsadas, hasta 13 puntos en 180 días; el último punto es el capital de hoy). Lo usa el gráfico del encabezado de Inversiones (por moneda).

## 2026-10-11 · «Lo que viene» solo muestra lo cercano
**No requiere migración.** Subir `Inicio/Dashboard.php`.
- La agenda del Inicio usa la anticipación configurada `dias_aviso_pagos` (por defecto 3 días) para gastos, cobros de inversiones, pagos de deudas y obligaciones (antes 30/30/45 días); lo vencido sigue apareciendo. Hasta 15 por bloque (antes 6) para que la app los pueda expandir. «Próximo pago» de la tarjeta de deudas sigue viendo hasta 30 días.

## 2026-10-11 · Sugerencias sin proyección lineal
**No requiere migración.** Subir `Inteligencia/Sugerencias.php` e `Inicio/Dashboard.php`.
- `Inteligencia/Sugerencias.php`: se elimina «A este ritmo te pasarías…» (extrapolaba el gasto por día, pero los pagos grandes caen en uno o dos días). Ahora el margen se calcula gasto por gasto: pagado + lo que falta por pagar vs presupuesto. Nuevas tarjetas: «Con lo que falta por pagar te pasas $X» (alerta, con los pagos pendientes más grandes), «Después de tus pagos te quedan $X libres» (o «Vas justo») y «N gastos pasaron de lo previsto». Reemplazan a «Planeaste gastar más de lo que tienes». «Prioriza abonar a…» sugiere cuánto del margen abonar y el ahorro de intereses estimado.
- Corrección: «lo pagado» y «lo pendiente» salen del mismo recorrido gasto por gasto (pagado total = consumo + ahorro; pendiente = previsto − pagado de los gastos abiertos), así el texto cuadra: presupuesto − pagado − pendiente = margen.
- `Inicio/Dashboard.php`: `gastoDiarioDisponible` ahora parte de lo que queda DESPUÉS de lo pendiente por pagar (antes solo total − pagado).

## 2026-10-11 · Historial de deudas y exportación para IA
**No requiere migración.** Subir `Deudas/Deudas.php` y el nuevo `Configuracion/Exportar.php`.
- `Deudas/Deudas.php`: `GET ?historial=1` devuelve hasta 13 puntos con el saldo total en pesos de las deudas activas (el saldo inicial cuenta en todo el periodo, para que la línea muestre solo cargos, intereses y abonos; el último punto es el saldo de hoy). Alimenta el gráfico de fondo de la tarjeta «Deuda total».
- `Configuracion/Exportar.php` (nuevo): `GET` devuelve `{archivo, texto}` con un informe en texto plano (presupuesto de los últimos 6 meses por categoría y detalle de los 2 más recientes, deudas con saldo/cupo/tasa/cuota y movimientos de 90 días, obligaciones anuales, inversiones, próximas cuotas y fondo). Sin correo, nombre ni credenciales; cada sección falla por separado.

## 2026-10-09 · Sugerencias y errores de los usuarios
**Requiere `sql/019_comentarios_app.sql` (con respaldo).** Sin migrar, el endpoint responde «Falta ejecutar la migración 019».
- Tabla `comentarios_app` (tipo Mejora/Error, título, descripción, estado, respuesta, versión de la app, dispositivo, ambiente; se borra con la cuenta). Nuevo endpoint `Configuracion/Comentarios.php`: GET lista los del usuario; POST `crear` (máx. 10 cada 24 h, validaciones de longitud) y `eliminar` (solo los que siguen en «Nuevo»). El estado (Nuevo, En revision, Planeado, Resuelto, Descartado) y la `Respuesta` los cambia el administrador desde phpMyAdmin y el usuario los ve en la app. Subir: `Configuracion/Comentarios.php`.

## 2026-10-07 · Ambientes DEV y PRD
- Carpetas `/DEV/BackEnd_PresupuestosApp` y `/PRD/BackEnd_PresupuestosApp`, cada una con su `config.local.php` (BD propia). `config.example.php` suma `'ambiente'`; `db.php` envía la cabecera `X-Ambiente`. Guía completa en `AMBIENTES.md`. La ruta anterior `/github/AppFinanzas/` queda sin uso: mantenla mientras haya teléfonos con la app vieja.

## 2026-10-05 (18) · Inversiones en COP/USD y saldo separado con usos
**Requiere `sql/013_moneda_inversiones.sql` y `sql/014_saldo_separado.sql` (con respaldo; la 013 necesita la 011 y la 014 la 012).** Antes de migrar todo sigue funcionando.
- **Moneda** (`013`): `Inversiones.Moneda` y `fondo_inversion.Moneda` (COP por defecto); importes de inversiones a DECIMAL(15,2). `libInversiones.php`: `invCalcularResumen($hoy, $moneda)` filtra por moneda (las monedas no se mezclan), `invRedondear` (COP entero, USD centavos), fondo por moneda; `Resumen.php`/`Fondo.php` aceptan `moneda`; `inversion.php` fija la moneda solo al crear y la devuelve; Inicio y alertas incluyen `moneda` en los cobros. El KPI de Inicio sigue siendo solo COP.
- **Saldo separado** (`014`): tabla `separado_usos` (Uso / Ajuste por lugar). `lib.php`: `saldoSeparadoPorLugar()` y `saldoSeparadoTotal()` = Guardado + Acumulado (todos los meses) + ajustes − usos. `Inicio/Dashboard.php` envía `separadoSaldo`. `Presupuesto/LugaresGuardado.php`: GET devuelve aportado/usado/ajuste/saldo por lugar; `?historial=1&idLugar=`; POST `usar`, `corregir`, `eliminarMovimiento`.
- Archivos a subir: `lib.php`, `libInversiones.php`, `libAuth.php` (sin cambios nuevos), `Inicio/Dashboard.php`, `Deudas/Alertas.php`, `Inversiones/{Resumen,Fondo,inversion}.php`, `Presupuesto/LugaresGuardado.php`.

## 2026-10-05 (17) · Aviso «Vas rápido» con proyección realista
- `Inicio/Dashboard.php`: `proyeccionCierre` = pagado + por pagar (compromisos reales) en vez de extrapolar por días, que inflaba el cierre cuando los pagos grandes caen a inicio de mes. El aviso ahora tiene tres versiones: «Vas rápido» (el cierre supera el presupuesto, indica cuánto), «Vas ajustado» (≥ 90 %) y «Pagaste temprano» (informativo, dentro del presupuesto). No incluye gastos nuevos aún no registrados. Solo sube `Inicio/Dashboard.php`; la app no cambia.

## 2026-10-05 (16) · Lugares de guardado (catálogo) para Guardado/Acumulado
**Requiere ejecutar `sql/012_lugares_guardado.sql` (con respaldo).** Antes de migrar todo sigue funcionando (el selector simplemente no aparece).
- `sql/012_lugares_guardado.sql`: tabla `lugares_guardado` (por usuario, nombre único) con 4 lugares de ejemplo por usuario y columna `gastos.idLugar` (FK `ON DELETE SET NULL`).
- `Presupuesto/LugaresGuardado.php` (nuevo): GET → lugares con guardado/acumulado/total por lugar y «sin lugar» (opcional `?idPresupuesto=`); POST `crear` / `renombrar` / `eliminar`.
- `Presupuesto/Gastos.php`: las consultas devuelven `idLugar`/`NombreLugar`; insertar/editar asigna el lugar (`asignarLugarGasto`) validando que sea del usuario.
- `lib.php`: `gastosTieneLugar()`, `sqlLugarGasto()`; `libAuth.php`: usuarios nuevos reciben los 4 lugares de ejemplo.
- Nota: el detalle por lugar suma los movimientos de gastos Guardado/Acumulado; el «ahorro inicial» de obligaciones no tiene lugar y no se incluye.

## 2026-10-05 (15) · Guardado/Acumulado, obligación en el gasto, presupuesto Finalizado y fondo de inversión

**SQL: `010_presupuesto_finalizado.sql` y `011_fondo_inversion.sql` (idempotentes; sin ellas el resto sigue funcionando y estas funciones se ignoran). Subir: `lib.php`, `libInversiones.php`, `libAuth.php`, `Estados.php`, `Presupuesto/Gastos.php`, `Presupuesto/Presupuestos.php`, `Presupuesto/Plantilla.php`, `Inicio/Dashboard.php`, `Deudas/Obligaciones.php` e `Inversiones/Fondo.php` (nuevo).**

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Guardado y Acumulado arriba | `Inicio/Dashboard.php` | `presupuesto` ahora trae `guardado`, `acumulado`, sus previstos y `acumuladoObligaciones` (total acumulado del ciclo de las obligaciones); `ahorrado` se conserva | Ver lo separado del disponible | Campos nuevos; los anteriores no cambian |
| Gasto ↔ obligación | `Presupuesto/Gastos.php` | Acepta `idObligacion` (valida que sea del usuario) y devuelve `idObligacion` y `NombreObligacion` en todas las consultas | Asociar la obligación con el gasto, como con las deudas | Sin `idObligacion` en la petición el vínculo no se toca |
| Ahorro de obligaciones | `lib.php` (`ahorradoObligacion`) | Solo suman los gastos vinculados en estado **Acumulado**; los **Pagado** son el pago de la obligación | Que pagar el SOAT no cuente como ahorro | Un gasto de provisión que hubieras dejado en «Pagado» ya no cuenta como ahorro |
| Movimientos de la obligación | `Deudas/Obligaciones.php` | `GET ?detalle=ID`: movimientos y gastos vinculados con acumulado y pagado del ciclo | Ver desde la obligación lo registrado en cada presupuesto | Endpoint nuevo |
| Estado Finalizado | `lib.php`, `Presupuesto/Presupuestos.php`, `sql/010` | Estados «En curso» / «Finalizado» (tipo `Presupuestos`, editables en Configuraciones); finaliza solo cuando no quedan gastos Pendiente/En proceso ni Guardado/Acumulado incompletos; se reabre solo si aparece uno (salvo cierre manual); acciones `finalizar` (con `forzar`) y `reabrir` | Cierre de mes ordenado | Columnas nuevas en `presupuestos`; los anteriores al mes pasado quedan Finalizados |
| Cierre de mes | `Presupuesto/Presupuestos.php`, `Inicio/Dashboard.php` | No se puede crear un presupuesto si un mes ya terminado (con gastos) sigue sin finalizar; mensaje en el inicio | Regla del usuario | `insertar` responde `bloqueado` con el mes pendiente |
| Presupuesto finalizado a mano | `Presupuesto/Gastos.php`, `Plantilla.php` | No admiten gastos nuevos hasta reabrir | Coherencia del cierre | Mensaje claro |
| Estados | `Estados.php`, `libAuth.php` | No se elimina un estado en uso por presupuestos; los usuarios nuevos reciben los dos estados | Integridad | — |
| Fondo de inversión | `Inversiones/Fondo.php` (nuevo), `libInversiones.php`, `sql/011` | Disponible = ingresos − retiros + ajustes + cobrado − capital desembolsado; invertido = capital en la calle; **descuadre** = suma de ajustes (al conciliar se compara lo declarado con lo calculado; la primera vez lo de más es «Saldo inicial»). `Resumen.php` trae `fondo` | Coherencia entre lo disponible y lo invertido | Tabla nueva `fondo_inversion` |


## 2026-10-05 (14) · Pagado solo con el 100 % del previsto

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Estado por movimientos | `lib.php`, `sql/008_sincronizar_gastos_pagados.sql` | `UMBRAL_PAGADO` pasa de 0,95 a 1,0: un gasto queda Pagado solo cuando el total de movimientos es igual o mayor al previsto; antes, desde el 95 % | Criterio del usuario | Gastos entre 95 % y 99 % vuelven a «En proceso» al sincronizarse |

## 2026-10-05 (13) · Abono con gasto obligatorio y avance previo en obligaciones

**SQL: `sql/009_ahorro_inicial_obligacion.sql` (idempotente; sin ella todo sigue funcionando, solo se ignora el avance previo).**

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Abono desde Deudas | `Deudas/Deudas.php` | Ya no crea gastos solo: el abono exige un gasto vinculado a la deuda (el del mes viene sugerido). Sin gastos vinculados responde «primero crea un gasto y vincúlalo a la deuda» | El usuario quiere elegir el gasto | Se retiran `gastoParaAbono`, categoría por nombre y `categoriaSugerida` |
| Obligaciones: avance previo | `lib.php`, `Deudas/Obligaciones.php` | Campo `ahorradoInicial` (columna `AhorradoInicial`) que se suma a lo ahorrado del ciclo y alimenta la cuota de provisión; «pagar» lo reinicia a 0 | Quien ya llevaba ahorro antes de empezar a registrar | Requiere SQL 009 |

## 2026-10-05 (12) · Abonos de deuda: categoría por defecto y respuesta explícita

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Categoría por defecto | `Deudas/Deudas.php` | Sin gasto previo de la deuda, se sugiere la categoría cuyo nombre sugiere deudas (Deudas, Tarjetas, Créditos, Préstamos, Financiero, Obligaciones); la respuesta del abono trae mes/año y gasto | Que el abono casi siempre quede reflejado y se sepa dónde | — |

## 2026-10-05 (11) · Tarjetas y préstamos: fechas del ciclo del mes actual

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Corte y pago del mes | `Deudas/Deudas.php` | `proximoPago` es la fecha de pago que cae en el mes financiero actual (aunque ya haya pasado) y `proximoCorte` el corte anterior a ese pago (corte 14 / pago 4: 14 sep y 4 oct). Nuevo `pagoCubierto`: el pago ya pasó y hay abonos desde el corte. Dashboard y alertas no cambian | Mostraba 14 oct y 4 nov, pero el pago de octubre entra en el presupuesto de octubre | Solo cambia lo que se muestra en Deudas |

## 2026-10-05 (10) · Abonos de deuda ↔ presupuesto en ambos sentidos

**Sin SQL. Subir `Deudas/Deudas.php` y `Presupuesto/Gastos.php`.**

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Abono crea su gasto | `Deudas/Deudas.php` | Si no hay gasto vinculado a la deuda en el mes del abono, se crea (o reutiliza) «Pago <deuda>» en el presupuesto de ese mes, vinculado a la deuda, con la categoría elegida (`idCategoria`; por defecto la del último gasto vinculado). Sin presupuesto de ese mes o sin categoría: el abono queda solo en la deuda y la respuesta trae `aviso` | Los abonos desde Deudas no aparecían en el presupuesto | El abono queda como movimiento del gasto (estado/valor/fecha se sincronizan) |
| Movimientos de la deuda | `Deudas/Deudas.php` | Cada abono del presupuesto trae `gasto`, `categoria`, `mes`, `anho`; el detalle trae `categoriaSugerida` | Ver en qué presupuesto y categoría se abonó | Solo agrega campos |
| Gastos del presupuesto | `Presupuesto/Gastos.php` | Todas las consultas devuelven `NombreDeuda` | Ver qué gastos son abonos a una deuda | Solo agrega un campo |

## 2026-10-05 (9) · Sugerencias financieras (fase A: reglas, sin IA externa)

**Archivo nuevo: `Inteligencia/Sugerencias.php` (crear la carpeta `Inteligencia` en el servidor). No requiere SQL.**

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Sugerencias y salud financiera | `Inteligencia/Sugerencias.php` | GET con `mes`/`anho`: hasta 7 sugerencias priorizadas (pagos vencidos, próximos 7 días, plan vs presupuesto, ritmo de gasto, categoría que más sube/baja, concentración, ahorro, uso de cupo de tarjeta, deuda más cara y costo mensual de intereses, obligación anual próxima, crear el presupuesto del mes siguiente, hábito de registro, logros) y un puntaje 0-100 con nivel y mensaje | Entender hábitos y motivar con datos reales de la app | Solo lectura; nada se envía a terceros |

## 2026-10-04 (8) · Gastos sincronizados con movimientos, abonos de deuda en el presupuesto, corte antes del pago

**SQL opcional: `sql/008_sincronizar_gastos_pagados.sql` (corrige gastos ya existentes).**

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Gasto pagado por movimientos | `lib.php` (`sincronizarGasto`) | Siempre fija CostoReal = total de movimientos; Pagado ⇒ FechaPago = último movimiento; En proceso desde el primer movimiento (antes solo cambiaba si el estado cambiaba) | El valor y la fecha no se actualizaban al seguir abonando | Gastos coherentes con sus movimientos |
| Abono desde Deudas | `Deudas/Deudas.php` | El abono se registra como movimiento del gasto vinculado (`idGasto`, -1 = no asociar, ausente = gasto del mes); el detalle trae `gastos` | Los abonos hechos desde Deuda no aparecían en el presupuesto | Abono visible en Presupuesto/Movimientos |
| Corte de tarjeta | `lib.php` (`corteAnteriorA`), `Deudas/Deudas.php` | `proximoCorte` = corte del ciclo que se paga en `proximoPago` (15 sep → pago 5 oct) | Mostraba el corte posterior al pago | Solo cambia la fecha mostrada (las alertas de corte no cambian) |

## 2026-10-04 (7) · Fix: no se podía guardar un gasto sin fecha de pago

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Guardar/editar gasto | `Presupuesto/Gastos.php` | Sin fecha de pago se guarda `'0000-00-00'` (como antes) en vez de NULL | `gastos.FechaPago` es NOT NULL (error 1048) | Ya no falla; no requiere SQL |

## 2026-10-04 (6) · Inicio: muestra el último presupuesto creado

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Cobros atrasados | `libInversiones.php`, `Inicio/Dashboard.php` | El aviso dice «3 cuotas atrasadas en 2 inversiones» (se agrega `inversionesAtrasadas` al resumen) | Decía «3 cobros atrasados» pero la lista muestra inversiones y una tenía 2 cuotas atrasadas | Solo cambia el texto; las cifras no |
| Mes por defecto del Inicio | `Inicio/Dashboard.php` | Sin `mes`/`anho`, si existe un presupuesto más reciente que el mes financiero actual (p. ej. octubre creado el 4 de octubre con "el mes empieza el día 25", cuando aún es septiembre) se muestra ese. Un mes que aún no empieza cuenta 0 días transcurridos | El Inicio mostraba septiembre aunque ya estaba creado octubre | Con el mes pedido explícitamente (flechas) no cambia nada |

## 2026-10-04 (5) · Cuentas de usuario (multiusuario)

**Requiere ejecutar `sql/005_multiusuario.sql` (copia de seguridad antes) y actualizar `config.local.php` (ver `config.example.php`). Sube TODO el backend: casi todos los archivos cambiaron.**

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Usuarios y sesiones | `sql/005_multiusuario.sql` | Tablas `usuarios`, `sesiones` (tokens solo como hash SHA-256) e `intentos_acceso`; `IdUsuario` en presupuestos, categorías, estados, deudas, obligaciones, inversiones, plantilla y configuración; claves únicas por usuario; todo lo existente pasa al usuario 1 | Base para comercializar: cada persona ve solo sus datos | Idempotente; no borra datos |
| Registro / login | `Auth/Registro.php`, `Login.php`, `libAuth.php` | Correo + contraseña (`password_hash`), validación de fortaleza, límite de intentos por correo e IP (429), respuesta igual para correo inexistente o clave errónea | Acceso por usuario | Usuario nuevo recibe estados y categorías básicas |
| Google | `Auth/Google.php`, `libAuth.php` | Verifica el ID token con Google (audiencia, emisor, vigencia, correo verificado); crea o vincula la cuenta | Acceso con Google | Requiere `google_client_ids` en la configuración |
| Sesión | `Auth/Refresh.php`, `Logout.php`, `Perfil.php`, `db.php` | Token de acceso de 1 h + token de renovación de 90 días que rota en cada uso; `db.php` exige `Authorization: Bearer` y expone `$uid`; cierre de sesión y de todas las sesiones | Seguridad: ya no hay clave compartida en el APK | La API key compartida solo sirve si se configura `api_key_usuario` (transición) |
| Cuenta | `Auth/CambiarClave.php`, `EliminarCuenta.php` | Cambiar contraseña (cierra otras sesiones) y eliminar cuenta con todos sus datos | Derecho de supresión (Ley 1581) | Irreversible; exige contraseña y escribir ELIMINAR |
| Cuenta inicial | `Auth/Registro.php`, `config.example.php` | El correo de la migración se reclama con `codigo_cuenta_inicial` o entrando con Google con ese correo | Conservar tus datos actuales | Borrar el código al reclamarla |
| Aislamiento | `lib.php`, `libInversiones.php`, `Presupuesto/*`, `Inversiones/*`, `Deudas/*`, `Inicio/Dashboard.php`, `Estados.php`, `Configuracion/Parametros.php` | ~130 consultas filtran por `IdUsuario`; los hijos verifican su padre; los ids foráneos del cliente se validan; ids ajenos responden como inexistentes | Ningún usuario puede leer ni modificar datos de otro | Probado con dos usuarios en todos los endpoints; respuestas del usuario 1 idénticas a las anteriores |
| Errores de id ajeno | `Cuotas.php`, `Deudas.php`, `Obligaciones.php` | `observar`, `actualizar` y `movimiento` con id inexistente ahora devuelven error (antes `updated:true`) | Coherencia | Solo con ids inexistentes o ajenos |

## 2026-10-04 (4) · Observaciones, plan que se recalcula y parámetros

**Requiere ejecutar `sql/004_observaciones_configuracion.sql` en phpMyAdmin (copia de seguridad antes).**

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Observaciones por cuota | `sql/004_...sql`, `libInversiones.php`, `Inversiones/Cuotas.php` | Columna `PlanPagos.Observaciones` (500); `actualizar` y `cobrar` aceptan `observaciones`; acción nueva `observar`; las cuotas devuelven `observaciones` | Poder anotar algo sobre cada cuota | Campo opcional; contrato anterior intacto |
| Plan que se recalcula | `libInversiones.php` (`invSincronizarPlan`), `Inversiones/inversion.php` | Si cambia la fecha final de una inversión con plazo, las cuotas pendientes se regeneran hasta la nueva fecha (octubre → diciembre: 7 → 9) y `NroCuotas` se actualiza; si se acorta, sobran y se eliminan solo las pendientes; **las cobradas no se tocan** y las observaciones se conservan; responde `plan {total, agregadas, eliminadas}` | Que el número de cuotas siga la fecha | Solo cuando cambia `FechaFin` (tipos con plazo; no acciones ni ganancia fija) |
| Recalcular siguientes | `Inversiones/Cuotas.php` | `actualizar` con `recalcularSiguientes: true` corre las cuotas pendientes siguientes mes a mes desde la nueva fecha | Al mover una fecha, las demás la siguen | Opcional; por defecto no cambia nada |
| Nota en la notificación | `Deudas/Alertas.php`, `lib.php` | `pagarGasto` y `cobrarCuota` aceptan `observaciones` (se guarda en el movimiento / en la cuota) | Escribir una observación al tocar "Ya pagué/Ya cobré" | Opcional |
| Parámetros | `sql/004_...sql`, `lib.php`, `Configuracion/Parametros.php` (nuevo) | Tabla `configuracion` (clave/valor) con días de aviso, día de inicio del mes financiero (1 a 31; en meses cortos empieza el último día), % de alerta del presupuesto; GET/POST validados por rangos | Configurar la app sin tocar código | Sin la migración se usan los valores por defecto |
| Mes financiero | `Inicio/Dashboard.php`, `lib.php` | El mes actual, los días restantes y el gasto diario usan el día de inicio configurado (inicio el 25: del 25 oct al 24 nov es "octubre"); aviso al alcanzar el % del presupuesto configurado; la agenda trae `idInversion` y `mes/anho` | Meses que empiezan el día de pago | Con inicio = 1 todo queda igual que antes |
| Plantilla con check | `Presupuesto/Plantilla.php`, `sql/004_...sql` | Tabla `plantilla_gastos` (nombre + categoría) y acciones `marcar` / `?marcados=1`; si hay gastos marcados la plantilla son exactamente esos (valor y día de su aparición más reciente), si no hay ninguno se mantiene la detección automática | Elegir con un check qué gastos se repiten cada mes | Compatible: sin marcas todo funciona como antes |
| Avisos | `Deudas/Alertas.php` | Los días de anticipación por defecto salen de los parámetros | Configurable desde la app | Igual que antes si no se cambian |

## 2026-10-04 (3) · Alertas con destino

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Alertas | `Deudas/Alertas.php` | Las alertas de cobro incluyen `idInversion`; las de gasto incluyen `mes` y `anho` de su presupuesto | Que al tocar la notificación la app abra directamente la inversión o el presupuesto | Campos nuevos; los anteriores no cambian |

## 2026-10-04 (2) · Resumen para la pantalla de inicio

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Dashboard de inicio | `Inicio/Dashboard.php` (nuevo) | GET `?mes&anho` (por defecto el mes actual en Bogotá): presupuesto (total, gastado, por pagar, restante, gasto diario disponible), top categorías, tendencia 6 meses, deudas, obligaciones, inversiones, agenda de pagos y cobros, hábito de registro (racha y puntaje) y mensajes de ánimo/alerta generados solo con datos reales | Una sola llamada para mostrar "cómo estoy" al abrir la app | Solo lectura; endpoint nuevo |
| Cálculo de inversiones reutilizable | `libInversiones.php`, `Inversiones/Resumen.php` | El cálculo del resumen pasó a `invCalcularResumen()`; `Resumen.php` solo lo invoca | Reutilizarlo en el dashboard sin duplicar | Misma respuesta que antes |

## 2026-10-04 · Inversiones: resumen, plan de cobros y alertas

**Requiere ejecutar `sql/003_inversiones.sql` en phpMyAdmin (copia de seguridad antes).**

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Limpieza de datos | `sql/003_inversiones.sql` | Fechas `0000-00-00` → NULL (cuotas sin cobrar, inversiones sin fecha final); 7 cuotas con estado de *Gastos* pasan a *Pagos > Pendiente*; índice `(IdEstado, FechaPrevistaPago)` | Fechas inválidas rompían lecturas y cálculos | No borra registros; idempotente |
| Lógica de inversiones | `libInversiones.php` (nuevo) | Cuotas por tipo (amortiza, interés fijo, indefinido, ganancia fija, cobranza), saldo, propuesta de cuota, generación del plan, cobro y liquidación automática | Un solo lugar para las reglas | Sin impacto en lo existente |
| Resumen | `Inversiones/Resumen.php` (nuevo) | Lista con avance, próxima cuota y atrasos + estadísticas (capital activo, intereses del mes/año, por cobrar a 30 días, vencido, cobros por mes, capital por tipo) | Pantalla principal de inversiones | Solo lectura |
| Cuotas | `Inversiones/Cuotas.php` (nuevo) | `generar` (con `simular`), `crear`, `actualizar`, `cobrar`, `deshacer`, `eliminar`; GET con `propuesta=anterior\|recalculada` | Crear todas las cuotas pendientes y agregar una nueva basada en la anterior o recalculada | Endpoint nuevo |
| CRUD inversión | `Inversiones/inversion.php` | Corregido el `echo "va a crear"` que corrompía la respuesta JSON; validación completa (tipo, estado, fechas, rangos); campos que no aplican se guardan 0/NULL; `eliminar` borra también las cuotas en una transacción; devuelve fechas nulas como `null` | La respuesta de *crear* no era JSON válido; sin validaciones | Mismo contrato para las pantallas antiguas |
| Alertas | `Deudas/Alertas.php` | Nuevo tipo `cobro` (cuotas por cobrar de inversiones activas, hasta 25) y acción `cobrarCuota` | Avisos de cobro en la barra de notificaciones | La app debe actualizarse para mostrarlos |

## 2026-10-03 · Seguridad y módulo de presupuesto

| Funcionalidad | Archivo | Cambio | Motivo | Impacto |
|---|---|---|---|---|
| Credenciales | `db.php`, `config.example.php`, `.gitignore`, `.htaccess` | Usuario/clave de BD salen del código; se leen de `config.local.php` (fuera de git) | La clave estaba en el repositorio e historial | **Hay que crear `config.local.php` en el servidor y rotar la clave de BD** |
| Autenticación | `db.php` | Exige cabecera `X-API-Key` (comparación en tiempo constante); falla cerrado si no hay configuración | Cualquiera con la URL podía leer/borrar datos | La app debe enviar la clave (ya implementado en `ApiClient`) |
| Manejo de errores | `db.php` | Excepciones SQL → error genérico + log; `display_errors` apagado; errores mysqli uniformes en todas las versiones de PHP | Antes se filtraban rutas/SQL y se rompía el JSON | Mensajes de error más claros, sin detalles internos |
| Presupuestos | `Presupuesto/Presupuestos.php` | Validación de mes/año/valores; montos como entero (`i`) en lugar de `d`; `Mes` ya no se envía como texto; `eliminar` acepta `idPresupuesto` (lo que envía la app) además de `id`; no permite eliminar un presupuesto con gastos (la BD los borraba en cascada); `ExtrasMes` nulo → 0; listas vacías devuelven `[]` | `eliminar` leía `id` y la app enviaba `idPresupuesto` (reportaba éxito sin borrar); riesgo de borrado en cascada; `ExtrasMes` NULL rompía el parseo en la app | Mensajes de éxito sin cambios |
| Gastos | `Presupuesto/Gastos.php` | Validación de nombre/montos; `detalle` indefinido ya no genera warning; errores SQL con mensajes claros; eliminar con movimientos explica el motivo; eliminar inexistente/sin id ya no dice "eliminado" | Mensajes engañosos y SQL expuesto | Sin cambios en rutas/campos |
| Movimientos | `Presupuesto/Movimientos.php` | Valida tipo, valor, fecha real (AAAA-MM-DD) y gasto asociado; no expone SQL | Fechas inválidas / gastos inexistentes producían errores crudos | Sin cambios de contrato |
| Categorías | `Presupuesto/CategoriaGastos.php` | Se elimina el `echo` de depuración; no permite borrar categorías con gastos | Gastos huérfanos desaparecían de listados pero seguían en totales | Mensaje nuevo al intentar borrar una categoría en uso |
| Estados | `Estados.php` | No permite borrar estados en uso (gastos/inversiones/pagos) | Mismo problema de huérfanos | Mensaje nuevo |
| Base de datos | `sql/001_integridad_presupuesto.sql` | UNIQUE (Anho, Mes); FK gastos→categoría/estado; triggers con `COALESCE` y recálculo del gasto anterior al mover un movimiento; recálculo de `valorGastosMovimiento` | Datos descuadrados (gastos 120 y 187) y NULL al borrar el último movimiento | Requiere ejecutar la migración (con respaldo previo) |

- **Mes financiero nombrado por el mes que termina** (`lib.php` `mesFinanciero`/`periodoFinanciero`): con `dia_inicio_mes` = 28, el 28 de septiembre empieza «octubre» (28/sep–27/oct). Día 1 = mes calendario. Afecta Inicio/Dashboard (mes por defecto, días restantes).

- **Inversiones: agregar capital** (`sql/006_aportes_inversion.sql`, `Inversiones/Aportes.php`, `libInversiones.php` `invAportes`, `Cuotas.php` devuelve `aportes`, `inversion.php` borra aportes al eliminar): tabla de aportes (fecha, valor, observación); cada aporte suma al capital de la inversión y al editar/eliminar se ajusta la diferencia. Requiere ejecutar la migración 006.

- **Inicio → «Lo que viene»**: los pagos del presupuesto ahora son solo los del mes que estás viendo con las flechas (antes mostraba los de cualquier mes cercano). Deudas, cobros de inversiones y obligaciones siguen apareciendo siempre. (`Inicio/Dashboard.php`)

- **Inicio → «Lo que viene» clasificado** (`InicioUi.kt`, `Dashboard.php`): los pagos y cobros se agrupan por origen (Presupuesto del mes, Cobros de inversiones, Deudas y tarjetas, Obligaciones anuales) y el servidor envía hasta 6 de cada clase.


- **Prioridad por categoría + orden y agrupación del presupuesto** (`Categoria.kt`, `CategoriasActivity.kt`, `PresupuestoActivity.kt`; servidor `CategoriaGastos.php`, `sql/007_prioridad_categoria.sql`): cada categoría tiene prioridad (Alta, Media, Baja, Sin prioridad). En Presupuesto hay «Orden» (estado, prioridad, fecha límite, mayor valor) y «Agrupar por categoría» con subtotales; la elección se recuerda. Requiere ejecutar la migración 007 antes de subir CategoriaGastos.php.
- **Inicio**: el saludo incluye el nombre del usuario («Buenas tardes, Mauro 👋»). (`InicioUi.kt`)

- **Gastos: errores al guardar más claros** (`Presupuesto/Gastos.php` `mensajeErrorGasto`): el mensaje indica el código de MySQL (y la causa real con `depurar`), y avisa si el gasto ya existe en el presupuesto.

- **Guardado sin movimientos cuenta como separado** (`lib.php` `sqlValorEfectivoGasto`, `Inicio/Dashboard.php`, `Inteligencia/Sugerencias.php`, `saldoSeparadoPorLugar`, `resumenCierrePresupuesto`): un gasto en estado «Guardado» ya está apartado aunque no tenga movimientos, así que cuenta su valor previsto (o los movimientos si son mayores). «Acumulado» sigue contando solo movimientos reales. El cierre del presupuesto ya no considera «abierto» a un Guardado. Sin migración.
- **Inversiones: no guardar en pesos por error** (`Inversiones/inversion.php`): si se crea una inversión en USD y falta la migración 013, el servidor responde con error en vez de guardarla en COP.

- **Acciones: valor actual y reinversión de dividendos** (`sql/015_acciones_valor_reinversion.sql`, `Inversiones/Valor.php` nuevo, `libInversiones.php`, `Inversiones/Cuotas.php`, `Inversiones/Aportes.php`, `Inversiones/inversion.php`): las acciones se trataban como un préstamo (capital «por recuperar») y no permitían saber si ganas o pierdes. Ahora: (1) `Valor.php` guarda el saldo de la plataforma con historial (un registro por día) y `Inversiones.ValorActual`; (2) el resumen devuelve `valorActual`, `ganancia` (= valor actual + todo lo recibido − capital puesto) y `rentabilidad`, y los KPI suman las acciones valoradas; (3) al cobrar un dividendo se puede marcar `reinvertir`: se crea un aporte ligado a la cuota (`aportes_inversion.idPlan`) que suma al capital, y se mantiene solo al editar, deshacer o eliminar la cuota; esos aportes no se editan a mano. Requiere ejecutar la migración 015; sin ella todo sigue funcionando como antes (Valor.php avisa que falta migrar).

- **Tipos de inversión listos para cualquier usuario** (`sql/016_catalogo_tipos_inversion.sql`, `Inversiones/TipoInversion.php`): el catálogo de tipos es global y ningún script lo creaba (una instalación nueva no podía registrar inversiones); además cualquier usuario podía renombrarlo o borrarlo para todos. Ahora 016 crea los 6 tipos con nombre y descripción claros (la descripción es la ayuda del formulario) y la API los deja solo de lectura.

- **Tasa anual (E.A.), tipos y ejemplos** (`sql/016`, `sql/017_tasa_interes_precision.sql`): 017 amplía `Inversiones.Interes` a 4 decimales para guardar la tasa mensual convertida desde una E.A. El tipo 1 pasa a llamarse «Acciones, fondos y cripto» (no hace falta otro tipo: se comporta igual).

- **Guardado: los movimientos son lo que gastas de lo guardado** (`lib.php` `sincronizarGastoEstado` y `sqlSeparadoGasto`, `Inicio/Dashboard.php`, `Inteligencia/Sugerencias.php`): un gasto Guardado sigue Guardado mientras queda algo apartado y pasa solo a Pagado al completar su valor (si se deshace el pago y tenía lugar de guardado, vuelve a Guardado). Lo separado de un Guardado es previsto − gastado (antes los movimientos contaban como ahorro); por eso el saldo del bolsillo baja al pagar. Acumulado no cambia (sus movimientos siguen siendo ahorro). Lo que sobre al cerrar el mes queda en el saldo separado. Sin migración. Ojo: un Guardado que ya tuviera movimientos como «aportes» ahora los cuenta como gastado.
- **Deudas/tarjetas: corregir un movimiento** (`Deudas/Deudas.php` acción `actualizarMovimiento`): valor, fecha y nota de cargos, intereses y abonos manuales sin borrarlos. Los abonos que vienen del presupuesto se corrigen en el movimiento del gasto.

- **Tarjetas con compras en dólares y pesos** (`sql/018_deudas_moneda.sql`, `lib.php` `deudaTieneMoneda`/`sqlSaldoDeuda`/`sqlSoloPesosDeuda`, `Deudas/Deudas.php`, `Inicio/Dashboard.php`, `Inteligencia/Sugerencias.php`): `movimientos_deuda.Moneda` (COP|USD) y `deudas.SaldoInicialUsd`. La tarjeta devuelve `saldoActual` (pesos) y `saldoUsd`, sin convertir ni sumar. `movimiento` y `actualizarMovimiento` aceptan `moneda`; USD solo en tarjetas y los abonos USD no pasan al presupuesto (está en pesos). Dashboard, alertas y totales siguen siendo solo COP; el cupo es en pesos. Sin migrar todo funciona como antes y pedir USD devuelve un error claro. **Subir:** `lib.php`, `Deudas/Deudas.php`, `Inicio/Dashboard.php`, `Inteligencia/Sugerencias.php`.
