<?php
/**
 * En el temporal del pedido de venta de un cliente, cambia el artículo de las líneas de un producto por uno que no
 * existe, para que al guardar la clave ajena de las líneas rechace su escritura.
 *
 * Existe para los recorridos que comprueban qué pasa cuando el guardado de un pedido falla: hasta el 2026-12-01 lo
 * provocaba un artículo con una comilla doble en el nombre, que ya se guarda. Se llama justo antes de pulsar Guardar.
 * Solo escribe en la base de pruebas.
 *
 * Uso:  php support/forzar-linea-inexistente.php <idCliente> <idArticulo>
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use TPVFox\Test\Entorno;

const ARTICULO_QUE_NO_EXISTE = 999999999;

$idCliente = (int) ($argv[1] ?? 0);
$idArticulo = (string) (int) ($argv[2] ?? 0);

if ($idCliente <= 0 || $idArticulo === '0') {
    fwrite(STDERR, "Uso: php support/forzar-linea-inexistente.php <idCliente> <idArticulo>\n");
    exit(1);
}

$base = Entorno::valor('TPVFOX_TEST_DB_VIGENTE');
if (strpos($base, 'tpvfox_test') !== 0) {
    fwrite(STDERR, "La base «{$base}» no empieza por «tpvfox_test»: no se toca.\n");
    exit(1);
}

$db = new mysqli(
    Entorno::valor('TPVFOX_TEST_DB_HOST', 'localhost'),
    Entorno::valor('TPVFOX_TEST_DB_USER'),
    Entorno::valor('TPVFOX_TEST_DB_PASS'),
    $base
);
$db->set_charset('utf8mb4');

$temporal = $db->query("SELECT id, Productos FROM pedcliltemporales WHERE idCliente = {$idCliente} ORDER BY id DESC LIMIT 1")->fetch_assoc();
if ($temporal === null) {
    fwrite(STDERR, "El cliente {$idCliente} no tiene un pedido en curso.\n");
    exit(1);
}

$productos = json_decode((string) $temporal['Productos'], true);
$cambiadas = 0;
foreach ($productos as $i => $producto) {
    if ((string) $producto['idArticulo'] === $idArticulo) {
        $productos[$i]['idArticulo'] = (string) ARTICULO_QUE_NO_EXISTE;
        $cambiadas++;
    }
}
$consulta = $db->prepare('UPDATE pedcliltemporales SET Productos = ? WHERE id = ?');
$json = json_encode($productos);
$id = (int) $temporal['id'];
$consulta->bind_param('si', $json, $id);
$consulta->execute();

echo json_encode(['temporal' => $id, 'lineas' => $cambiadas]), "\n";
