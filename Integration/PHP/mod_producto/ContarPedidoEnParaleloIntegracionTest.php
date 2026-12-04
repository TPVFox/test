<?php
/**
 * Contar el mismo pedido desde dos procesos a la vez (TQB/CC-2026-012, FM-153).
 *
 * Las demás pruebas corren dentro de una transacción que se deshace; esta no puede: dos procesos solo se ven si lo
 * escrito está confirmado. Por eso crea sus datos confirmados y los borra al terminar, también si falla.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class ContarPedidoEnParaleloIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;
    private int $tienda;
    private int $usuario;
    /** @var int[] */
    private array $articulos = [];
    /** @var int[] */
    private array $incidencias = [];
    private int $proveedor = 0;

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
        if ($this->articulos !== []) {
            $lista = implode(',', $this->articulos);
            // Las hojas y sus incidencias, antes de borrar las líneas que las enlazan a los productos
            $hojas = [];
            $numeros = [];
            foreach ($this->db->query("SELECT DISTINCT h.id, h.idIncidencia FROM stocksRegularizaciont h JOIN stocksRegularizacion r ON r.idstocksRegularizaciont = h.id WHERE r.idArticulo IN ({$lista})")->fetch_all(MYSQLI_ASSOC) as $fila) {
                $hojas[] = (int) $fila['id'];
                $numeros[] = (int) $fila['idIncidencia'];
            }
            $this->db->query('SET FOREIGN_KEY_CHECKS = 0');
            foreach (['stocksRegularizacion', 'historico_precios', 'acumulado_compras', 'articulosStocks', 'articulosTiendas', 'articulosPrecios', 'articulosProveedores', 'articulosFamilias', 'articulosCodigoBarras', 'articulosClientes', 'articulos'] as $tabla) {
                $this->db->query("DELETE FROM {$tabla} WHERE idArticulo IN ({$lista})");
            }
            if ($this->incidencias !== []) {
                $propias = implode(',', $this->incidencias);
                $this->db->query("DELETE FROM modulo_incidencia WHERE num_incidencia IN ({$propias})");
                $this->db->query("DELETE FROM modulo_incidenciat WHERE id IN ({$propias})");
            }
            if ($this->proveedor > 0) {
                $this->db->query("DELETE FROM pedprolinea WHERE idpedpro IN (SELECT id FROM pedprot WHERE idProveedor = {$this->proveedor})");
                $this->db->query("DELETE FROM pedprot WHERE idProveedor = {$this->proveedor}");
                $this->db->query("DELETE FROM proveedores WHERE idProveedor = {$this->proveedor}");
            }
            foreach ($hojas as $hoja) {
                $this->db->query("DELETE FROM stocksRegularizaciont WHERE id = {$hoja}");
            }
            foreach ($numeros as $numero) {
                $this->db->query("DELETE FROM modulo_incidencia WHERE num_incidencia = {$numero}");
                $this->db->query("DELETE FROM modulo_incidenciat WHERE id = {$numero}");
            }
            $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
            $this->db->commit();
        }
        parent::tearDown();
    }

    /** Un pedido guardado con un producto, todo confirmado. @return array{0:int,1:int} idPedido, idArticulo */
    private function pedidoConfirmado(): array
    {
        if ($this->proveedor === 0) {
            $this->proveedor = $this->siembra->proveedor('Paralelo ' . bin2hex(random_bytes(3)));
        }
        $articulo = $this->siembra->articulo('Paralelo ' . bin2hex(random_bytes(3)), ['iva' => 10]);
        $this->articulos[] = $articulo;
        $this->siembra->existenciaRegistrada($articulo, 10.0);
        $this->db->query("INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (NULL, 0, '2026-12-04', {$this->tienda}, {$this->usuario}, {$this->proveedor}, 'Guardado', 1, 1.1)");
        $pedido = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO pedprolinea (idpedpro, idArticulo, cref, ref_prov, ccodbar, cdetalle, ncant, nunidades, costeSiva, iva, nfila, estadoLinea) VALUES ({$pedido}, {$articulo}, 'P', '', '', 'Paralelo', 1, 1, 1, 10, 1, 'Activo')");
        $this->db->commit();
        $this->db->begin_transaction();

        return [$pedido, $articulo];
    }

    /** Lanza un «Contar» en su propio proceso, que espera al instante dado para arrancar a la vez que los demás. @return resource */
    private function lanzar(int $idPedido, float $arranque, array &$tuberias)
    {
        $guion = '$_SESSION = ["estadoTpv" => "Correcto", "usuarioTpv" => ["id" => ' . $this->usuario . ', "group_id" => 1, "login" => "pruebas", "nombre" => "Pruebas"], "tiendaTpv" => ["idTienda" => ' . $this->tienda . ']];'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_producto/tareas.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_producto', true) . '); require "./../../inicial.php";'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php"; ModeloP::usarConexion($BDTpv);'
            . ' include_once $URLCom . "/modulos/mod_producto/clases/ClaseHojasConteo.php";'
            . ' while (microtime(true) < ' . var_export($arranque, true) . ') { usleep(200); }'
            . ' echo "@@" . json_encode((new ClaseHojasConteo())->contarPedido(' . $idPedido . ', 0, ' . $this->tienda . ', ' . $this->usuario . '));';

        return proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $guion], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias);
    }

    /** @return array<int,array<string,mixed>> */
    private function recoger(array $procesos, array $tuberias): array
    {
        $respuestas = [];
        foreach ($procesos as $i => $proceso) {
            $salida = (string) stream_get_contents($tuberias[$i][1]);
            $errores = (string) stream_get_contents($tuberias[$i][2]);
            proc_close($proceso);
            $partes = explode('@@', $salida);
            $respuestas[$i] = json_decode((string) end($partes), true) ?? ['ok' => null, 'salida' => $salida, 'errores' => $errores];
        }

        return $respuestas;
    }

    /** @comportamiento Dos «Contar» a la vez del mismo pedido: las dos responden bien, pero queda una sola hoja y una sola incidencia con el pedido. Diez rondas. */
    public function test_dosContarAlaVezSoloCreanUnaHoja(): void
    {
        for ($ronda = 1; $ronda <= 10; $ronda++) {
            [$pedido] = $this->pedidoConfirmado();
            $tuberias = [[], []];
            $arranque = microtime(true) + 0.6;
            $procesos = [$this->lanzar($pedido, $arranque, $tuberias[0]), $this->lanzar($pedido, $arranque, $tuberias[1])];

            $respuestas = $this->recoger($procesos, $tuberias);
            $this->db->commit();
            $this->db->begin_transaction();
            $hojas = $this->db->query("SELECT h.id FROM stocksRegularizaciont h JOIN modulo_incidencia i ON i.num_incidencia = h.idIncidencia WHERE h.tipoConteo = 'De un pedido' AND i.dedonde = 'mod_compras' AND i.vista = 'pedido' AND i.id_documento = {$pedido}")->fetch_all(MYSQLI_NUM);

            self::assertSame(2, count(array_filter($respuestas, fn ($r) => ($r['ok'] ?? null) === true)), "Ronda {$ronda}: " . json_encode($respuestas));
            self::assertCount(1, $hojas, "Ronda {$ronda}: una sola hoja del pedido");
        }
    }
}
