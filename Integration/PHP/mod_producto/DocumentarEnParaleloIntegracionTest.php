<?php
/**
 * Documentar el mismo aplicado desde dos procesos a la vez (TQB/CC-2026-011).
 *
 * Las demás pruebas corren dentro de una transacción que se deshace; esta no puede: dos procesos solo se ven si lo
 * escrito está confirmado. Por eso crea sus datos confirmados y los borra al terminar, también si falla.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class DocumentarEnParaleloIntegracionTest extends CasoIntegracion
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
            $this->db->query('SET FOREIGN_KEY_CHECKS = 0');
            foreach (['stocksRegularizacion', 'historico_precios', 'acumulado_compras', 'articulosStocks', 'articulosTiendas', 'articulosPrecios', 'articulosProveedores', 'articulosFamilias', 'articulosCodigoBarras', 'articulosClientes', 'articulos'] as $tabla) {
                $this->db->query("DELETE FROM {$tabla} WHERE idArticulo IN ({$lista})");
            }
            if ($this->incidencias !== []) {
                $numeros = implode(',', $this->incidencias);
                $this->db->query("DELETE FROM modulo_incidencia WHERE num_incidencia IN ({$numeros})");
                $this->db->query("DELETE FROM modulo_incidenciat WHERE id IN ({$numeros})");
            }
            if ($this->proveedor > 0) {
                $this->db->query("DELETE FROM albproltemporales WHERE idProveedor = {$this->proveedor}");
                $this->db->query("DELETE FROM proveedores WHERE idProveedor = {$this->proveedor}");
            }
            $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
            $this->db->commit();
        }
        parent::tearDown();
    }

    /** Un producto con stock 10 y un aplicado abierto de la diferencia dada, todo confirmado. @return array{0:int,1:int} idAplicado, idArticulo */
    private function aplicadoConfirmado(float $diferencia): array
    {
        $articulo = $this->siembra->articulo('Paralelo ' . bin2hex(random_bytes(3)), ['iva' => 10]);
        $this->articulos[] = $articulo;
        $this->siembra->existenciaRegistrada($articulo, 10.0);
        $numero = 970000000 + count($this->incidencias) + random_int(1, 90000);
        $this->incidencias[] = $numero;
        $this->db->query("INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES ({$numero}, 'Abierta', {$this->usuario}, {$this->usuario}, NOW(), 'mod_producto', NOW())");
        $this->db->query("INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES ({$numero}, NOW(), {$this->usuario}, 'mod_producto', 'producto', {$articulo}, 'Averiguar', '{}', '0')");
        $this->db->query("INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado, origen, idIncidencia) VALUES ({$articulo}, {$this->tienda}, NOW(), 0, {$diferencia}, {$diferencia}, {$this->usuario}, 'Activo', 'Directo', {$numero})");
        $id = (int) $this->db->insert_id;
        $this->db->commit();
        $this->db->begin_transaction();

        return [$id, $articulo];
    }

    /** Lanza un documentar en su propio proceso, que espera al instante dado para arrancar a la vez que los demás. @return resource */
    private function lanzar(int $idAplicado, float $arranque, array &$tuberias)
    {
        $guion = '$_SESSION = ["estadoTpv" => "Correcto", "usuarioTpv" => ["id" => ' . $this->usuario . ', "group_id" => 1, "login" => "pruebas", "nombre" => "Pruebas"], "tiendaTpv" => ["idTienda" => ' . $this->tienda . ']];'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_producto/tareas.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_producto', true) . '); require "./../../inicial.php";'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php"; ModeloP::usarConexion($BDTpv);'
            . ' include_once $URLCom . "/modulos/mod_producto/clases/ClaseHojasConteo.php";'
            . ' while (microtime(true) < ' . var_export($arranque, true) . ') { usleep(200); }'
            . ' echo "@@" . json_encode((new ClaseHojasConteo())->documentar([' . $idAplicado . '], "proveedor", ' . $this->proveedor . ', "En paralelo", ' . $this->usuario . ', ' . $this->tienda . '));';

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

    private function estado(int $idAplicado): array
    {
        $this->db->commit();
        $this->db->begin_transaction();

        return $this->db->query("SELECT r.estado, r.idTemporal, r.tipoTemporal, a.stockOn, (SELECT COUNT(*) FROM albproltemporales WHERE idProveedor = {$this->proveedor}) AS temporales FROM stocksRegularizacion r JOIN articulosStocks a ON a.idArticulo = r.idArticulo AND a.idTienda = r.idTienda WHERE r.id = {$idAplicado}")->fetch_assoc();
    }

    /** @comportamiento Dos procesos que documentan el mismo aplicado a la vez: uno lo lleva al temporal y el otro se rechaza; un solo temporal y el stock no se mueve. Diez rondas. */
    public function test_dosDocumentarAlaVezSoloDocumentaUno(): void
    {
        $this->proveedor = $this->siembra->proveedor('Mermas paralelo ' . bin2hex(random_bytes(3)));
        $this->db->query("UPDATE proveedores SET estado = 'Especial' WHERE idProveedor = {$this->proveedor}");
        $this->db->commit();
        $this->db->begin_transaction();
        for ($ronda = 1; $ronda <= 10; $ronda++) {
            [$id] = $this->aplicadoConfirmado(-2.0);
            $this->db->query("UPDATE stocksRegularizacion SET fechaRegularizacion = '2026-11-27 10:00:00' WHERE id = {$id}");
            $this->db->query('DELETE FROM albproltemporales WHERE idProveedor = ' . $this->proveedor);
            $this->db->commit();
            $this->db->begin_transaction();
            $tuberias = [[], []];
            $arranque = microtime(true) + 0.6;
            $procesos = [$this->lanzar($id, $arranque, $tuberias[0]), $this->lanzar($id, $arranque, $tuberias[1])];

            $respuestas = $this->recoger($procesos, $tuberias);
            $estado = $this->estado($id);

            $buenas = count(array_filter($respuestas, fn ($r) => ($r['ok'] ?? null) === true));
            self::assertSame(1, $buenas, "Ronda {$ronda}: " . json_encode($respuestas));
            self::assertSame('Activo', $estado['estado'], "Ronda {$ronda}: documentar no cierra nada hasta guardar el albarán");
            self::assertSame('C', $estado['tipoTemporal'], "Ronda {$ronda}");
            self::assertSame(1, (int) $estado['temporales'], "Ronda {$ronda}: un solo temporal");
            self::assertEquals(10.0, (float) $estado["stockOn"], "Ronda {$ronda}: el stock no se mueve");
        }
    }
}
