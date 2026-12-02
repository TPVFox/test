<?php
/**
 * Cuanto tardan las dos tareas de coste segun crece el volumen de compras.
 *
 * Responde a si pueden correr dentro de una peticion: la ejecucion manual las lanza en la propia
 * peticion web, y cualquier disparo por uso haria lo mismo. Por eso no busca el tamano de ninguna
 * tienda concreta, sino a partir de que tamano cada tarea pasa del tiempo de una peticion.
 *
 * Mide el tiempo de reloj y el de CPU, con la escritura por lotes de las tareas: sin pausa y con la
 * pausa entre lotes. Dentro de la transaccion de la medida, los lotes son puntos de guardado. El
 * limite de PHP, `max_execution_time`, cuenta en Linux el tiempo de CPU del proceso, no la espera a
 * la base; los limites del servidor web cuentan tiempo de reloj.
 *
 * El volumen es inventado y lo fija este guion, en una escalera de tres tamanos con la misma forma:
 * doce meses de compras, cada articulo compra en seis de ellos, y cada articulo y mes lleva tres
 * lineas. Lo que cambia de un tamano a otro es el numero de articulos.
 *
 * Todo ocurre dentro de una transaccion que se deshace al acabar cada tamano: la base queda como
 * estaba.
 *
 * Uso:  php support/medir-tareas-coste.php [--tamanos=pequeno,mediano,grande]
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/volumen-de-compras.php';

use TPVFox\Test\Entorno;
use TPVFox\Test\PrecargaInicial;
use TPVFox\Test\Siembra\EscenarioTareasCron;
use TPVFox\Test\Siembra\Siembra;

const TAMANOS = ['pequeno' => 1000, 'mediano' => 5000, 'grande' => 20000];
// La pausa entre lotes de las tareas, en segundos; los lotes, del tamano de la tarea
const PAUSA_ENTRE_LOTES = 0.2;
const ESCRITURAS_POR_LOTE = 1000;

$tamanos = tamanosPedidos($argv);

$base = Entorno::valor('TPVFOX_TEST_DB_VIGENTE');
if ($base === '' || strpos($base, 'tpvfox_test') !== 0) {
    fwrite(STDERR, "Falta TPVFOX_TEST_DB_VIGENTE o no empieza por «tpvfox_test»: no se toca.\n");
    exit(1);
}
if (!preg_match('/(\d{4})$/', $base, $coincidencia)) {
    fwrite(STDERR, "La base «{$base}» no termina en un ejercicio de cuatro cifras.\n");
    exit(1);
}
$ano = (int) $coincidencia[1];

// Las tareas, como las lanza el planificador: con inicial.php ya cargado y la conexion del modelo
// puesta en la de este guion, que es la de la transaccion.
require_once RUTA_TPVFOX . '/modulos/claseModeloP.php';
PrecargaInicial::hacer();
require_once RUTA_TPVFOX . '/modulos/mod_tareas_cron/tareas/AcumuladoComprasTarea.php';
require_once RUTA_TPVFOX . '/modulos/mod_tareas_cron/tareas/UltimoPrecioCompraTarea.php';

printf("Medida de las tareas de coste sobre «%s». PHP %s.\n", $base, PHP_VERSION);
printf(
    "Forma del volumen: %d meses, cada articulo compra en %d, %d lineas por articulo y mes.\n\n",
    MESES,
    MESES_CON_COMPRA_POR_ARTICULO,
    LINEAS_POR_ARTICULO_Y_MES
);

$filas = [];
foreach ($tamanos as $tamano) {
    $articulos = TAMANOS[$tamano];
    $db = conectar($base);
    $db->begin_transaction();
    ModeloP::usarConexion($db);

    try {
        printf("%s: sembrando %d articulos...\n", ucfirst($tamano), $articulos);
        $arranque = microtime(true);
        sembrarVolumen($db, $ano, $articulos);
        $siembra = microtime(true) - $arranque;
        $volumen = volumenDeLaBase($db);
        printf("  sembrado en %s: %d lineas. Midiendo el coste medio...\n", duracion($siembra), $volumen['lineas']);

        $tareas = new EscenarioTareasCron($db);
        // Cada tarea, dos veces: con sus lotes sin pausa y con la pausa de la tarea entre lotes
        $costeMedio = medir(conLotes(new AcumuladoComprasTarea($tareas->tarea('Medida: coste medio', 'AcumuladoComprasTarea')), 0));
        printf("  coste medio en %s, %s de CPU. Con la pausa entre lotes...\n", duracion($costeMedio['segundos']), duracion($costeMedio['cpu']));
        $costeMedioPausa = medir(conLotes(new AcumuladoComprasTarea($tareas->tarea('Medida: coste medio con pausa', 'AcumuladoComprasTarea')), PAUSA_ENTRE_LOTES));
        printf("  coste medio con pausa en %s. Midiendo el ultimo coste...\n", duracion($costeMedioPausa['segundos']));
        $ultimoCoste = medir(conLotes(new UltimoPrecioCompraTarea($tareas->tarea('Medida: ultimo coste', 'UltimoPrecioCompraTarea')), 0));
        printf("  ultimo coste en %s, %s de CPU. Con la pausa entre lotes...\n", duracion($ultimoCoste['segundos']), duracion($ultimoCoste['cpu']));
        $ultimoCostePausa = medir(conLotes(new UltimoPrecioCompraTarea($tareas->tarea('Medida: ultimo coste con pausa', 'UltimoPrecioCompraTarea')), PAUSA_ENTRE_LOTES));
        printf("  ultimo coste con pausa en %s. Deshaciendo la transaccion...\n", duracion($ultimoCostePausa['segundos']));
    } finally {
        ModeloP::usarConexion(null);
        $db->rollback();
        $db->close();
    }

    $filas[] = [$tamano, $volumen, $costeMedio, $ultimoCoste, $costeMedioPausa, $ultimoCostePausa];
}

echo "\n";
$formato = "%-8s %9s %9s %6s %10s %12s %12s %12s %12s %10s %14s %14s\n";
printf($formato, 'Tamano', 'Lineas', 'Articulos', 'Meses', 'Art.-mes', 'Coste medio', '(CPU)', 'Ultimo coste', '(CPU)', 'Memoria', 'C. medio pausa', 'U. coste pausa');
printf($formato, ...array_map(static fn (int $ancho): string => str_repeat('-', $ancho), [8, 9, 9, 6, 10, 12, 12, 12, 12, 10, 14, 14]));
foreach ($filas as [$tamano, $volumen, $costeMedio, $ultimoCoste, $costeMedioPausa, $ultimoCostePausa]) {
    printf(
        $formato,
        $tamano,
        $volumen['lineas'],
        $volumen['articulos'],
        $volumen['meses'],
        $volumen['articulos_mes'],
        duracion($costeMedio['segundos']),
        duracion($costeMedio['cpu']),
        duracion($ultimoCoste['segundos']),
        duracion($ultimoCoste['cpu']),
        memoria(max($costeMedio['bytes'], $ultimoCoste['bytes'])),
        duracion($costeMedioPausa['segundos']),
        duracion($ultimoCostePausa['segundos'])
    );
}
echo "\nEl volumen incluye las compras que ya tuviera la base. Las transacciones se han deshecho: la base queda como estaba.\n";
echo "Terminado.\n";

/** La tarea con sus lotes y la pausa indicada entre uno y otro. */
function conLotes(object $tarea, float $pausa): object
{
    $tarea->setLotes(ESCRITURAS_POR_LOTE, $pausa);

    return $tarea;
}

