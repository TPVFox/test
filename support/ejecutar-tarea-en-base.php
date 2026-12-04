<?php
/**
 * Ejecuta una tarea de coste sobre una base indicada, sin transaccion de la medida: cada lote se
 * confirma, como en una tienda. Lo lanza `medir-volumen-tareas.php` en un proceso aparte, mientras
 * mide lo que tarda una operacion de caja.
 *
 * Uso:  php support/ejecutar-tarea-en-base.php <base> <clase> <pausa entre lotes>
 *
 * Escribe en JSON los segundos que tardo y el estado en que quedo la tarea.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/volumen-de-compras.php';

use TPVFox\Test\PrecargaInicial;
use TPVFox\Test\Siembra\EscenarioTareasCron;

[, $base, $clase, $pausa] = $argv + [null, '', '', '0.2'];
if (!in_array($clase, ['AcumuladoComprasTarea', 'UltimoPrecioCompraTarea'], true)) {
    fwrite(STDERR, "La clase tiene que ser una de las dos tareas de coste.\n");
    exit(1);
}

$db = conectar($base);
require_once RUTA_TPVFOX . '/modulos/claseModeloP.php';
ModeloP::usarConexion($db);
PrecargaInicial::hacer();
require_once RUTA_TPVFOX . '/modulos/mod_tareas_cron/tareas/' . $clase . '.php';

$idTarea = (new EscenarioTareasCron($db))->tarea('Volumen: ' . $clase, $clase, ['estado' => 0]);
$tarea = new $clase($idTarea);
$tarea->setLotes(1000, (float) $pausa);

$arranque = microtime(true);
$tarea->execute();
$segundos = microtime(true) - $arranque;

$estado = (int) $db->query('SELECT estado FROM tareas_cron WHERE id = ' . $idTarea)->fetch_row()[0];
$db->query('DELETE FROM diario_cron WHERE tarea_id = ' . $idTarea);
$db->query('DELETE FROM tareas_cron WHERE id = ' . $idTarea);
echo json_encode(['segundos' => $segundos, 'estado' => $estado]), "\n";
