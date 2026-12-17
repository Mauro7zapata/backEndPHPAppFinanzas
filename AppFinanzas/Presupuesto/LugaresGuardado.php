<?php
require_once("../db.php");
require_once(__DIR__ . '/../lib.php');

header('Content-Type: application/json; charset=utf-8');

// Catálogo «lugares de guardado»: dónde tiene el usuario el dinero de los gastos Guardado/Acumulado
// (bolsillo físico, bolsillo Nequi, meta Nequi...). Requiere la migración 012.
//
//   GET  LugaresGuardado.php                -> {lugares:[{idLugar, nombre, guardado, acumulado, usado, ajuste, excedente, saldo, gastos}],
//                                               sinLugar:{...igual}, total}   (saldo = guardado + acumulado + ajuste - usado - excedente, de todos los meses)
//        excedente = lo que los gastos conectados al lugar gastaron de más (sale del lugar). saldo < 0 = descuadre.
//   GET  LugaresGuardado.php?historial=1&idLugar=ID -> {movimientos:[{idUso, fecha, tipo (Uso|Ajuste), valor, nota}]}  (idLugar 0 = sin lugar)
//   GET  LugaresGuardado.php?origen=1&idLugar=ID -> {gastos:[{idGasto, nombre, estado, mes, anho, previsto, movimientos, aporte}], movimientos:[...como historial, sin límite],
//                                                   aportado, usado, ajuste, saldo}   «de dónde sale el saldo»: cada gasto Guardado/Acumulado que aporta + usos y ajustes
//        Cada lugar trae también banco (Nequi, Bancolombia, Físico… o null) y tipo (Bolsillo | Meta | Otro) si se ejecutó la migración 024.
//   POST (JSON) accion: crear {nombre, banco?, tipo?} | renombrar {idLugar, nombre} | actualizar {idLugar, nombre, banco?, tipo?} | eliminar {idLugar}
//        usar     {idLugar, valor, fecha?, nota?}   sacas dinero de lo guardado (migración 014)
//        corregir {idLugar, saldoReal, nota?}       declaras cuánto tienes de verdad ahí; la diferencia queda como ajuste
//        eliminarMovimiento {idUso}
//        Al eliminar un lugar, los gastos que lo usaban quedan «sin lugar» (no se pierde ningún dato).
//
// guardado / acumulado = movimientos de gastos en esos estados (todos los meses); usado y ajuste vienen de separado_usos.

define('MSG_MIGRACION_012', 'Falta ejecutar la migración 012 en la base de datos');

function nombreLugarValido($nombre) {
    $n = mb_substr(trim((string)$nombre), 0, 60, 'UTF-8');
    return $n === '' ? null : $n;
}

const TIPOS_LUGAR = ['Bolsillo', 'Meta', 'Otro'];

// true si existe la migración 024 (lugares_guardado.Banco y .Tipo). Sin ella el servidor sigue funcionando sin clasificación.
function lugaresTieneClasificacion() {
    global $mysql;
    static $tiene = null;
    if ($tiene === null) {
        $r = $mysql->query("SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'lugares_guardado' AND column_name IN ('Banco','Tipo')");
        $tiene = $r && (int)$r->fetch_assoc()['n'] === 2;
    }
    return $tiene;
}

// Banco: texto libre corto («Nequi», «Bancolombia», «Físico»…); vacío = sin banco.
function bancoLugarValido($v) {
    $b = mb_substr(trim((string)$v), 0, 40, 'UTF-8');
    return $b === '' ? null : $b;
}

function tipoLugarValido($v) {
    $t = trim((string)$v);
    foreach (TIPOS_LUGAR as $ok) if (mb_strtolower($ok, 'UTF-8') === mb_strtolower($t, 'UTF-8')) return $ok;
    return 'Bolsillo';
}

