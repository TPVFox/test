<?php
/**
 * Siembra en la base de pruebas un ejemplo de balanzas para ver a mano el listado de productos en
 * balanzas y la ficha de una balanza: dos balanzas —un mostrador «solo PLUs» con secciones y un obrador
 * que recibe todos los productos al peso— y seis productos al peso, con sus teclas.
 *
 * Uso: php support/preparar-demo-balanzas.php [vigente|anterior] [quitar]
 *
 * Borra antes lo que dejó una pasada anterior: todo lleva el prefijo «[Demo balanzas] ». Con «quitar»
 * solo lo borra. Hay que quitarlo antes de pasar la suite: las pruebas de las balanzas cuentan todas las
 * balanzas de la base.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use TPVFox\Test\Entorno;

$ejercicio = 'vigente';
$quitar = false;
foreach (array_slice($argv, 1) as $argumento) {
    if ($argumento === 'quitar') {
        $quitar = true;
    } else {
        $ejercicio = $argumento;
    }
}
$variable = $ejercicio === 'anterior' ? 'TPVFOX_TEST_DB_ANTERIOR' : 'TPVFOX_TEST_DB_VIGENTE';
$base = Entorno::valor($variable);
if ($base === '' || strpos($base, 'tpvfox_test') !== 0) {
    fwrite(STDERR, "Falta $variable o no empieza por «tpvfox_test»: no se toca.\n");
    exit(1);
}
$db = new mysqli(Entorno::valor('TPVFOX_TEST_DB_HOST', 'localhost'), Entorno::valor('TPVFOX_TEST_DB_USER'), Entorno::valor('TPVFOX_TEST_DB_PASS'), $base);
if ($db->connect_errno) {
    fwrite(STDERR, "No se pudo conectar con la base de pruebas: error {$db->connect_errno}.\n");
    exit(1);
}
$db->set_charset('utf8mb4');

$prefijo = '[Demo balanzas] ';

// Lo que dejó una pasada anterior
$balanzas = array_column($db->query("SELECT idBalanza FROM modulo_balanza WHERE nombreBalanza LIKE '[Demo balanzas]%'")->fetch_all(), 0);
$articulos = array_column($db->query("SELECT idArticulo FROM articulos WHERE articulo_name LIKE '[Demo balanzas]%'")->fetch_all(), 0);
if ($balanzas !== []) {
    $db->query('DELETE FROM modulo_balanza_plus WHERE idBalanza IN (' . implode(',', $balanzas) . ')');
    $db->query('DELETE FROM modulo_balanza WHERE idBalanza IN (' . implode(',', $balanzas) . ')');
}
if ($articulos !== []) {
    $lista = implode(',', $articulos);
    $db->query("DELETE FROM modulo_balanza_plus WHERE idArticulo IN ($lista)");
    $db->query("DELETE FROM articulosPrecios WHERE idArticulo IN ($lista)");
    $db->query("DELETE FROM articulosTiendas WHERE idArticulo IN ($lista)");
    $db->query("DELETE FROM articulos WHERE idArticulo IN ($lista)");
}
if ($quitar) {
    echo "Quitado el ejemplo de balanzas de la base {$base}.\n";
    exit(0);
}

$idTienda = (int) $db->query("SELECT idTienda FROM tiendas WHERE tipoTienda = 'principal' LIMIT 1")->fetch_row()[0];

$db->query("INSERT INTO modulo_balanza (nombreBalanza, modelo, conSeccion, Grupo, `Dirección`, IP, soloPLUS) VALUES ('{$prefijo}Mostrador', 'Dibal 500', 'si', 1, 2, '192.168.1.50', 1)");
$mostrador = $db->insert_id;
$db->query("INSERT INTO modulo_balanza (nombreBalanza, modelo, conSeccion, Grupo, `Dirección`, IP, soloPLUS) VALUES ('{$prefijo}Obrador', 'Dibal 300', 'no', 1, 3, '192.168.1.51', 0)");
$obrador = $db->insert_id;

// Nombre, referencia, precio; y sus teclas: [balanza, tecla, sección]
$productos = [
    ['Pechuga de pollo', '2001', '8.95', [[$mostrador, 1, 1], [$obrador, 1, 0]]],
    ['Muslos de pollo', '2002', '4.50', [[$mostrador, 2, 1]]],
    ['Alas de pollo', '2003', '3.20', [[$mostrador, 3, 1]]],
    ['Chuletas de cerdo', '2004', '6.75', [[$mostrador, 1, 2]]],
    ['Carne picada mixta', '2005', '7.40', []],
    ['Costilla de cerdo', '2006', '5.90', []],
];
foreach ($productos as [$nombre, $referencia, $precio, $teclas]) {
    $db->query("INSERT INTO articulos (iva, articulo_name, estado, fecha_creado, ultimoCoste, tipo) VALUES (10.00, '{$prefijo}{$nombre}', 'Activo', NOW(), 1, 'peso')");
    $idArticulo = $db->insert_id;
    $db->query("INSERT INTO articulosTiendas (idArticulo, idTienda, crefTienda, estado) VALUES ({$idArticulo}, {$idTienda}, '{$referencia}', 'Activo')");
    $db->query("INSERT INTO articulosPrecios (idArticulo, pvpCiva, pvpSiva, idTienda) VALUES ({$idArticulo}, {$precio}, {$precio} / 1.1, {$idTienda})");
    foreach ($teclas as [$idBalanza, $tecla, $seccion]) {
        $db->query("INSERT INTO modulo_balanza_plus (idBalanza, plu, seccion, idArticulo) VALUES ({$idBalanza}, {$tecla}, {$seccion}, {$idArticulo})");
    }
}

echo "Ejemplo de balanzas en la base {$base}: dos balanzas y seis productos al peso.\n";
