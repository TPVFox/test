<?php

/**
 * «Cambiar estado» de varios pedidos de proveedor (`modulos/mod_compras/funciones.php`): la comprobación de
 * los pedidos que se están editando y el cambio de estado de todos los marcados.
 *
 * Como en `FuncionesComprasIntegracionTest`, el fichero se carga aislado y las clases desde la carpeta del
 * módulo; los pedidos se siembran en la transacción del caso. Los fallos de la base se provocan con una
 * clase de pedidos que devuelve el error como lo devuelve la consulta; el registro de PHP va a un fichero aparte.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModCompras;

use TPVFox\Test\CargaAislada;
use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PedidosConTemporalIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private string $registroDePhp;

    protected function setUp(): void
    {
        parent::setUp();
        CargaAislada::llamar(function (): void {
            $this->incluirTPVFox('/modulos/mod_compras/funciones.php');
        });
        $this->incluirTPVFox('/controllers/Controladores.php');
        $cwd = (string) getcwd();
        chdir(RUTA_TPVFOX . '/modulos/mod_compras');
        try {
            $this->incluirTPVFox('/modulos/mod_compras/clases/pedidosCompras.php');
        } finally {
            chdir($cwd);
        }
        $this->siembra = new Siembra($this->db);
        $this->registroDePhp = (string) tempnam(sys_get_temp_dir(), 'compras');
        ini_set('error_log', $this->registroDePhp);
    }

    protected function tearDown(): void
    {
        unlink($this->registroDePhp);
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.php
     *
     * @group esperado
     * @group pedido
     * @group bajo
     *
     * @que-ocurre-hoy Se pregunta por los pedidos marcados que tienen un temporal abierto.
     * @que-deberia-ocurrir Lo mismo: solo esos.
     * @por-que-ocurre —
     * @como-deberia-funcionar Comprobar cada pedido marcado.
     */
    public function test_devuelveLosPedidosQueTienenTemporal(): void
    {
        $proveedor = $this->siembra->proveedor('Proveedor de los temporales');
        $conTemporal = $this->pedido($proveedor, 911);
        $sinTemporal = $this->pedido($proveedor, 912);
        $this->temporalDe($conTemporal, $proveedor);

        $resultado = \pedidosConTemporal(new \PedidosCompras($this->db), [$conTemporal, $sinTemporal]);

        self::assertSame(['temporales' => [$conTemporal]], $resultado);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.php
     *
     * @group esperado
     * @group pedido
     * @group bajo
     *
     * @que-ocurre-hoy Si la lectura de los temporales falla, el array del error cuenta como un temporal y se pregunta por un pedido que no se está editando.
     * @que-deberia-ocurrir Avisar de que no se pudo comprobar y no cambiar nada.
     * @por-que-ocurre El resultado de la lectura se cuenta sin mirar si es un error.
     * @como-deberia-funcionar Mirar el error antes de contar; el detalle, al registro.
     */
    public function test_siNoSeLeenLosTemporalesDevuelveElError(): void
    {
        $proveedor = $this->siembra->proveedor('Proveedor sin lectura');
        $pedido = $this->pedido($proveedor, 913);
        $pedidos = new class($this->db) extends \PedidosCompras {
            public function TodosTemporal($idPedpro = 0)
            {
                return ['error' => 'Table pedprotemporales is marked as crashed', 'consulta' => 'SELECT ...'];
            }
        };

        $resultado = \pedidosConTemporal($pedidos, [$pedido]);

        self::assertArrayNotHasKey('temporales', $resultado);
        self::assertStringContainsString('No se pudo comprobar', $resultado['error']);
        self::assertStringNotContainsString('crashed', $resultado['error']);
        self::assertStringContainsString('crashed', (string) file_get_contents($this->registroDePhp));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.php
     *
     * @group esperado
     * @group pedido
     * @group bajo
     *
     * @que-ocurre-hoy Cambia el estado de todos los pedidos marcados.
     * @que-deberia-ocurrir Lo mismo.
     * @por-que-ocurre —
     * @como-deberia-funcionar Cambiarlos todos en una transacción.
     */
    public function test_cambiaElEstadoDeLosPedidosMarcados(): void
    {
        $proveedor = $this->siembra->proveedor('Proveedor del cambio');
        $uno = $this->pedido($proveedor, 914);
        $dos = $this->pedido($proveedor, 915);

        $resultado = \cambiarEstadoPedidos(new \PedidosCompras($this->db), [$uno, $dos], 'Facturado');

        self::assertSame([], $resultado);
        self::assertSame(['Facturado', 'Facturado'], [$this->estado($uno), $this->estado($dos)]);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.php
     *
     * @group esperado
     * @group pedido
     * @group bajo
     *
     * @que-ocurre-hoy Si un pedido falla, los anteriores quedan cambiados y los siguientes no.
     * @que-deberia-ocurrir Que no cambie ninguno y el aviso diga cuál falló.
     * @por-que-ocurre Cada pedido se cambia por su cuenta, sin transacción.
     * @como-deberia-funcionar Cambiarlos en una transacción y deshacerla si uno falla.
     */
    public function test_siUnPedidoFallaNingunoCambia(): void
    {
        $proveedor = $this->siembra->proveedor('Proveedor del fallo');
        $uno = $this->pedido($proveedor, 916);
        $dos = $this->pedido($proveedor, 917);
        $pedidos = new class($this->db) extends \PedidosCompras {
            public int $falla = 0;

            public function modEstadoPedido($idPedido, $estado)
            {
                if ($idPedido === $this->falla) {
                    return ['error' => 'Lock wait timeout exceeded', 'consulta' => 'UPDATE ...'];
                }

                return parent::modEstadoPedido($idPedido, $estado);
            }
        };
        $pedidos->falla = $dos;

        $resultado = \cambiarEstadoPedidos($pedidos, [$uno, $dos], 'Facturado');

        self::assertStringContainsString('pedido ' . $dos, $resultado['error']);
        self::assertStringNotContainsString('Lock wait', $resultado['error']);
        self::assertStringContainsString('Lock wait', (string) file_get_contents($this->registroDePhp));
        self::assertSame(['Guardado', 'Guardado'], [$this->estado($uno), $this->estado($dos)]);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/tareas/pedidoDesdePosstock.php, modulos/mod_compras/funciones.php
     *
     * @group defecto
     * @group robustez
     * @group medio
     *
     * @que-ocurre-hoy Hacer el pedido desde POSStock sobre un pedido guardado hoy crea el temporal, le pone el número
     *   y pasa el pedido a «Sin Guardar» sin transacción: si falla el último paso, queda el temporal con número y el
     *   pedido «Guardado» (DEV-101).
     * @que-deberia-ocurrir Que no quede nada.
     * @por-que-ocurre Las tres escrituras van sueltas y solo se mira la última.
     * @como-deberia-funcionar Las tres en una transacción, mirando cada resultado (TQC/CC-2026-018).
     */
    public function test_siFallaAbrirElPedidoGuardadoNoQuedaElTemporal(): void
    {
        $proveedor = $this->siembra->proveedor('Proveedor del punto de pedido');
        $id = $this->pedido($proveedor, 918);
        $pedidos = new class($this->db) extends \PedidosCompras {
            public function modEstadoPedido($idPedido, $estado)
            {
                return ['error' => 'Lock wait timeout exceeded', 'consulta' => 'UPDATE ...'];
            }
        };
        $pedido = ['id' => $id, 'idUsuario' => $this->siembra->usuarioPorDefecto(), 'Fecha' => '2026-02-01 00:00:00'];

        $resultado = \abrirPedidoGuardadoEnTemporal($pedidos, $pedido, $this->siembra->tiendaPorDefecto(), [], $proveedor);

        self::assertSame('Lock wait timeout exceeded', $resultado['error'] ?? null);
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM pedprotemporales WHERE idProveedor = {$proveedor}")->fetch_row()[0]);
        self::assertSame('Guardado', $this->estado($id));
    }

    private function pedido(int $proveedor, int $numero): int
    {
        $tienda = $this->siembra->tiendaPorDefecto();
        $usuario = $this->siembra->usuarioPorDefecto();
        $this->db->query("INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES ({$numero}, 0, '2026-02-01', {$tienda}, {$usuario}, {$proveedor}, 'Guardado', 0, 0)");

        return (int) $this->db->insert_id;
    }

    private function temporalDe(int $pedido, int $proveedor): void
    {
        $tienda = $this->siembra->tiendaPorDefecto();
        $usuario = $this->siembra->usuarioPorDefecto();
        $this->db->query("INSERT INTO pedprotemporales (estadoPedPro, idTienda, idUsuario, Fecha, fechaInicio, idProveedor, total, Productos, idPedpro) VALUES ('Sin Guardar', {$tienda}, {$usuario}, '2026-02-04', NOW(), {$proveedor}, 0, '[]', {$pedido})");
    }

    private function estado(int $id): string
    {
        return (string) $this->db->query("SELECT estado FROM pedprot WHERE id = {$id}")->fetch_row()[0];
    }
}
