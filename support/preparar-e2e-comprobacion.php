<?php
/**
 * Prepara los recorridos de la comprobación de existencias: da al usuario de los recorridos las
 * tres acciones de la comprobación en la vista del listado de la reorganización, como las deja
 * «Reorganizar permisos» a un administrador.
 *
 * Uso: php support/preparar-e2e-comprobacion.php permisos [vigente|anterior]
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use TPVFox\Test\Entorno;

const VISTA = 'ListadoReorganizar.php';
const ACCIONES = ['ComprobarExistencias', 'AdmitirComprobacion', 'ExportarComprobacion'];

if (($argv[1] ?? '') !== 'permisos') {
    fwrite(STDERR, "Uso: php support/preparar-e2e-comprobacion.php permisos [vigente|anterior]\n");
    exit(1);
}

$variable = ($argv[2] ?? 'vigente') === 'anterior' ? 'TPVFOX_TEST_DB_ANTERIOR' : 'TPVFOX_TEST_DB_VIGENTE';
$base = Entorno::valor($variable);
$db = @new mysqli(
    Entorno::valor('TPVFOX_TEST_DB_HOST', 'localhost'),
    Entorno::valor('TPVFOX_TEST_DB_USER'),
    Entorno::valor('TPVFOX_TEST_DB_PASS'),
    $base
);
if ($db->connect_errno) {
    fwrite(STDERR, "No se pudo conectar con «{$base}»: error {$db->connect_errno}.\n");
    exit(1);
}

$sentencia = $db->prepare('SELECT id FROM usuarios WHERE username = ?');
$login = Entorno::valor('TPVFOX_E2E_USUARIO');
$sentencia->bind_param('s', $login);
$sentencia->execute();
$fila = $sentencia->get_result()->fetch_row();
if ($fila === null) {
    fwrite(STDERR, "No existe el usuario de los recorridos «{$login}» en «{$base}».\n");
    exit(1);
}
$idUsuario = (int) $fila[0];

foreach (ACCIONES as $accion) {
    $borrar = $db->prepare("DELETE FROM permisos WHERE idUsuario = ? AND modulo = 'mod_reorganizacion' AND vista = ? AND accion = ?");
    $vista = VISTA;
    $borrar->bind_param('iss', $idUsuario, $vista, $accion);
    $borrar->execute();
    $insertar = $db->prepare("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (?, 'mod_reorganizacion', ?, ?, 1)");
    $insertar->bind_param('iss', $idUsuario, $vista, $accion);
    $insertar->execute();
}

echo json_encode(['idUsuario' => $idUsuario, 'acciones' => ACCIONES]) . "\n";
