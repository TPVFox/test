<?php
/**
 * El volumen de compras sintetico que comparten las medidas de las tareas: doce meses de compras,
 * cada articulo compra en seis de ellos y cada articulo y mes lleva tres lineas. El tamano lo da el
 * numero de articulos. Tambien, conectar con una base y escribir una duracion.
 *
 * Lo usan `medir-tareas-coste.php` y `medir-volumen-tareas.php`.
 */

declare(strict_types=1);

use TPVFox\Test\Entorno;
use TPVFox\Test\Siembra\Siembra;

const MESES = 12;
const MESES_CON_COMPRA_POR_ARTICULO = 6;
const LINEAS_POR_ARTICULO_Y_MES = 3;

/**
 * Siembra un tamano de la escalera: los articulos, un albaran por mes y las lineas de cada
 * articulo en sus meses.
 */
function sembrarVolumen(mysqli $db, int $ano, int $articulos): void
{
    $siembra = new Siembra($db);

    $ids = [];
    for ($n = 1; $n <= $articulos; $n++) {
        $ids[] = $siembra->articulo(sprintf('Medida de tareas %06d', $n));
    }

    // Un albaran por mes, el dia 15, de enero a diciembre del ejercicio.
    $tienda = $siembra->tiendaPorDefecto();
    $usuario = $siembra->usuarioPorDefecto();
    $proveedor = $siembra->proveedor('Proveedor de la medida');
    $albaranes = [];
    for ($m = 0; $m < MESES; $m++) {
        $fecha = sprintf('%04d-%02d-15 00:00:00', $ano, $m + 1);
        $alta = $db->prepare(
            'INSERT INTO albprot (Fecha, idTienda, idUsuario, idProveedor, estado, formaPago, total_siniva, total)'
            . " VALUES (?, ?, ?, ?, 'Guardado', 'Efectivo', 0, 0)"
        );
        $alta->bind_param('siii', $fecha, $tienda, $usuario, $proveedor);
        $alta->execute();
        $albaranes[$m] = (int) $db->insert_id;
    }

    // Cada articulo compra en seis meses seguidos, empezando en uno distinto segun su posicion.
    $valores = [];
    foreach ($ids as $posicion => $idArticulo) {
        for ($j = 0; $j < MESES_CON_COMPRA_POR_ARTICULO; $j++) {
            $m = ($posicion + $j) % MESES;
            for ($k = 0; $k < LINEAS_POR_ARTICULO_Y_MES; $k++) {
                $coste = 1 + (($idArticulo * 7 + $m * 3 + $k) % 100) / 10;
                $valores[] = sprintf("(%d, %d, %d, 1, 1, %.4F, 0, 'Activo', '')", $albaranes[$m], $albaranes[$m], $idArticulo, $coste);
                if (count($valores) === 1000) {
                    insertarLineas($db, $valores);
                    $valores = [];
                }
            }
        }
    }
    insertarLineas($db, $valores);
}

/** @param list<string> $valores */
function insertarLineas(mysqli $db, array $valores): void
{
    if ($valores === []) {
        return;
    }

    $db->query(
        'INSERT INTO albprolinea (idalbpro, Numalbpro, idArticulo, ncant, nunidades, costeSiva, iva, estadoLinea, ref_prov) VALUES '
        . implode(', ', $valores)
    );
}

/**
 * Lineas, articulos, meses y pares articulo-mes de las compras que hay en la base.
 *
 * @return array{lineas:int,articulos:int,meses:int,articulos_mes:int}
 */
function volumenDeLaBase(mysqli $db): array
{
    $fila = $db->query(
        'SELECT COUNT(*) AS lineas, COUNT(DISTINCT l.idArticulo) AS articulos,'
        . ' COUNT(DISTINCT YEAR(a.Fecha), MONTH(a.Fecha)) AS meses,'
        . ' COUNT(DISTINCT l.idArticulo, YEAR(a.Fecha), MONTH(a.Fecha)) AS articulos_mes'
        . ' FROM albprolinea l JOIN albprot a ON a.id = l.idalbpro'
    )->fetch_assoc();

    return array_map('intval', $fila);
}

function conectar(string $base): mysqli
{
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

    return $db;
}

function duracion(float $segundos): string
{
    return $segundos < 1 ? sprintf('%.0f ms', $segundos * 1000) : sprintf('%.2f s', $segundos);
}
