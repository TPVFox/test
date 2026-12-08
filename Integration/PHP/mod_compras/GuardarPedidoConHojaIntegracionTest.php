<?php

/**
 * Guardar un pedido de compras que tiene una hoja de conteo (`TQB/CC-2026-012`): el enlace de la hoja pasa del
 * temporal al pedido guardado; si el enlace falla, el pedido se guarda igual; con productos de peso, el guardado
 * devuelve el pedido por el que hay que preguntar los que han llegado a 0 —sin crear nada ni escribir en la sesión—, y
 * sin ellos o con sus hojas de 0 ya hechas, no pregunta. El pedido no depende de su hoja.
 *
 * Cada caso corre dentro de una transacción que se deshace al terminar.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModCompras;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class GuardarPedidoConHojaIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private \PedidosCompras $pedidos;
    private \ClaseHojasConteo $hojas;
    private int $tienda;
    private int $usuario;
    private int $proveedor;

    protected function setUp(): void
    {
        parent::setUp();
        $cwd = (string) getcwd();
        chdir(RUTA_TPVFOX . '/modulos/mod_compras');
        try {
            $this->incluirTPVFox('/modulos/mod_compras/clases/pedidosCompras.php');
        } finally {
            chdir($cwd);
        }
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseArticulosStocks.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
        $this->proveedor = $this->siembra->proveedor('Proveedor del pedido');
        $this->pedidos = new \PedidosCompras($this->db);
        $this->hojas = new \ClaseHojasConteo();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        parent::tearDown();
    }

    private function producto(string $nombre, float $stock, string $tipo = 'unidad'): int
    {
        $id = $this->siembra->articulo($nombre, ['iva' => 10, 'tipo' => $tipo]);
        $this->siembra->existenciaRegistrada($id, $stock);

        return $id;
    }

    /** @param int[] $productos */
    private function temporal(array $productos): int
    {
        $lineas = [];
        foreach ($productos as $n => $idArticulo) {
            $lineas[] = ['idArticulo' => $idArticulo, 'cref' => 'R' . $idArticulo, 'ccodbar' => '', 'cdetalle' => 'Producto ' . $idArticulo, 'ref_prov' => '', 'ncant' => 1, 'nunidades' => 1,
                'ultimoCoste' => 1, 'iva' => 10, 'nfila' => $n + 1, 'estado' => 'Activo'];
        }

        return (int) $this->pedidos->insertarDatosPedidoTemporal($this->usuario, $this->tienda, 'Nuevo', '2026-12-04', $lineas, $this->proveedor)['id'];
    }

    private function guardar(int $temporal): array
    {
        $_SESSION = ['tiendaTpv' => ['idTienda' => $this->tienda], 'usuarioTpv' => ['id' => $this->usuario]];
        $_POST = ['fecha' => '04-12-2026', 'estado' => 'Nuevo', 'idTemporal' => (string) $temporal];

        return $this->pedidos->guardarPedido();
    }

    private function documentos(int $hoja): array
    {
        $incidencia = (int) $this->db->query("SELECT idIncidencia FROM stocksRegularizaciont WHERE id = {$hoja}")->fetch_row()[0];

        return $this->db->query("SELECT dedonde, vista, id_documento FROM modulo_incidencia WHERE num_incidencia = {$incidencia}")->fetch_all(MYSQLI_NUM);
    }

    /** @comportamiento Al guardar el pedido en preparación, la hoja que se creó desde su temporal queda enlazada al pedido guardado. */
    public function test_alGuardarElPedidoElEnlaceDeLaHojaPasaAlPedido(): void
    {
        $a = $this->producto('Manzana', 5);
        $temporal = $this->temporal([$a]);
        $hoja = (int) $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario)['id'];

        $respuesta = $this->guardar($temporal);

        self::assertArrayHasKey('id_guardo', $respuesta, json_encode($respuesta));
        self::assertContains(['mod_compras', 'pedido', (string) $respuesta['id_guardo']], $this->documentos($hoja));
        self::assertNull($this->db->query("SELECT idPedidoTemporal FROM stocksRegularizaciont WHERE id = {$hoja}")->fetch_row()[0]);
    }

    /** @comportamiento Si el enlace falla, el pedido se guarda igual y sin errores para quien guarda. */
    public function test_siElEnlaceFallaElPedidoSeGuardaIgual(): void
    {
        $a = $this->producto('Manzana', 5);
        $temporal = $this->temporal([$a]);
        $hoja = (int) $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario)['id'];
        $this->db->query("UPDATE stocksRegularizaciont SET idIncidencia = 987654321 WHERE id = {$hoja}");
        ini_set('error_log', sys_get_temp_dir() . '/guardar-pedido-con-hoja.log');

        $respuesta = $this->guardar($temporal);

        self::assertArrayHasKey('id_guardo', $respuesta, json_encode($respuesta));
        self::assertArrayNotHasKey('errores', $respuesta);
        self::assertSame('Guardado', $this->db->query("SELECT estado FROM pedprot WHERE id = {$respuesta['id_guardo']}")->fetch_row()[0]);
    }

    /** @comportamiento Si el enlace no se hace, sin excepción, el registro de PHP dice qué pedido quedó sin su hoja (`TQC/CC-2026-019`). */
    public function test_siElEnlaceNoSeHaceQuedaEnElRegistro(): void
    {
        $a = $this->producto('Manzana', 5);
        $temporal = $this->temporal([$a]);
        $hoja = (int) $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario)['id'];
        $this->db->query("UPDATE stocksRegularizaciont SET idIncidencia = 987654321 WHERE id = {$hoja}");
        $registro = (string) tempnam(sys_get_temp_dir(), 'pedido-hoja');
        ini_set('error_log', $registro);

        $respuesta = $this->guardar($temporal);
        $escrito = (string) file_get_contents($registro);
        unlink($registro);

        self::assertArrayHasKey('id_guardo', $respuesta, json_encode($respuesta));
        self::assertStringContainsString('No se enlazó la hoja de conteo con el pedido ' . $respuesta['id_guardo'], $escrito);
    }

    /** @comportamiento El pedido se guarda con su hoja sin crear, sin contar o abierta. */
    public function test_elPedidoSeGuardaConLaHojaSinContar(): void
    {
        $a = $this->producto('Manzana', 5);
        $sinHoja = $this->guardar($this->temporal([$a]));
        $temporal = $this->temporal([$a]);
        $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario);
        $conHoja = $this->guardar($temporal);

        self::assertArrayHasKey('id_guardo', $sinHoja);
        self::assertArrayHasKey('id_guardo', $conHoja);
        self::assertArrayNotHasKey('errores', $conHoja);
    }

    /** @comportamiento Con productos de peso el guardado devuelve el pedido por el que preguntar los que han llegado a 0, sin crear nada ni escribir en la sesión; sin ellos, no pregunta. */
    public function test_conProductosDePesoSeApuntaLaPregunta(): void
    {
        $peso = $this->producto('Manzana', 5, 'peso');
        $unidad = $this->producto('Pera', 7);

        $conPeso = $this->guardar($this->temporal([$peso, $unidad]));
        $sesionConPeso = $_SESSION;
        $sinPeso = $this->guardar($this->temporal([$unidad]));

        self::assertSame((int) $conPeso['id_guardo'], $conPeso['preguntaCeros'] ?? null, json_encode($conPeso));
        self::assertArrayNotHasKey('preguntaCeros', $sesionConPeso);
        self::assertArrayNotHasKey('preguntaCeros', $sinPeso);
        self::assertArrayHasKey('id_guardo', $sinPeso);
        self::assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM stocksRegularizaciont WHERE tipoConteo = 'De un pedido'")->fetch_row()[0], 'Guardar no crea hojas');
    }

    /** La pregunta de los 0 desactivada en la configuración del local. */
    private function sinPreguntaDeCeros(): void
    {
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'");
        $this->db->query("INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'mod_producto_conteo', '{\"preguntar_ceros_pedido\":0}', NOW())");
    }

    /** @comportamiento Con la pregunta desactivada el guardado no devuelve ni apunta nada aunque haya productos de peso, y el pedido se guarda igual (`TQB/CC-2026-038`). */
    public function test_conLaPreguntaDesactivadaNoSeApuntaPeroElPedidoSeGuarda(): void
    {
        $peso = $this->producto('Manzana', 5, 'peso');
        $this->sinPreguntaDeCeros();

        $guardado = $this->guardar($this->temporal([$peso]));

        self::assertArrayHasKey('id_guardo', $guardado);
        self::assertArrayNotHasKey('errores', $guardado);
        self::assertArrayNotHasKey('preguntaCeros', $guardado);
        self::assertArrayNotHasKey('preguntaCeros', $_SESSION);
    }

    /** @comportamiento Con la pregunta desactivada, la hoja de 0 de ese pedido se sigue creando a mano. */
    public function test_conLaPreguntaDesactivadaLaHojaDeCerosSeCreaAMano(): void
    {
        $peso = $this->producto('Manzana', 5, 'peso');
        $this->sinPreguntaDeCeros();
        $guardado = $this->guardar($this->temporal([$peso]));

        $hoja = $this->hojas->hojaDeCeros((int) $guardado['id_guardo'], [$peso], $this->usuario, $this->tienda, true);

        self::assertTrue($hoja['ok'] ?? false, json_encode($hoja));
        self::assertSame('1', (string) $this->db->query("SELECT COUNT(*) FROM stocksRegularizaciont WHERE tipoConteo = 'De un pedido'")->fetch_row()[0]);
    }

    /** @comportamiento Guardar otra vez el pedido, con su hoja de 0 ya hecha, no vuelve a preguntar por esos productos. */
    public function test_guardarDosVecesNoCreaOtraHojaDeCeros(): void
    {
        $peso = $this->producto('Manzana', 5, 'peso');
        $guardado = $this->guardar($this->temporal([$peso]));
        $this->hojas->hojaDeCeros((int) $guardado['id_guardo'], [$peso], $this->usuario, $this->tienda, true);

        $_POST = ['fecha' => '04-12-2026', 'estado' => 'Sin Guardar', 'idTemporal' => (string) $this->temporalDeUnPedido((int) $guardado['id_guardo'], $peso)];
        $otraVez = $this->pedidos->guardarPedido();

        self::assertArrayNotHasKey('preguntaCeros', $otraVez);
        self::assertArrayNotHasKey('preguntaCeros', $_SESSION);
        self::assertSame('1', (string) $this->db->query("SELECT COUNT(*) FROM stocksRegularizaciont WHERE tipoConteo = 'De un pedido'")->fetch_row()[0]);
    }

    /** El temporal con el que se edita un pedido ya guardado. */
    private function temporalDeUnPedido(int $pedido, int $producto): int
    {
        $id = $this->temporal([$producto]);
        $this->pedidos->addNumRealTemporal($id, $pedido);

        return $id;
    }
}