function detalleLugares() {
    global $mysql, $uid;

    $cols = lugaresTieneClasificacion() ? ", Banco, Tipo" : ", NULL AS Banco, 'Bolsillo' AS Tipo";
    $q = $mysql->prepare("SELECT idLugar, Nombre$cols FROM lugares_guardado WHERE IdUsuario = ? ORDER BY Nombre");
    $q->bind_param('i', $uid);
    $q->execute();
    $filasLugares = $q->get_result()->fetch_all(MYSQLI_ASSOC); // leer antes de lanzar otras consultas
    $saldos = saldoSeparadoPorLugar();
    $fila = function ($id, $nombre, $v, $banco = null, $tipo = 'Bolsillo') {
        $v = $v ?? ['guardado' => 0.0, 'acumulado' => 0.0, 'usado' => 0.0, 'ajuste' => 0.0, 'excedente' => 0.0, 'gastos' => 0, 'saldo' => 0.0];
        return ['idLugar' => $id, 'nombre' => $nombre, 'banco' => $banco, 'tipo' => $tipo, 'guardado' => $v['guardado'], 'acumulado' => $v['acumulado'],
            'usado' => $v['usado'], 'ajuste' => $v['ajuste'], 'excedente' => $v['excedente'], 'saldo' => $v['saldo'], 'total' => $v['saldo'], 'gastos' => $v['gastos']];
    };
    $lugares = [];
    $total = 0.0;
    foreach ($filasLugares as $l) {
        $id = (int)$l['idLugar'];
        $lugares[] = $fila($id, $l['Nombre'], $saldos[$id] ?? null, $l['Banco'], $l['Tipo']);
        $total += ($saldos[$id]['saldo'] ?? 0.0);
        unset($saldos[$id]);
    }
    // Lo que queda en $saldos[0] (y de lugares ya borrados) es «sin lugar asignado».
    $sin = ['guardado' => 0.0, 'acumulado' => 0.0, 'usado' => 0.0, 'ajuste' => 0.0, 'excedente' => 0.0, 'gastos' => 0, 'saldo' => 0.0];
    foreach ($saldos as $v) foreach ($sin as $k => $_) $sin[$k] += $v[$k];
    $total += $sin['saldo'];
    return ['lugares' => $lugares, 'sinLugar' => $fila(0, 'Sin lugar asignado', $sin), 'total' => round($total, 2)];
}

// Últimos movimientos del saldo (usos y ajustes) de un lugar (0 = sin lugar), del más reciente al más antiguo.
function historialLugar($idLugar) {
    global $mysql, $uid;
    if (!separadoTieneUsos()) return [];
    $q = $mysql->prepare("SELECT idUso, Fecha, Tipo, Valor, Nota FROM separado_usos
        WHERE IdUsuario = ? AND COALESCE(idLugar, 0) = ? ORDER BY Fecha DESC, idUso DESC LIMIT 60");
    $q->bind_param('ii', $uid, $idLugar);
    $q->execute();
    $res = [];
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $m) {
        $res[] = ['idUso' => (int)$m['idUso'], 'fecha' => $m['Fecha'], 'tipo' => $m['Tipo'], 'valor' => (float)$m['Valor'], 'nota' => $m['Nota']];
    }
    return $res;
}

