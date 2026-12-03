<?php
/**
 * Las tareas programadas con muchos datos: si las tareas de coste, escribiendo por lotes en un
 * proceso aparte, frenan la caja, y si los avisos por fecha dan exactamente las incidencias que
 * tocan con muchos pedidos.
 *
 * 1. La caja. Una operacion como las suyas —leer un articulo y escribir su stock, confirmado— se
 *    repite cada 100 ms y se mide lo que tarda: sin ninguna tarea, y mientras corre en otro proceso
 *    el coste medio, sin pausa entre lotes y con la pausa de la tarea, y el ultimo coste.
 * 2. Los avisos. Un aviso de 0 dias sobre los pedidos de cliente en Guardado: se compara cuantas
 *    incidencias crea con cuantos pedidos le tocan, contados aparte, y se mide lo que tarda.
 *
 * Volumen sintetico (por defecto): siembra en una base vacia las compras de `volumen-de-compras.php`
 * —20.000 articulos, 360.000 lineas— y 5.000 pedidos, con fechas de 30 dias antes a 30 despues de
 * hoy, creados hace 60. La base tiene que empezar por «tpvfox_test» y no ser ninguna de las dos de
 * la suite: se vacia y se carga con el esquema y los parches.
 *
 * Copia de una tienda (`--copia`): usa la base tal como esta, sin sembrar ni vaciar, y aplica los
 * parches de las incidencias y de las tareas, que se pueden aplicar mas de una vez. Escribe en ella: costes,
 * acumulados, una tarea de aviso y sus incidencias. Pide `--escribir-en-la-copia` para confirmarlo.
 * Sus resultados no van a la evidencia: solo los tiempos, sin datos.
 *
 * Uso:
 *   php support/medir-volumen-tareas.php --base=tpvfox_test_volumen [--articulos=20000] [--pedidos=5000]
 *   php support/medir-volumen-tareas.php --base=<copia> --copia --escribir-en-la-copia
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/volumen-de-compras.php';

use TPVFox\Test\Entorno;
use TPVFox\Test\PrecargaInicial;
use TPVFox\Test\Siembra\EscenarioTareasCron;
use TPVFox\Test\Siembra\Siembra;

const ESQUEMA = '/BD/BDtpv/tpvfox_V_0_4-2.84.sql';
const PARCHES_DE_LAS_TAREAS = ['/BD/Update/install_update_v0.4.4.264.sql', '/BD/Update/install_update_v0.4.4.265.sql', '/BD/Update/install_update_v0.4.4.266.sql'];
const POSTERIORES_AL_ESQUEMA = ['/BD/Update/install_update_v0.4.4.54.sql', '/BD/Update/install_update_v0.4.4.55.sql', '/BD/Update/install_update_v0.4.4.178.sql'];
const SEGUNDOS_SIN_TAREA = 10;
const CADA_CUANTO_LA_CAJA = 0.1;

$opciones = getopt('', ['base:', 'articulos:', 'pedidos:', 'copia', 'escribir-en-la-copia']);
$base = (string) ($opciones['base'] ?? '');
$copia = isset($opciones['copia']);
$articulos = (int) ($opciones['articulos'] ?? 20000);
$pedidos = (int) ($opciones['pedidos'] ?? 5000);

if ($base === '') {
    fwrite(STDERR, "Falta --base.\n");
    exit(1);
}
if (in_array($base, [Entorno::valor('TPVFOX_TEST_DB_VIGENTE'), Entorno::valor('TPVFOX_TEST_DB_ANTERIOR')], true)) {
    fwrite(STDERR, "«{$base}» es una de las bases de la suite: no se toca.\n");
    exit(1);
}
if (!$copia && strpos($base, 'tpvfox_test') !== 0) {
    fwrite(STDERR, "Para sembrar, la base tiene que empezar por «tpvfox_test». Para una copia de una tienda, --copia.\n");
    exit(1);
}
if ($copia && !isset($opciones['escribir-en-la-copia'])) {
    fwrite(STDERR, "La medida escribe en la copia (costes, acumulados, un aviso y sus incidencias). Confirmalo con --escribir-en-la-copia.\n");
    exit(1);
}

$db = conectar($base);
printf("Tareas con muchos datos sobre «%s» (%s). PHP %s.\n\n", $base, $copia ? 'copia de una tienda' : 'volumen sintetico', PHP_VERSION);

if ($copia) {
    // Las incidencias (la cabecera de .178), que usan los avisos, y los de las tareas: todos se pueden aplicar mas de
    // una vez
    echo "Aplicando los parches de las incidencias y de las tareas...\n";
    foreach (array_merge(['/BD/Update/install_update_v0.4.4.178.sql'], PARCHES_DE_LAS_TAREAS) as $parche) {
        cargarSql($db, (string) file_get_contents(RUTA_TPVFOX . $parche));
    }
} else {
    echo "Cargando el esquema y los parches...\n";
    vaciarBase($db);
    cargarSql($db, (string) file_get_contents(RUTA_TPVFOX . ESQUEMA));
    foreach (array_merge(POSTERIORES_AL_ESQUEMA, PARCHES_DE_LAS_TAREAS) as $parche) {
        cargarSql($db, (string) file_get_contents(RUTA_TPVFOX . $parche));
    }
    printf("Sembrando %d articulos con sus compras...\n", $articulos);
    $arranque = microtime(true);
    sembrarVolumen($db, (int) date('Y'), $articulos);
    printf("Sembrando %d pedidos de cliente...\n", $pedidos);
    sembrarPedidos($db, $pedidos);
    printf("  sembrado en %s.\n", duracion(microtime(true) - $arranque));
}

require_once RUTA_TPVFOX . '/modulos/claseModeloP.php';
ModeloP::usarConexion($db);
PrecargaInicial::hacer();

$volumen = volumenDeLaBase($db);
$numeroPedidos = (int) $db->query('SELECT COUNT(*) FROM pedclit')->fetch_row()[0];
printf("Volumen: %d lineas de compra, %d articulos con compras, %d pares articulo-mes, %d pedidos de cliente.\n\n", $volumen['lineas'], $volumen['articulos'], $volumen['articulos_mes'], $numeroPedidos);

// 1. La caja, sin tarea y con cada tarea corriendo aparte
$caja = new mysqli(Entorno::valor('TPVFOX_TEST_DB_HOST', 'localhost'), Entorno::valor('TPVFOX_TEST_DB_USER'), Entorno::valor('TPVFOX_TEST_DB_PASS'), $base);
$idsArticulos = array_map('intval', array_column($caja->query('SELECT idArticulo FROM articulos ORDER BY idArticulo LIMIT 5000')->fetch_all(), 0));
$tienda = (int) ($caja->query('SELECT idTienda FROM tiendas ORDER BY idTienda LIMIT 1')->fetch_row()[0] ?? 1);

printf("La caja sin ninguna tarea, %d s...\n", SEGUNDOS_SIN_TAREA);
$filas = [];
$filas[] = ['Sin tarea', null, null, medirCajaDurante($caja, $idsArticulos, $tienda, null)];
foreach ([['AcumuladoComprasTarea', 0.0, 'Coste medio, sin pausa'], ['AcumuladoComprasTarea', 0.2, 'Coste medio, con pausa'], ['UltimoPrecioCompraTarea', 0.2, 'Ultimo coste, con pausa']] as [$clase, $pausa, $nombre]) {
    printf("La caja mientras corre aparte: %s...\n", $nombre);
    $orden = [PHP_BINARY, __DIR__ . '/ejecutar-tarea-en-base.php', $base, $clase, (string) $pausa];
    $proceso = proc_open($orden, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubos);
    $latencias = medirCajaDurante($caja, $idsArticulos, $tienda, $proceso);
    $salida = json_decode((string) stream_get_contents($tubos[1]), true);
    $errores = trim((string) stream_get_contents($tubos[2]));
    proc_close($proceso);
    if (!is_array($salida)) {
        fwrite(STDERR, "  la tarea no termino bien: {$errores}\n");
        $salida = ['segundos' => null, 'estado' => null];
    }
    $filas[] = [$nombre, $salida['segundos'], $salida['estado'], $latencias];
}

echo "\n";
$formato = "%-26s %12s %8s %10s %12s %12s %12s\n";
printf($formato, 'Medida', 'Tarea', 'Estado', 'Caja: ops', 'Mediana', 'Percentil 95', 'Maximo');
printf($formato, ...array_map(static fn (int $ancho): string => str_repeat('-', $ancho), [26, 12, 8, 10, 12, 12, 12]));
foreach ($filas as [$nombre, $segundos, $estado, $latencias]) {
    printf(
        $formato,
        $nombre,
        $segundos === null ? '-' : duracion((float) $segundos),
        $estado === null ? '-' : (string) $estado,
        count($latencias),
        duracion(percentil($latencias, 50)),
        duracion(percentil($latencias, 95)),
        duracion($latencias === [] ? 0.0 : max($latencias))
    );
}
echo "Estado de la tarea al terminar: 1 activa, 4 error.\n\n";

// 2. Los avisos por fecha. Una conexión nueva: la del principio ha estado parada mientras se medía la caja, y
// el servidor cierra las que pasan su wait_timeout sin uso
$db->close();
$db = conectar($base);
ModeloP::usarConexion($db);
require_once RUTA_TPVFOX . '/modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php';
$tareas = new EscenarioTareasCron($db);
$responsable = (int) ($db->query("SELECT id FROM usuarios WHERE estado = 'activo' ORDER BY id LIMIT 1")->fetch_row()[0] ?? 0);
if ($responsable === 0) {
    $responsable = (new Siembra($db))->usuarioPorDefecto();
}
$activacion = date('Y-m-d H:i:s', strtotime('-45 days'));
$ahora = date('Y-m-d H:i:s');
$tocan = (int) $db->query(
    "SELECT COUNT(*) FROM pedclit WHERE estado = 'Guardado' AND DATE(Fecha) > '" . substr($activacion, 0, 10) . "'"
    . " AND DATE(Fecha) <= CURDATE() AND fechaCreacion < DATE(Fecha)"
)->fetch_row()[0];
$incidenciaPrevia = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat')->fetch_row()[0];
$idAviso = $tareas->avisoPorFecha('Volumen: aviso de pedidos', [
    'documento' => 'Pedido de cliente',
    'dias' => 0,
    'estados' => ['Guardado'],
    'responsable' => $responsable,
    'texto' => 'Expedir el pedido {número} de {cliente}, para el {fecha}',
], ['activador' => $responsable, 'activacion' => $activacion]);
printf("Los avisos: %d pedidos le tocan al aviso de 0 dias desde hace 45. Ejecutando...\n", $tocan);
$arranque = microtime(true);
(new AvisosPorFechaTarea($idAviso))->execute();
$segundosAviso = microtime(true) - $arranque;
$creadas = (int) $db->query(
    "SELECT COUNT(DISTINCT num_incidencia) FROM modulo_incidencia WHERE num_incidencia > {$incidenciaPrevia}"
    . " AND dedonde = 'mod_ventas' AND vista = 'pedido' AND datos LIKE '%\"tarea\":{$idAviso}%'"
)->fetch_row()[0];
printf("  %d incidencias en %s: %s.\n", $creadas, duracion($segundosAviso), $creadas === $tocan ? 'las que tocan' : 'NO son las que tocan');
$arranque = microtime(true);
(new AvisosPorFechaTarea($idAviso))->execute();
$repetidas = (int) $db->query(
    "SELECT COUNT(DISTINCT num_incidencia) FROM modulo_incidencia WHERE num_incidencia > {$incidenciaPrevia}"
    . " AND dedonde = 'mod_ventas' AND vista = 'pedido' AND datos LIKE '%\"tarea\":{$idAviso}%'"
)->fetch_row()[0];
printf("  una segunda ejecucion, en %s: %s.\n", duracion(microtime(true) - $arranque), $repetidas === $creadas ? 'no repite ningun aviso' : 'REPITE avisos');

echo "\nTerminado.", $copia ? " La copia queda con lo que han escrito las tareas.\n" : "\n";

/**
 * Lo que tarda la operacion de caja, repetida cada 100 ms: durante unos segundos o, con un proceso,
 * mientras este sigue en marcha.
 *
 * @return list<float>
 */
