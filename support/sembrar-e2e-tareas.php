<?php
/**
 * Siembra persistente para los recorridos E2E de las tareas programadas.
 *
 * Borra las tareas con el prefijo `[E2E tareas]`, con sus entradas del diario, y vuelve a crear
 * las que usan los recorridos: los recorridos dan de alta, modifican y borran tareas, y cada
 * pasada tiene que partir de las mismas.
 *
 * Uso: php support/sembrar-e2e-tareas.php
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use TPVFox\Test\Entorno;
use TPVFox\Test\Siembra\EscenarioTareasCron;

const PREFIJO = '[E2E tareas] ';

$base = Entorno::valor('TPVFOX_TEST_DB_VIGENTE');
if ($base === '' || strpos($base, 'tpvfox_test') !== 0) {
    fwrite(STDERR, "Falta TPVFOX_TEST_DB_VIGENTE o no empieza por «tpvfox_test»: no se toca.\n");
    exit(1);
}

$db = new mysqli(
    Entorno::valor('TPVFOX_TEST_DB_HOST', 'localhost'),
    Entorno::valor('TPVFOX_TEST_DB_USER'),
    Entorno::valor('TPVFOX_TEST_DB_PASS'),
    $base
);
if ($db->connect_errno) {
    fwrite(STDERR, "No se pudo conectar con «{$base}»: error {$db->connect_errno}.\n");
    exit(1);
}
$db->set_charset('utf8mb4');

$patron = PREFIJO . '%';
$borrado = $db->prepare('DELETE d FROM diario_cron d JOIN tareas_cron t ON t.id = d.tarea_id WHERE t.nombre LIKE ?');
$borrado->bind_param('s', $patron);
$borrado->execute();
$borrado = $db->prepare('DELETE FROM tareas_cron WHERE nombre LIKE ?');
$borrado->bind_param('s', $patron);
$borrado->execute();

$tareas = new EscenarioTareasCron($db);
$hoy = date('Y-m-d');
$pasado = '2020-01-01';

// La lista y sus botones.
$tareas->tarea(PREFIJO . 'Para listar', 'AcumuladoComprasTarea', ['cantidad' => 1, 'tipo' => 3, 'inicio' => $pasado]);
$tareas->tarea(PREFIJO . 'De baja', 'UltimoPrecioCompraTarea', ['inicio' => $pasado, 'estado' => 0]);
$tareas->tarea(PREFIJO . 'Para borrar', 'AcumuladoComprasTarea', ['inicio' => $pasado]);
$tareas->tarea(PREFIJO . 'Para borrar sin sesión', 'AcumuladoComprasTarea', ['inicio' => $pasado]);
$tareas->tarea(PREFIJO . 'Para borrar sin permiso', 'AcumuladoComprasTarea', ['inicio' => $pasado]);
$tareas->tarea(PREFIJO . 'Para borrar por su dirección', 'AcumuladoComprasTarea', ['inicio' => $pasado]);
$tareas->tarea(PREFIJO . '<b id=e2e-inyectado>x</b>', 'AcumuladoComprasTarea', ['inicio' => $pasado]);

// La ficha. Guardada sin tocar nada, la ficha envía siempre minutos como tipo de período y hoy
// como fecha de inicio. La primera ya tiene los dos; las otras dos se apartan en uno cada una.
$tareas->tarea(PREFIJO . 'Guardada sin cambios', 'AcumuladoComprasTarea', ['cantidad' => 60, 'tipo' => 1, 'inicio' => $hoy]);
$tareas->tarea(PREFIJO . 'Con inicio pasado', 'AcumuladoComprasTarea', ['cantidad' => 60, 'tipo' => 1, 'inicio' => $pasado]);
$tareas->tarea(PREFIJO . 'Cada dos horas', 'AcumuladoComprasTarea', ['cantidad' => 2, 'tipo' => 2, 'inicio' => $hoy]);
// Ni activa ni de baja: la ficha no marca ningún estado.
$tareas->tarea(PREFIJO . 'En proceso', 'AcumuladoComprasTarea', ['cantidad' => 60, 'tipo' => 1, 'inicio' => $hoy, 'estado' => 2]);

// Los permisos por acción: una para modificar, otra para borrar y otra para ejecutar sin el permiso.
$tareas->tarea(PREFIJO . 'Para modificar sin acciones', 'AcumuladoComprasTarea', ['inicio' => $pasado, 'estado' => 0]);
$tareas->tarea(PREFIJO . 'Para borrar sin acciones', 'AcumuladoComprasTarea', ['inicio' => $pasado, 'estado' => 0]);
$tareas->tarea(PREFIJO . 'Para ejecutar sin acciones', 'AcumuladoComprasTarea', ['inicio' => $pasado, 'estado' => 0]);

echo "Tareas de los recorridos sembradas.\n";

// Un usuario con el módulo de tareas y ninguna de sus acciones, para los permisos por acción. Entra
// en la tienda del usuario de los recorridos, con su fila de índice.
const USUARIO_SIN_ACCIONES = 'e2e_tareas_sin_acciones';
const CLAVE_SIN_ACCIONES = 'e2e-tareas-sin-acciones';
$login = Entorno::valor('TPVFOX_E2E_USUARIO');
$tienda = $db->prepare('SELECT i.idTienda FROM indices i JOIN usuarios u ON u.id = i.idUsuario WHERE u.username = ? LIMIT 1');
$tienda->bind_param('s', $login);
$tienda->execute();
$filaTienda = $tienda->get_result()->fetch_row();
if ($filaTienda === null) {
    echo "Sin índice del usuario de recorridos «{$login}»: no se crea el usuario sin acciones.\n";
    exit(0);
}
$idTienda = (int) $filaTienda[0];
$usuario = USUARIO_SIN_ACCIONES;
$clave = md5(CLAVE_SIN_ACCIONES);
$existente = $db->prepare('SELECT id FROM usuarios WHERE username = ? LIMIT 1');
$existente->bind_param('s', $usuario);
$existente->execute();
$fila = $existente->get_result()->fetch_row();
if ($fila === null) {
    $alta = $db->prepare("INSERT INTO usuarios (username, password, fecha, group_id, estado, nombre) VALUES (?, ?, CURDATE(), 1, 'activo', 'Tareas sin acciones')");
    $alta->bind_param('ss', $usuario, $clave);
    $alta->execute();
    $idUsuario = (int) $db->insert_id;
} else {
    $idUsuario = (int) $fila[0];
    $cambio = $db->prepare("UPDATE usuarios SET password = ?, group_id = 1, estado = 'activo' WHERE id = ?");
    $cambio->bind_param('si', $clave, $idUsuario);
    $cambio->execute();
}
$db->query('DELETE FROM indices WHERE idUsuario = ' . $idUsuario);
$db->query('INSERT INTO indices (idTienda, idUsuario, numticket, tempticket) VALUES (' . $idTienda . ', ' . $idUsuario . ', 0, 0)');
$db->query('DELETE FROM permisos WHERE idUsuario = ' . $idUsuario);
$permiso = $db->prepare("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (?, 'mod_tareas_cron', ?, ?, ?)");
foreach ([[null, null, 1], ['ListaTareasCron.php', null, 1], ['ListaTareasCron.php', 'Crear', 0], ['ListaTareasCron.php', 'Modificar', 0],
    ['ListaTareasCron.php', 'Eliminar', 0], ['ListaTareasCron.php', 'Ejecutar', 0], ['ListaTareasCron.php', 'Configurar', 0]] as [$vista, $accion, $valor]) {
    $permiso->bind_param('issi', $idUsuario, $vista, $accion, $valor);
    $permiso->execute();
}
echo "Usuario con el módulo de tareas y sin sus acciones: {$idUsuario}.\n";