// «De dónde sale el saldo» de un lugar (0 = sin lugar): los gastos Guardado/Acumulado que aportan (con su mes) más los usos y ajustes.
// Los gastos que gastaron de más (excedente) también salen, con aporte negativo: ese excedente se sacó del lugar.
// Usa exactamente la misma fórmula que saldoSeparadoPorLugar (sqlSeparadoGasto - sqlExcedenteGasto), por eso aporte + ajustes - usado = saldo.
function origenLugar($idLugar) {
    global $mysql, $uid;
    $colLugar = gastosTieneLugar() ? "COALESCE(g.idLugar, 0)" : "0";
    $excedente = gastosTieneLugar() ? sqlExcedenteGasto() : "0";
    $q = $mysql->prepare("SELECT g.idGastos, g.NombreGasto, e.NombreEstado, p.Mes, p.Anho, g.CostoPrevisto, g.valorGastosMovimiento,
            " . sqlSeparadoGasto() . " AS separado, $excedente AS excedente
        FROM gastos g INNER JOIN presupuestos p ON p.idPresupuesto = g.idPresupuesto
        INNER JOIN estados e ON e.idEstado = g.IdEstado AND e.IdUsuario = p.IdUsuario
        WHERE p.IdUsuario = ? AND (e.NombreEstado IN ('Guardado', 'Acumulado') OR $excedente > 0) AND $colLugar = ?
        ORDER BY p.Anho DESC, p.Mes DESC, g.NombreGasto");
    $q->bind_param('ii', $uid, $idLugar);
    $q->execute();
    $gastos = [];
    $aportado = 0.0;
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
        $aporte = (float)$f['separado'] - (float)$f['excedente'];
        $aportado += $aporte;
        $gastos[] = ['idGasto' => (int)$f['idGastos'], 'nombre' => $f['NombreGasto'], 'estado' => $f['NombreEstado'],
            'mes' => (int)$f['Mes'], 'anho' => (int)$f['Anho'], 'previsto' => (float)$f['CostoPrevisto'],
            'movimientos' => (float)$f['valorGastosMovimiento'], 'aporte' => $aporte, 'excedente' => round((float)$f['excedente'], 2)];
    }
    $movs = historialLugar($idLugar);
    // Los totales salen de TODOS los usos y ajustes; la lista que se muestra solo trae los 60 más recientes.
    $usado = 0.0; $ajuste = 0.0;
    if (separadoTieneUsos()) {
        $q = $mysql->prepare("SELECT COALESCE(SUM(CASE WHEN Tipo = 'Uso' THEN Valor ELSE 0 END), 0) AS usado, COALESCE(SUM(CASE WHEN Tipo = 'Uso' THEN 0 ELSE Valor END), 0) AS ajuste
            FROM separado_usos WHERE IdUsuario = ? AND COALESCE(idLugar, 0) = ?");
        $q->bind_param('ii', $uid, $idLugar);
        $q->execute();
        $t = $q->get_result()->fetch_assoc();
        $usado = (float)$t['usado']; $ajuste = (float)$t['ajuste'];
    }
    return ['gastos' => $gastos, 'movimientos' => $movs, 'aportado' => round($aportado, 2), 'usado' => round($usado, 2),
        'ajuste' => round($ajuste, 2), 'saldo' => round($aportado + $ajuste - $usado, 2)];
}

function lugarDelUsuarioOCero($v) {
    $id = appfinanzas_entero($v);
    if ($id === null || $id <= 0) return 0;
    return appfinanzas_es_propio('lugares_guardado', $id) ? $id : -1;
}

function registrarMovimientoSeparado($idLugar, $tipo, $valor, $fecha, $nota) {
    global $mysql, $uid;
    $nota = $nota === null ? null : mb_substr(trim((string)$nota), 0, 250, 'UTF-8');
    if ($nota === '') $nota = null;
    $lugar = $idLugar > 0 ? $idLugar : null;
    $q = $mysql->prepare("INSERT INTO separado_usos (IdUsuario, idLugar, Fecha, Tipo, Valor, Nota) VALUES (?, ?, ?, ?, ?, ?)");
    $q->bind_param('iissds', $uid, $lugar, $fecha, $tipo, $valor, $nota);
    $q->execute();
    return $mysql->insert_id;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        if (isset($_GET['origen'])) {
            $l = lugarDelUsuarioOCero($_GET['idLugar'] ?? 0);
            echo json_encode($l < 0 ? ['error' => 'El lugar no existe'] : origenLugar($l), JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (isset($_GET['historial'])) {
            $l = lugarDelUsuarioOCero($_GET['idLugar'] ?? 0);
            echo json_encode($l < 0 ? ['error' => 'El lugar no existe'] : ['movimientos' => historialLugar($l)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(detalleLugares(), JSON_UNESCAPED_UNICODE);
    } catch (mysqli_sql_exception $ex) {
        error_log('[AppFinanzas] LugaresGuardado.php GET: ' . $ex->getMessage());
        echo json_encode(['error' => MSG_MIGRACION_012]);
    }
    exit;
}

$d = json_decode(file_get_contents('php://input'), true);
if (!is_array($d)) $d = $_POST;

try {
    switch ($d['accion'] ?? '') {
        case 'crear':
            $nombre = nombreLugarValido($d['nombre'] ?? '');
            if ($nombre === null) { echo json_encode(['error' => 'Escribe el nombre del lugar']); break; }
            if (lugaresTieneClasificacion()) {
                $banco = bancoLugarValido($d['banco'] ?? null); $tipo = tipoLugarValido($d['tipo'] ?? 'Bolsillo');
                $q = $mysql->prepare("INSERT INTO lugares_guardado (IdUsuario, Nombre, Banco, Tipo) VALUES (?, ?, ?, ?)");
                $q->bind_param('isss', $uid, $nombre, $banco, $tipo);
            } else {
                $q = $mysql->prepare("INSERT INTO lugares_guardado (IdUsuario, Nombre) VALUES (?, ?)");
                $q->bind_param('is', $uid, $nombre);
            }
            $q->execute();
            echo json_encode(['id' => $mysql->insert_id]);
            break;

        case 'actualizar': // nombre + clasificación (banco y tipo) de un lugar
            $id = appfinanzas_entero($d['idLugar'] ?? null);
            $nombre = nombreLugarValido($d['nombre'] ?? '');
            if ($id === null || $id <= 0 || $nombre === null) { echo json_encode(['error' => 'Datos no válidos']); break; }
            if (lugaresTieneClasificacion()) {
                $banco = bancoLugarValido($d['banco'] ?? null); $tipo = tipoLugarValido($d['tipo'] ?? 'Bolsillo');
                $q = $mysql->prepare("UPDATE lugares_guardado SET Nombre = ?, Banco = ?, Tipo = ? WHERE idLugar = ? AND IdUsuario = ?");
                $q->bind_param('sssii', $nombre, $banco, $tipo, $id, $uid);
            } else {
                $q = $mysql->prepare("UPDATE lugares_guardado SET Nombre = ? WHERE idLugar = ? AND IdUsuario = ?");
                $q->bind_param('sii', $nombre, $id, $uid);
            }
            $q->execute();
            echo json_encode(['updated' => true]);
            break;

        case 'renombrar':
            $id = appfinanzas_entero($d['idLugar'] ?? null);
            $nombre = nombreLugarValido($d['nombre'] ?? '');
            if ($id === null || $id <= 0 || $nombre === null) { echo json_encode(['error' => 'Datos no válidos']); break; }
            $q = $mysql->prepare("UPDATE lugares_guardado SET Nombre = ? WHERE idLugar = ? AND IdUsuario = ?");
            $q->bind_param('sii', $nombre, $id, $uid);
            $q->execute();
            echo json_encode(['updated' => true]);
            break;

        case 'eliminar':
            $id = appfinanzas_entero($d['idLugar'] ?? null);
            if ($id === null || $id <= 0) { echo json_encode(['error' => 'Identificador no válido']); break; }
            $borrado = enTransaccion(function () use ($mysql, $uid, $id) {
                $antes = saldoSeparadoTotal();
                $q = $mysql->prepare("DELETE FROM lugares_guardado WHERE idLugar = ? AND IdUsuario = ?");
                $q->bind_param('ii', $id, $uid);
                $q->execute();
                if ($q->affected_rows <= 0) return false;
                // Los gastos quedan «sin lugar» y su excedente deja de restar: sin este ajuste, borrar el lugar crearía dinero.
                $dif = round($antes - saldoSeparadoTotal(), 2);
                if (abs($dif) >= 0.005 && separadoTieneUsos()) registrarMovimientoSeparado(0, 'Ajuste', $dif, date('Y-m-d'), 'Excedente de un lugar eliminado');
                return true;
            });
            echo json_encode(['deleted' => $borrado]);
            break;

        case 'usar':
        case 'corregir':
            if (!separadoTieneUsos()) { echo json_encode(['error' => 'Falta ejecutar la migración 014 en la base de datos']); break; }
            $l = lugarDelUsuarioOCero($d['idLugar'] ?? 0);
            if ($l < 0) { echo json_encode(['error' => 'El lugar no existe']); break; }
            $fecha = $d['fecha'] ?? date('Y-m-d');
            if (!appfinanzas_fecha_valida($fecha)) { echo json_encode(['error' => 'La fecha no es válida (AAAA-MM-DD)']); break; }
            if ($d['accion'] === 'usar') {
                $v = $d['valor'] ?? null;
                if ($v === null || $v === '' || !is_numeric($v) || (float)$v <= 0 || (float)$v >= 100000000000) { echo json_encode(['error' => 'El valor debe ser mayor que cero']); break; }
                $id = registrarMovimientoSeparado($l, 'Uso', round((float)$v, 2), $fecha, $d['nota'] ?? null);
                $saldo = (saldoSeparadoPorLugar()[$l]['saldo'] ?? 0.0);
                echo json_encode(['id' => $id, 'saldoLugar' => $saldo]);
            } else {
                // El usuario declara cuánto tiene de verdad en ese lugar; la diferencia con lo calculado queda como ajuste.
                $real = $d['saldoReal'] ?? null;
                if ($real === null || $real === '' || !is_numeric($real) || (float)$real < 0 || (float)$real >= 100000000000) { echo json_encode(['error' => 'Escribe cuánto tienes ahí hoy (0 o más)']); break; }
                $actual = (saldoSeparadoPorLugar()[$l]['saldo'] ?? 0.0);
                $dif = round((float)$real - $actual, 2);
                if (abs($dif) < 0.005) { echo json_encode(['ajuste' => 0.0, 'saldoLugar' => $actual]); break; }
                registrarMovimientoSeparado($l, 'Ajuste', $dif, $fecha, trim((string)($d['nota'] ?? '')) !== '' ? $d['nota'] : 'Corrección de saldo (la app calculaba ' . number_format($actual, 0, ',', '.') . ')');
                echo json_encode(['ajuste' => $dif, 'saldoLugar' => round((float)$real, 2)]);
            }
            break;

        case 'eliminarMovimiento':
            $id = appfinanzas_entero($d['idUso'] ?? null);
            if ($id === null || $id <= 0) { echo json_encode(['error' => 'Identificador no válido']); break; }
            $q = $mysql->prepare("DELETE FROM separado_usos WHERE idUso = ? AND IdUsuario = ?");
            $q->bind_param('ii', $id, $uid);
            $q->execute();
            echo json_encode(['deleted' => $q->affected_rows > 0]);
            break;

        default:
            echo json_encode(['error' => 'Acción no válida']);
    }
} catch (mysqli_sql_exception $ex) {
    $codigo = (int)$ex->getCode();
    if ($codigo === 1062) { echo json_encode(['error' => 'Ya tienes un lugar con ese nombre']); exit; }
    error_log('[AppFinanzas] LugaresGuardado.php: ' . $ex->getMessage());
    echo json_encode(['error' => $codigo === 1146 ? MSG_MIGRACION_012 : 'Error al procesar la acción']);
}