function medirCajaDurante(mysqli $caja, array $idsArticulos, int $tienda, $proceso): array
{
    $latencias = [];
    $hasta = microtime(true) + SEGUNDOS_SIN_TAREA;
    $n = 0;
    while (true) {
        if ($proceso === null && microtime(true) >= $hasta) {
            break;
        }
        if ($proceso !== null && !proc_get_status($proceso)['running']) {
            break;
        }
        $id = $idsArticulos === [] ? 0 : $idsArticulos[$n % count($idsArticulos)];
        $n++;
        $arranque = microtime(true);
        $caja->begin_transaction();
        $caja->query('SELECT * FROM articulos WHERE idArticulo = ' . $id);
        $caja->query('UPDATE articulosStocks SET stockOn = stockOn WHERE idArticulo = ' . $id . ' AND idTienda = ' . $tienda);
        // Se borra por su numero: en una tienda el diario es grande y su descripcion no tiene indice
        $caja->query("INSERT INTO diario_cron (descripcion, tarea_id) VALUES ('Volumen: operacion de caja', NULL)");
        $caja->query('DELETE FROM diario_cron WHERE id = ' . (int) $caja->insert_id);
        $caja->commit();
        $latencias[] = microtime(true) - $arranque;
        usleep((int) (CADA_CUANTO_LA_CAJA * 1000000));
    }

    return $latencias;
}

