<?php
// Pruebas de integración de las cuentas (presupuesto, deudas, obligaciones, lugares, inversiones) contra una base DESECHABLE.
// Nunca contra DEV ni PRD: solo acepta un servidor y una base en 127.0.0.1 cuyo nombre empiece por «aud».
//
//   1. Levantar un MariaDB local vacío y cargar la estructura + los catálogos (ver README, «Pruebas de integración»).
//   2. APPFINANZAS_CONFIG=ruta/config.php  php -S 127.0.0.1:8092 -t .
//   3. APPFINANZAS_CONFIG=ruta/config.php  php tests/integracion.php http://127.0.0.1:8092/AppFinanzas
//
// Cada corrida registra un usuario nuevo y no borra nada. Sale con código 1 si algo no cuadra.

date_default_timezone_set('America/Bogota');
$base = rtrim($argv[1] ?? '', '/');
if (parse_url($base, PHP_URL_HOST) !== '127.0.0.1') { fwrite(STDERR, "Solo se permite 127.0.0.1\n"); exit(2); }
$cfg = require getenv('APPFINANZAS_CONFIG');
if (strpos($cfg['host'], '127.0.0.1') !== 0 || strpos($cfg['db'], 'aud') !== 0) { fwrite(STDERR, "La base debe ser local y llamarse aud*\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$bd = new mysqli($cfg['host'], $cfg['user'], $cfg['password'], $cfg['db'], $cfg['port'] ?? (int)ini_get('mysqli.default_port'));
$bd->set_charset('utf8mb4');

$token = null; $fallos = 0; $total = 0;
function http($metodo, $ruta, $datos = null, $json = true) {
    global $base, $token;
    $c = curl_init("$base/$ruta");
    $cab = $token ? ["Authorization: Bearer $token"] : [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_TIMEOUT => 20]);
    if ($datos !== null) {
        if ($json) { $cab[] = 'Content-Type: application/json'; $datos = json_encode($datos); } else $datos = http_build_query($datos);
        curl_setopt($c, CURLOPT_POSTFIELDS, $datos);
    }
    curl_setopt($c, CURLOPT_HTTPHEADER, $cab);
    $r = curl_exec($c);
    $j = json_decode((string)$r, true);
    return $j ?? $r;
}
function get($r) { return http('GET', $r); }
function post($r, $d) { return http('POST', $r, $d); }
function formu($r, $d) { return http('POST', $r, $d, false); }
function casi($esperado, $real, $nombre) {
    global $fallos, $total;
    $total++;
    $ok = is_numeric($esperado) && is_numeric($real) ? abs($esperado - $real) < 0.006 : $esperado === $real;
    if (!$ok) $fallos++;
    echo ($ok ? '  ok    ' : '  FALLA ') . $nombre . ($ok ? '' : "\n         esperado " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . ', obtenido ' . json_encode($real, JSON_UNESCAPED_UNICODE)) . "\n";
}
function uno($sql) { global $bd; $f = $bd->query($sql)->fetch_row(); return $f ? $f[0] : null; }

$correo = 'aud-' . bin2hex(random_bytes(5)) . '@example.com';
$r = post('Auth/Registro.php', ['correo' => $correo, 'clave' => bin2hex(random_bytes(6)) . 'a1', 'nombre' => 'Auditoria']);
$token = $r['accessToken'] ?? null;
if (!$token) { fwrite(STDERR, 'No se pudo registrar el usuario: ' . json_encode($r) . "\n"); exit(2); }
$uid = (int)uno("SELECT IdUsuario FROM usuarios WHERE Correo = '$correo'");
$est = [];
foreach ($bd->query("SELECT idEstado, TipoEstado, NombreEstado FROM estados WHERE IdUsuario = $uid")->fetch_all(MYSQLI_ASSOC) as $f) $est[$f['TipoEstado'] . '/' . $f['NombreEstado']] = (int)$f['idEstado'];
$cat = (int)uno("SELECT MIN(idCategoriaGastos) FROM categoriagastos WHERE IdUsuario = $uid");
$lugar = (int)uno("SELECT MIN(idLugar) FROM lugares_guardado WHERE IdUsuario = $uid");

$hoy = date('Y-m-d'); $M = (int)date('n'); $A = (int)date('Y');
function mes($k) { global $M, $A; $t = mktime(0, 0, 0, $M + $k, 1, $A); return [(int)date('n', $t), (int)date('Y', $t)]; }
function presupuesto($k, $valor, $extras = 0) {
    global $bd, $uid;
    [$m, $a] = mes($k);
    // Directo a la base: crear meses anteriores por la app exigiría cerrarlos en orden.
    $bd->query("INSERT INTO presupuestos (ValorPresupuesto, ExtrasMes, Anho, Mes, IdUsuario) VALUES ($valor, $extras, $a, $m, $uid)");
    return $bd->insert_id;
}
function gasto($k, $nombre, $previsto, $estado = 'Pendiente', $extra = []) {
    global $est, $cat, $bd, $uid;
    [$m, $a] = mes($k);
    $r = formu('Presupuesto/Gastos.php', $extra + ['accion' => 'insertar', 'NombreGasto' => $nombre, 'CostoPrevisto' => $previsto, 'CostoReal' => 0, 'FechaLimite' => date('Y-m-d', strtotime('+25 days')), 'Mes' => $m, 'Anho' => $a,
        'Observaciones' => '', 'IdEstado' => $est["Gastos/$estado"], 'IdCategoria' => $cat, 'FechaPago' => '']);
    if (strpos((string)(is_string($r) ? $r : json_encode($r)), 'correctamente') === false) echo "  (gasto $nombre: " . json_encode($r, JSON_UNESCAPED_UNICODE) . ")\n";
    return (int)uno("SELECT MAX(g.idGastos) FROM gastos g JOIN presupuestos p ON p.idPresupuesto = g.idPresupuesto WHERE p.IdUsuario = $uid");
}
function editar($id, $cambios) {
    global $bd;
    $g = $bd->query("SELECT * FROM gastos WHERE idGastos = $id")->fetch_assoc();
    if (!$g) return null;
    return formu('Presupuesto/Gastos.php', $cambios + ['accion' => 'editar', 'id' => $id, 'NombreGasto' => $g['NombreGasto'], 'CostoPrevisto' => $g['CostoPrevisto'], 'CostoReal' => $g['CostoReal'],
        'FechaLimite' => (string)$g['FechaLimite'], 'Observaciones' => '', 'IdEstado' => $g['IdEstado'], 'IdCategoria' => $g['IdCategoria'], 'FechaPago' => $g['FechaPago']]);
}
function mov($idGasto, $valor, $tipo = 'Gasto', $extra = []) {
    global $hoy;
    return post('Presupuesto/Movimientos.php', $extra + ['accion' => 'crear', 'tipoMovimiento' => $tipo, 'valorMovimiento' => $valor, 'nombreGasto' => 'x', 'observacionMovimiento' => '', 'fechaMovimiento' => $hoy, 'idGasto' => $idGasto]);
}
function tablero($k = 0) { [$m, $a] = mes($k); return get("Inicio/Dashboard.php?mes=$m&anho=$a"); }
function cifra($k, $c) { [$m, $a] = mes($k); return get("Inicio/DetalleCifra.php?mes=$m&anho=$a&cifra=$c"); }
function estadoDe($id) { return uno("SELECT e.NombreEstado FROM gastos g JOIN estados e ON e.idEstado = g.IdEstado WHERE g.idGastos = $id"); }

echo "1. Ingresos (devoluciones) contra un gasto\n";
presupuesto(0, 1000000);
$g1 = gasto(0, 'Mercado', 200000);
mov($g1, 200000);
casi('Pagado', estadoDe($g1), 'pagar lo previsto deja el gasto Pagado');
$dev = mov($g1, 50000, 'Ingreso');
$t = tablero()['presupuesto'];
casi(150000, $t['pagado'], 'devolución de 50.000: lo gastado baja a 150.000');
casi(850000, $t['restante'], 'devolución de 50.000: te quedan 850.000');
casi(0, $t['porPagar'], 'una devolución no crea una deuda por pagar');
casi('Pagado', estadoDe($g1), 'sigue Pagado tras la devolución');
casi(150000, cifra(0, 'pagado')['total'], 'la traza de «pagado» da lo mismo');
$r = post('Deudas/Alertas.php', ['accion' => 'pagarGasto', 'idGasto' => $g1]);
casi(0, $r['pagado'] ?? null, '«Ya pagué» sobre un gasto Pagado no registra otro pago');
post('Presupuesto/Movimientos.php', ['accion' => 'eliminar', 'idMovimiento' => $dev['id'] ?? 0]);
casi(200000, tablero()['presupuesto']['pagado'], 'borrar la devolución restaura lo gastado');

echo "2. Gasto marcado Pagado a mano\n";
$g2 = gasto(0, 'Arriendo', 300000, 'Pagado');
$t = tablero()['presupuesto'];
casi(500000, $t['pagado'], 'cuenta como gastado aunque no se haya registrado el movimiento');
casi(500000, $t['restante'], 'no infla lo que queda');
casi(1, (int)uno("SELECT COUNT(*) FROM movimientos WHERE idGasto = $g2"), 'queda un solo movimiento de respaldo');
editar($g2, []);
casi(1, (int)uno("SELECT COUNT(*) FROM movimientos WHERE idGasto = $g2"), 'guardar otra vez no lo duplica');
editar($g2, ['CostoPrevisto' => 350000]);
$t = tablero()['presupuesto'];
casi(50000, $t['porPagar'], 'subir el previsto de un gasto Pagado deja visible lo que falta');
casi('En proceso', estadoDe($g2), 'y el gasto vuelve a En proceso');
mov($g2, 50000);
$g2b = gasto(0, 'Luz', 80000);
editar($g2b, ['IdEstado' => $est['Gastos/Pagado'], 'CostoReal' => 75000]);
casi(75000, (float)uno("SELECT valorGastosMovimiento FROM gastos WHERE idGastos = $g2b"), 'si se escribe el valor real, se registra ese y no el previsto');

$sf = gasto(0, 'Sin fecha', 1000, 'Pendiente', ['FechaLimite' => '']);
casi(null, uno("SELECT FechaLimite FROM gastos WHERE idGastos = $sf"), 'sin fecha límite se guarda vacío, no como fecha cero (que saldría vencida)');
editar($sf, ['IdEstado' => $est['Gastos/No aplica']]);

echo "3. Ingresos extra\n";
[$mx, $ax] = mes(-1);
$pAnt = presupuesto(-1, 1000000, 100000);
casi(100000, get("Presupuesto/IngresosExtra.php?idPresupuesto=$pAnt")['total'], 'el extra antiguo sin concepto aparece en el total');
$r = post('Presupuesto/IngresosExtra.php', ['accion' => 'crear', 'idPresupuesto' => $pAnt, 'concepto' => 'Prima', 'valor' => 50000]);
casi(150000, $r['total'], 'agregar 50.000 al extra antiguo de 100.000 da 150.000');
casi(150000, (int)uno("SELECT ExtrasMes FROM presupuestos WHERE idPresupuesto = $pAnt"), 'y queda guardado en el presupuesto');
$r = post('Presupuesto/IngresosExtra.php', ['accion' => 'eliminar', 'idIngresoExtra' => $r['ingresos'][0]['idIngresoExtra']]);
casi(100000, $r['total'], 'quitarlo deja los 100.000 originales');
post('Presupuesto/IngresosExtra.php', ['accion' => 'crear', 'idPresupuesto' => $pAnt, 'concepto' => 'Venta', 'valor' => 30000]);
formu('Presupuesto/Presupuestos.php', ['accion' => 'editar', 'ValorPresupuesto' => 1000000, 'ExtrasMes' => 0, 'Anho' => $ax, 'Mes' => $mx]);
casi(30000, (int)uno("SELECT ExtrasMes FROM presupuestos WHERE idPresupuesto = $pAnt"), 'editar el presupuesto no puede borrar extras con concepto');

echo "4. Obligación anual\n";
$venc = date('Y-m-d', strtotime('+20 days'));
$r = post('Deudas/Obligaciones.php', ['accion' => 'crear', 'nombre' => 'SOAT', 'idCategoria' => $cat, 'valorEstimado' => 500000, 'fechaVencimiento' => $venc, 'ahorradoInicial' => 100000]);
$ob = (int)($r['id'] ?? 0);
casi($ob, (int)uno("SELECT COALESCE(MAX(idObligacion),0) FROM obligaciones WHERE IdUsuario = $uid"), 'crear devuelve el id de la obligación');
$ob = (int)uno("SELECT MAX(idObligacion) FROM obligaciones WHERE IdUsuario = $uid");
$g4 = gasto(0, 'Provisión SOAT', 400000, 'Pendiente', ['idObligacion' => $ob, 'idLugar' => $lugar]);
mov($g4, 400000);
$antes = get('Presupuesto/LugaresGuardado.php')['total'];
casi(400000, $antes, 'lo acumulado queda en el saldo separado');
$r = post('Deudas/Alertas.php', ['accion' => 'pagarObligacion', 'idObligacion' => $ob, 'descontarSeparado' => true]);
$o = get('Deudas/Obligaciones.php')[0];
casi(0, $o['ahorradoInicial'], 'pagar desde la notificación también reinicia lo «ya ahorrado»');
casi(0, $o['ahorrado'], 'el ciclo nuevo empieza en cero');
casi(0, get('Presupuesto/LugaresGuardado.php')['total'], 'lo acumulado que se pagó sale del saldo separado');
$v1 = $o['fechaVencimiento'];
post('Deudas/Alertas.php', ['accion' => 'pagarObligacion', 'idObligacion' => $ob]);
casi($v1, get('Deudas/Obligaciones.php')[0]['fechaVencimiento'], 'un segundo toque no salta otro año');

echo "5. Lugares de guardado\n";
$antes = get('Presupuesto/LugaresGuardado.php')['total'];
$r = post('Presupuesto/LugaresGuardado.php', ['accion' => 'crear', 'nombre' => 'Temporal']);
$l5 = (int)$r['id'];
$g5 = gasto(0, 'Viaje', 100000, 'Guardado', ['idLugar' => $l5]);
mov($g5, 130000);
casi($antes - 30000, get('Presupuesto/LugaresGuardado.php')['total'], 'gastar 30.000 de más descuenta del lugar');
post('Presupuesto/LugaresGuardado.php', ['accion' => 'eliminar', 'idLugar' => $l5]);
casi($antes - 30000, get('Presupuesto/LugaresGuardado.php')['total'], 'eliminar el lugar no cambia el total');
for ($i = 0; $i < 65; $i++) $bd->query("INSERT INTO separado_usos (IdUsuario, idLugar, Fecha, Tipo, Valor) VALUES ($uid, $lugar, '$hoy', 'Ajuste', 1000)");
$lista = array_values(array_filter(get('Presupuesto/LugaresGuardado.php')['lugares'], function ($l) use ($lugar) { return $l['idLugar'] === $lugar; }))[0]['saldo'];
casi($lista, get("Presupuesto/LugaresGuardado.php?origen=1&idLugar=$lugar")['saldo'], 'con más de 60 movimientos, «de dónde sale» da el mismo saldo');

echo "6. Deudas\n";
$dia = (int)date('j');
$dPago = min(28, $dia + 1) > $dia ? min(28, $dia + 1) : $dia;
$d1 = post('Deudas/Deudas.php', ['accion' => 'crear', 'nombre' => 'Préstamo', 'tipo' => 'Prestamo', 'saldoInicial' => 10000000, 'cuotaMensual' => 500000, 'diaPago' => $dPago, 'tasaAnual' => 24])['id'];
$g6 = gasto(0, 'Cuota préstamo', 500000, 'Pendiente', ['idDeuda' => $d1]);
$mv = mov($g6, 100000);
function deuda($id) { return get("Deudas/Deudas.php?id=$id"); }
casi(9900000, deuda($d1)['saldoActual'], 'el pago del gasto baja la deuda una sola vez');
casi(false, deuda($d1)['pagoCubierto'], 'un abono de 100.000 no cubre una cuota de 500.000');
mov($g6, 400000);
casi(true, deuda($d1)['pagoCubierto'], 'al completar la cuota el pago queda cubierto');
mov($g6, 20000, 'Ingreso');
casi(9500000, deuda($d1)['saldoActual'], 'una devolución en el gasto no se trata como abono');
$d2 = post('Deudas/Deudas.php', ['accion' => 'crear', 'nombre' => 'Tarjeta USD', 'tipo' => 'Tarjeta', 'saldoInicial' => 0, 'saldoInicialUsd' => 200, 'diaPago' => $dPago])['id'];
$t = tablero();
casi(200, $t['deudas']['totalUsd'] ?? null, 'Inicio informa lo que se debe en dólares');
$conUsd = array_filter($t['agenda'], function ($i) use ($d2) { return $i['tipo'] === 'deuda' && $i['id'] === $d2; });
if ($dPago >= $dia) casi(1, count($conUsd), 'y avisa el pago de una tarjeta que solo debe dólares');
$r = post('Deudas/Deudas.php', ['accion' => 'movimiento', 'idDeuda' => $d1, 'tipo' => 'Interes', 'valor' => 150000000, 'fecha' => $hoy]);
casi(false, isset($r['error']), 'admite un cargo de más de 100 millones');
$bol = gasto(0, 'Ahorro', 50000, 'Acumulado');
$r = post('Deudas/Deudas.php', ['accion' => 'movimiento', 'idDeuda' => $d2, 'tipo' => 'Abono', 'valor' => 10000, 'fecha' => $hoy, 'idGasto' => $bol, 'desdeBolsillo' => true]);
casi(true, isset($r['error']), 'no deja pagar una deuda sumando a un gasto Acumulado');

echo "7. Coherencia entre pantallas\n";
$na = gasto(0, 'No va', 777000, 'No aplica');
$v1 = gasto(0, 'Vencido A', 100000, 'Pendiente', ['FechaLimite' => date('Y-m-d', strtotime('-2 days'))]);
$v2 = gasto(0, 'Vencido B', 50000, 'Pendiente', ['FechaLimite' => date('Y-m-d', strtotime('-2 days'))]);
$bd->query("UPDATE gastos SET valorGastosMovimiento = 80000 WHERE idGastos = $v2"); // pagado de más y aún abierto
$t = tablero();
casi(100000, $t['presupuesto']['valorVencido'], 'un gasto pagado de más no esconde otro vencido');
$bd->query("UPDATE gastos SET valorGastosMovimiento = 0 WHERE idGastos = $v2");
$t = tablero();
$p = $t['presupuesto'];
casi($p['pagado'], end($t['tendencia'])['gastado'], 'la tendencia y el resumen dicen el mismo gastado');
foreach (['pagado', 'porPagar', 'previsto', 'guardado', 'acumulado'] as $c) casi($p[$c], cifra(0, $c)['total'], "la traza de «{$c}» suma lo del encabezado");
casi($p['separadoSaldo'], cifra(0, 'separado')['total'], 'la traza de «separado» suma lo del encabezado');
casi($p['total'], $p['pagado'] + $p['restante'], 'presupuesto = pagado + lo que queda');
$margen = $p['total'] - $p['pagado'] - $p['porPagar'];
[$m0, $a0] = mes(0);
$textos = json_encode(get("Inteligencia/Sugerencias.php?mes=$m0&anho=$a0")['sugerencias'], JSON_UNESCAPED_UNICODE);
$cop = '$' . number_format(round(abs($margen)), 0, ',', '.');
casi(true, strpos($textos, $cop) !== false, "las sugerencias usan el mismo margen que el resumen ($cop)");

echo "8. Inversiones\n";
$fondo = function () { return get('Inversiones/Fondo.php')['fondo']; };
post('Inversiones/Fondo.php', ['accion' => 'ingreso', 'valor' => 10000000, 'fecha' => $hoy]);
$inv = function ($d) use ($est) { return post('Inversiones/inversion.php', $d + ['accion' => 'crear', 'CapitalInvertido' => 1200000, 'Interes' => 2, 'NroCuotas' => 3, 'CuotaPactada' => 0, 'PeriodicidadPagoDividendos' => 1, 'idEstado' => $est['Inversion/Desembolsado']]); };
$anho = $A + 1;
$i1 = $inv(['Nombre' => 'Fin de mes', 'IdTipo' => 3, 'FechaInicio' => "$anho-01-31", 'FechaFin' => "$anho-04-30"])['id'];
$r = post('Inversiones/Cuotas.php', ['accion' => 'generar', 'idInversion' => $i1]);
$fechas = array_column($r['cuotas'] ?? [], 'fechaPrevista');
casi([date('Y-m-t', strtotime("$anho-02-01")), "$anho-03-31", "$anho-04-30"], $fechas, 'cuotas de un préstamo del día 31 caen a fin de mes');
post('Inversiones/inversion.php', ['accion' => 'actualizar', 'idInversion' => $i1, 'Nombre' => 'Fin de mes', 'IdTipo' => 3, 'CapitalInvertido' => 1200000, 'FechaInicio' => "$anho-01-31", 'FechaFin' => "$anho-07-31", 'Interes' => 2, 'NroCuotas' => 3, 'CuotaPactada' => 0, 'PeriodicidadPagoDividendos' => 1, 'idEstado' => $est['Inversion/Desembolsado']]);
$c = get("Inversiones/Cuotas.php?idInversion=$i1")['cuotas'];
casi(6, count($c), 'ampliar el plazo de abril a julio da 6 cuotas');
casi(1200000, array_sum(array_column($c, 'capital')), 'las cuotas devuelven exactamente el capital');
post('Deudas/Alertas.php', ['accion' => 'cobrarCuota', 'idPlan' => $c[0]['idPlan']]);
$bd->query("UPDATE PlanPagos SET FechaRealPago = '2026-01-05' WHERE idPlan = {$c[0]['idPlan']}");
post('Deudas/Alertas.php', ['accion' => 'cobrarCuota', 'idPlan' => $c[0]['idPlan']]);
casi('2026-01-05', uno("SELECT FechaRealPago FROM PlanPagos WHERE idPlan = {$c[0]['idPlan']}"), 'repetir el cobro no cambia su fecha');
casi(8824000, $fondo()['disponible'], 'fondo: 10.000.000 − 1.200.000 + 24.000 de interés');
casi(10024000, $fondo()['patrimonio'], 'patrimonio = lo aportado + lo ganado');
$bd->query("INSERT INTO estados (TipoEstado, NombreEstado, ColorEstado, IdUsuario) VALUES ('Inversion', 'En proceso', 0, $uid)");
$ep = $bd->insert_id;
$inv(['Nombre' => 'Por desembolsar', 'IdTipo' => 3, 'FechaInicio' => $hoy, 'FechaFin' => "$anho-12-31", 'CapitalInvertido' => 1000000, 'idEstado' => $ep]);
casi(10024000, $fondo()['patrimonio'], 'una inversión En proceso no hace desaparecer el dinero del patrimonio');
$r = post('Inversiones/Fondo.php', ['accion' => 'retiro', 'valor' => 50000000, 'fecha' => $hoy]);
casi(true, isset($r['error']), 'no deja retirar más de lo que hay en el fondo');
$pat = $fondo()['patrimonio'];
$sepAntes = get('Presupuesto/LugaresGuardado.php')['total'];
$gf = gasto(0, 'Aporte al fondo', 200000, 'Acumulado');
$bd->query("UPDATE gastos SET AporteFondo = 1 WHERE idGastos = $gf");
mov($gf, 200000);
casi($pat + 200000, $fondo()['patrimonio'], 'el aporte del presupuesto entra al fondo');
casi($sepAntes, get('Presupuesto/LugaresGuardado.php')['total'], 'y no se cuenta además en el saldo separado');

$t = tablero()['presupuesto'];
casi($t['total'] - $t['pagado'], $t['restante'], 'con el aporte al fondo el resumen sigue cuadrando');
casi(200000 + $t['guardado'] + $t['acumulado'], $t['ahorrado'], 'el aporte al fondo cuenta como ahorro, no como consumo');

echo "9. Movimientos que cambian y duplicados\n";
$ga = gasto(0, 'Origen', 90000); $gb = gasto(0, 'Destino', 60000);
$m9 = mov($ga, 60000)['id'];
post('Presupuesto/Movimientos.php', ['accion' => 'actualizar', 'idMovimiento' => $m9, 'tipoMovimiento' => 'Gasto', 'valorMovimiento' => 60000, 'nombreGasto' => 'x', 'observacionMovimiento' => '', 'fechaMovimiento' => $hoy, 'idGasto' => $gb]);
casi('Pendiente', estadoDe($ga), 'mover un pago a otro gasto devuelve el primero a Pendiente');
casi('Pagado', estadoDe($gb), 'y deja Pagado el segundo');
casi(0, (float)uno("SELECT valorGastosMovimiento FROM gastos WHERE idGastos = $ga"), 'sin valor en el primero');
mov($ga, 60000);
editar($ga, ['CostoPrevisto' => 60000]);
casi('Pagado', estadoDe($ga), 'bajar el previsto hasta lo pagado lo deja Pagado');
$d9 = post('Deudas/Deudas.php', ['accion' => 'crear', 'nombre' => 'Banco B', 'tipo' => 'Prestamo', 'saldoInicial' => 1000000, 'cuotaMensual' => 100000, 'diaPago' => $dia])['id'];
$enAgenda = function () use ($d9) { return count(array_filter(tablero()['agenda'], function ($i) use ($d9) { return strpos($i['titulo'], 'Banco B') !== false; })); };
casi(1, $enAgenda(), 'la cuota de hoy sale en la agenda');
$g9 = gasto(0, 'Cuota Banco B', 100000, 'Pendiente', ['idDeuda' => $d9, 'FechaLimite' => $hoy]);
casi(1, $enAgenda(), 'con su gasto en el presupuesto sigue saliendo una sola vez');
editar($g9, ['IdEstado' => $est['Gastos/Pagado']]);
casi(900000, deuda($d9)['saldoActual'], 'marcarlo Pagado a mano baja la deuda');
casi(0, $enAgenda(), 'y deja de avisarlo');
$t = tablero();
casi(1, round(array_sum(array_column($t['categorias'], 'valor')) / $t['presupuesto']['pagado'], 4), 'las categorías suman lo mismo que «Pagado»');
$suma = (float)uno("SELECT SUM(ABS(g.valorGastosMovimiento - COALESCE((SELECT SUM(CASE WHEN m.tipoMovimiento = 'Ingreso' THEN -ABS(m.valorMovimiento) ELSE m.valorMovimiento END) FROM movimientos m WHERE m.idGasto = g.idGastos), 0)))
    FROM gastos g JOIN presupuestos p ON p.idPresupuesto = g.idPresupuesto WHERE p.IdUsuario = $uid");
casi(0, $suma, 'ningún gasto quedó descuadrado de sus movimientos');

echo "10. Centavos en compras, en pesos y en dólares\n";
$g10 = gasto(0, 'Compra con centavos', 12500.50);
casi(12500.50, uno("SELECT CostoPrevisto FROM gastos WHERE idGastos = $g10"), 'el gasto guarda los centavos');
mov($g10, 12500.10);
casi('En proceso', estadoDe($g10), 'si faltan 40 centavos no queda Pagado');
mov($g10, 0.40);
casi('Pagado', estadoDe($g10), 'al completar los centavos queda Pagado');
casi(12500.50, uno("SELECT valorGastosMovimiento FROM gastos WHERE idGastos = $g10"), 'y suma exacto');
$t10 = post('Deudas/Deudas.php', ['accion' => 'crear', 'nombre' => 'Tarjeta centavos', 'tipo' => 'Tarjeta', 'saldoInicial' => 0.25, 'saldoInicialUsd' => 12.50])['id'];
post('Deudas/Deudas.php', ['accion' => 'movimiento', 'idDeuda' => $t10, 'tipo' => 'Cargo', 'valor' => 12500.50, 'fecha' => $hoy, 'moneda' => 'COP']);
post('Deudas/Deudas.php', ['accion' => 'movimiento', 'idDeuda' => $t10, 'tipo' => 'Cargo', 'valor' => 12.99, 'fecha' => $hoy, 'moneda' => 'USD']);
casi(12500.75, deuda($t10)['saldoActual'], 'compra en pesos con centavos en la tarjeta');
casi(25.49, deuda($t10)['saldoUsd'], 'compra en dólares con centavos en la tarjeta');
$g11 = gasto(0, 'Compra en dólares', 54125.45);
$m11 = mov($g11, 54125.45, 'Gasto', ['moneda' => 'USD', 'valorOriginal' => 12.99])['id'];
casi([54125.45, 12.99, 4166.7013], array_map('floatval', $bd->query("SELECT valorMovimiento, ValorOriginal, TasaCambio FROM movimientos WHERE idMovimiento = $m11")->fetch_row()), 'movimiento en dólares: pesos, dólares y tasa exactos');

echo "11. Exportar\n";
$txt = get('Configuracion/Exportar.php')['texto'];
$p = tablero()['presupuesto'];
casi(true, strpos($txt, 'previsto en gastos $' . number_format($p['previsto'], 0, ',', '.') . ' COP, pagado $' . number_format($p['pagado'], 0, ',', '.')) !== false, 'el archivo exportado dice el mismo previsto y pagado que el Inicio');

echo "12. Origen de los movimientos (SMS / notificación) y huella anti-duplicados\n";
$tieneOrigen = (int)uno("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'movimientos' AND column_name IN ('Origen','HuellaCaptura')") === 2;
$g12 = gasto(0, 'Compra capturada', 50000);
$m12 = mov($g12, 20000)['id'] ?? null;
casi(true, $m12 > 0, 'sin origen se sigue creando como siempre');
if ($tieneOrigen) {
    casi('manual', uno("SELECT Origen FROM movimientos WHERE idMovimiento = $m12"), 'sin origen queda «manual»');
    $h = hash('sha256', 'prueba-' . $correo);
    $r1 = mov($g12, 15000, 'Gasto', ['origen' => 'sms', 'huellaCaptura' => $h]);
    casi('sms', uno("SELECT Origen FROM movimientos WHERE idMovimiento = " . (int)($r1['id'] ?? 0)), 'se guarda el origen sms');
    casi($h, uno("SELECT HuellaCaptura FROM movimientos WHERE idMovimiento = " . (int)($r1['id'] ?? 0)), 'y su huella');
    $r2 = mov($g12, 15000, 'Gasto', ['origen' => 'notificacion', 'huellaCaptura' => strtoupper($h)]);
    casi(true, ($r2['duplicado'] ?? false) === true && ($r2['id'] ?? 0) === $r1['id'], 'la misma huella (por notificación) no duplica: devuelve el id existente');
    casi(35000, uno("SELECT valorGastosMovimiento FROM gastos WHERE idGastos = $g12"), 'el gasto suma solo una vez');
    casi('notificacion', uno("SELECT Origen FROM movimientos WHERE idMovimiento = " . (int)(mov($g12, 1000, 'Gasto', ['origen' => 'notificacion'])['id'] ?? 0)), 'origen notificación sin huella');
    $lista = get("Presupuesto/Movimientos.php?id=" . (int)$r1['id']);
    casi('sms', $lista[0]['origen'] ?? null, 'la consulta devuelve el origen');
} else {
    echo "  (sin migración 029: solo se comprueba que lo manual sigue igual)\n";
    casi('Falta ejecutar la migración 029 (origen de los movimientos) en la base de datos.', mov($g12, 1000, 'Gasto', ['origen' => 'sms'])['error'] ?? null, 'pedir origen sms sin la migración da un error claro');
}
casi('Origen no válido', mov($g12, 1000, 'Gasto', ['origen' => 'correo'])['error'] ?? null, 'origen desconocido se rechaza');
casi('La huella de captura no es válida', mov($g12, 1000, 'Gasto', ['origen' => 'sms', 'huellaCaptura' => 'abc'])['error'] ?? null, 'huella mal formada se rechaza');

echo "\n" . ($fallos ? "$fallos de $total pruebas FALLARON\n" : "$total pruebas OK\n");
exit($fallos ? 1 : 0);
