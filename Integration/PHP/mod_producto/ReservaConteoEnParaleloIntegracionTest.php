<?php
/**
 * Dos móviles piden el siguiente producto a la vez (TQB/CC-2026-013, FM-163).
 *
 * Las demás pruebas corren dentro de una transacción que se deshace; esta no puede: dos procesos solo se ven si lo
 * escrito está confirmado. Por eso crea sus datos confirmados y los borra al terminar, también si falla.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class ReservaConteoEnParaleloIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;
    private int $tienda;
    private int $usuario;
    /** @var int[] */
    private array $articulos = [];
    /** @var int[] */
    private array $hojas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
    }

    protected function tearDown(): void
    {
        // Lo confirmado se borra a mano: la transacción de la base de la prueba no lo alcanza
        $this->db->rollback();
        $this->db->query('SET FOREIGN_KEY_CHECKS = 0');
        if ($this->hojas !== []) {
            $lista = implode(',', $this->hojas);
            $this->db->query("DELETE FROM stocksRegularizacion WHERE idstocksRegularizaciont IN ({$lista})");
            $this->db->query("DELETE FROM stocksRegularizaciont WHERE id IN ({$lista})");
        }
        if ($this->articulos !== []) {
            $lista = implode(',', $this->articulos);
            foreach (['articulosStocks', 'articulosTiendas', 'articulosPrecios', 'articulosFamilias', 'articulosCodigoBarras', 'articulos'] as $tabla) {
                $this->db->query("DELETE FROM {$tabla} WHERE idArticulo IN ({$lista})");
            }
        }
        $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
        $this->db->commit();
        parent::tearDown();
    }

    /** Una hoja con un solo producto, todo confirmado. @return int idHoja */
    private function hojaConfirmada(): int
    {
        $articulo = $this->siembra->articulo('Reserva ' . bin2hex(random_bytes(3)));
        $this->articulos[] = $articulo;
        $this->siembra->existenciaRegistrada($articulo, 3.0);
        $this->db->query("INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES (NOW(), {$this->tienda}, {$this->usuario}, 'A mano', 'En creación')");
        $hoja = (int) $this->db->insert_id;
        $this->hojas[] = $hoja;
        $this->db->query("INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, estado) VALUES ({$hoja}, {$articulo}, {$this->tienda}, 'Sin contar')");
        $this->db->commit();
        $this->db->begin_transaction();

        return $hoja;
    }

    /** Pide el siguiente en su propio proceso, que espera al instante dado para arrancar a la vez que el otro. @return resource */
    private function lanzar(int $idHoja, int $idUsuario, float $arranque, array &$tuberias)
    {
        $guion = '$_SESSION = ["estadoTpv" => "Correcto", "usuarioTpv" => ["id" => ' . $this->usuario . ', "group_id" => 1, "login" => "pruebas", "nombre" => "Pruebas"], "tiendaTpv" => ["idTienda" => ' . $this->tienda . ']];'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_producto/tareas.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_producto', true) . '); require "./../../inicial.php";'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php"; ModeloP::usarConexion($BDTpv);'
            . ' include_once $URLCom . "/modulos/mod_producto/clases/ClaseHojasConteo.php";'
            . ' while (microtime(true) < ' . var_export($arranque, true) . ') { usleep(200); }'
            . ' $r = (new ClaseHojasConteo())->siguienteParaContar(' . $idHoja . ', ' . $idUsuario . ');'
            . ' echo "@@" . json_encode(["ok" => $r["ok"] ?? null, "linea" => isset($r["linea"]["id"]) ? (int) $r["linea"]["id"] : null]);';

        return proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $guion], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias);
    }

    /** @comportamiento Dos móviles que piden a la vez el único producto libre: uno lo recibe y el otro no recibe ninguno. Diez rondas. */
    public function test_dosPeticionesALaVezNoReservanElMismoProducto(): void
    {
        for ($ronda = 1; $ronda <= 10; $ronda++) {
            $hoja = $this->hojaConfirmada();
            $tuberias = [[], []];
            $arranque = microtime(true) + 0.6;
            $procesos = [$this->lanzar($hoja, 7001, $arranque, $tuberias[0]), $this->lanzar($hoja, 7002, $arranque, $tuberias[1])];

            $respuestas = [];
            foreach ($procesos as $i => $proceso) {
                $salida = (string) stream_get_contents($tuberias[$i][1]);
                $errores = (string) stream_get_contents($tuberias[$i][2]);
                proc_close($proceso);
                $partes = explode('@@', $salida);
                $respuestas[$i] = json_decode((string) end($partes), true) ?? ['ok' => null, 'salida' => $salida, 'errores' => $errores];
            }
            $this->db->commit();
            $this->db->begin_transaction();

            $conLinea = array_filter($respuestas, fn ($r) => ($r['linea'] ?? null) !== null);
            self::assertCount(2, array_filter($respuestas, fn ($r) => ($r['ok'] ?? null) === true), "Ronda {$ronda}: " . json_encode($respuestas));
            self::assertCount(1, $conLinea, "Ronda {$ronda}: solo uno recibe el producto: " . json_encode($respuestas));
        }
    }
}