/** @param list<float> $valores */
function percentil(array $valores, int $percentil): float
{
    if ($valores === []) {
        return 0.0;
    }
    sort($valores);

    return $valores[(int) floor((count($valores) - 1) * $percentil / 100)];
}

/** Pedidos de cliente en Guardado, con fecha de 30 dias antes a 30 despues de hoy, creados hace 60. */
function sembrarPedidos(mysqli $db, int $pedidos): void
{
    $siembra = new Siembra($db);
    $tienda = $siembra->tiendaPorDefecto();
    $usuario = $siembra->usuarioPorDefecto();
    $cliente = $siembra->clientePorDefecto();
    $creado = date('Y-m-d H:i:s', strtotime('-60 days'));
    $valores = [];
    for ($n = 1; $n <= $pedidos; $n++) {
        $fecha = date('Y-m-d', strtotime(($n % 61 - 30) . ' days'));
        $valores[] = sprintf("(%d, 0, '%s', %d, %d, %d, 'Guardado', 'Efectivo', 0, 0, '%s')", $n, $fecha, $tienda, $usuario, $cliente, $creado);
        if (count($valores) === 1000 || $n === $pedidos) {
            $db->query('INSERT INTO pedclit (Numpedcli, Numtemp_pedcli, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total, fechaCreacion) VALUES ' . implode(', ', $valores));
            $valores = [];
        }
    }
}

/** Elimina todos los objetos de la base. */
function vaciarBase(mysqli $db): void
{
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $r = $db->query('SELECT table_name n, table_type t FROM information_schema.tables WHERE table_schema = DATABASE()');
    while ($f = $r->fetch_assoc()) {
        $db->query(($f['t'] === 'VIEW' ? 'DROP VIEW' : 'DROP TABLE') . " IF EXISTS `{$f['n']}`");
    }
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
}

/** Ejecuta un fichero SQL entero. */
function cargarSql(mysqli $db, string $sql): void
{
    if (!$db->multi_query($sql)) {
        fwrite(STDERR, "Fallo al cargar SQL: {$db->error}\n");
        exit(1);
    }
    do {
        if ($resultado = $db->store_result()) {
            $resultado->free();
        }
        if ($db->errno) {
            fwrite(STDERR, "Fallo al cargar SQL: {$db->error}\n");
            exit(1);
        }
    } while ($db->more_results() && $db->next_result());
}