/**
 * El tiempo de reloj y de CPU que tarda una ejecucion de la tarea, y la memoria que llega a pedir.
 *
 * @return array{segundos:float,cpu:float,bytes:int}
 */
function medir(object $tarea): array
{
    memory_reset_peak_usage();
    $cpu = tiempoDeCpu();
    $arranque = microtime(true);
    $tarea->execute();

    return [
        'segundos' => microtime(true) - $arranque,
        'cpu' => tiempoDeCpu() - $cpu,
        'bytes' => memory_get_peak_usage(true),
    ];
}

/** El tiempo de CPU que lleva gastado el proceso, de usuario y de sistema. */
function tiempoDeCpu(): float
{
    $uso = getrusage();

    return $uso['ru_utime.tv_sec'] + $uso['ru_utime.tv_usec'] / 1e6 + $uso['ru_stime.tv_sec'] + $uso['ru_stime.tv_usec'] / 1e6;
}

/** @return list<string> */
function tamanosPedidos(array $argumentos): array
{
    foreach ($argumentos as $argumento) {
        if (strpos($argumento, '--tamanos=') === 0) {
            $tamanos = explode(',', substr($argumento, strlen('--tamanos=')));
            $desconocidos = array_diff($tamanos, array_keys(TAMANOS));
            if ($desconocidos !== []) {
                fwrite(STDERR, 'Tamanos desconocidos: ' . implode(', ', $desconocidos) . '. Son: ' . implode(', ', array_keys(TAMANOS)) . ".\n");
                exit(1);
            }

            return $tamanos;
        }
    }

    return array_keys(TAMANOS);
}

function memoria(int $bytes): string
{
    if ($bytes >= 1048576) {
        return sprintf('%.1f MB', $bytes / 1048576);
    }

    return sprintf('%.0f KB', $bytes / 1024);
}
