<?php

/**
 * «Cambiar estado» de los listados de pedidos, albaranes y facturas de clientes: la ventana con el nuevo estado y la
 * orden que lo cambia en los documentos marcados, con su permiso, a cualquiera de sus estados —es la herramienta para
 * reparar un estado que quedó mal—, y preguntando antes si alguno tiene un temporal abierto.
 *
 * Las órdenes se despachan en el proceso, con un permiso de pega.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\DespachoTareas;
use TPVFox\Test\Siembra\Siembra;

final class CambiarEstadoListadosIntegracionTest extends CasoIntegracion
{
    private const RUTA_TAREAS = RUTA_TPVFOX . '/modulos/mod_venta/tareas.php';

    private Siembra $siembra;

    private int $idArticulo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siembra = new Siembra($this->db);
        $_SESSION['usuarioTpv'] = ['id' => $this->siembra->usuarioPorDefecto()];
        $_SESSION['tiendaTpv'] = ['idTienda' => $this->siembra->tiendaPorDefecto()];
        $this->idArticulo = $this->siembra->articulo('Articulo de cambiar estado');
    }

    protected function tearDown(): void
    {
        unset($_SESSION['usuarioTpv'], $_SESSION['tiendaTpv']);
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group defecto
     * @group listado
     * @group estados
     * @group critico
     *
     * @que-ocurre-hoy «Cambiar estado» no pide nada al servidor: no hay ventana ni orden.
     * @que-deberia-ocurrir La ventana ofrece los tres estados del documento: Guardado, Sin guardar y Procesado.
     * @por-que-ocurre La ventana nunca se escribió.
     * @como-deberia-funcionar Como la de compras: un desplegable con el nuevo estado y el botón «Cambiar».
     */
    public function test_laVentanaOfreceLosTresEstados(): void
    {
        $respuesta = $this->despachar(['pulsado' => 'modalCambioEstado', 'dedonde' => 'albaran'], true);

        $html = (string) ($respuesta['html'] ?? '');
        self::assertStringContainsString('<option value="Guardado">', $html);
        self::assertStringContainsString('<option value="Procesado">', $html);
        // La grafía que escribe la pantalla al editar y que comprueban el pedido, el albarán y la factura (C-37)
        self::assertStringContainsString('<option value="Sin guardar">', $html);
        self::assertStringContainsString("cambiarEstadoDocumentos('albaran')", $html, 'El botón Cambiar');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     *
     * @group defecto
     * @group listado
     * @group estados
     * @group critico
     *
     * @que-ocurre-hoy El estado de los documentos marcados no cambia.
     * @que-deberia-ocurrir El pedido, los albaranes y la factura marcados pasan al estado elegido.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Cambiar cada documento con el método de su clase.
     */
    public function test_cambiaElEstadoDeLosMarcados(): void
    {
        $idPedido = $this->siembra->pedidoVentaCliente($this->idArticulo, 1.0, '2026-11-30');
        $idAlbaran1 = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1.0, '2026-11-30');
        $idAlbaran2 = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1.0, '2026-11-30');
        $idFactura = $this->siembra->facturarAlbaranCliente($this->siembra->ventaAlbaranCliente($this->idArticulo, 1.0, '2026-11-30'));

        $pedido = $this->cambiar('pedido', [$idPedido], 'Procesado');
        $albaranes = $this->cambiar('albaran', [$idAlbaran1, $idAlbaran2], 'Procesado');
        $factura = $this->cambiar('factura', [$idFactura], 'Procesado');

        self::assertArrayNotHasKey('error', $pedido);
        self::assertArrayNotHasKey('error', $albaranes);
        self::assertArrayNotHasKey('error', $factura);
        self::assertSame('Procesado', $this->estado('pedclit', $idPedido));
        self::assertSame('Procesado', $this->estado('albclit', $idAlbaran1));
        self::assertSame('Procesado', $this->estado('albclit', $idAlbaran2));
        self::assertSame('Procesado', $this->estado('facclit', $idFactura));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     *
     * @group defecto
     * @group listado
     * @group permisos
     * @group critico
     *
     * @que-ocurre-hoy No hay orden.
     * @que-deberia-ocurrir Sin el permiso de cambiar estado de la vista, la ventana y el cambio se rechazan.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Consultar CambiarEstadoPedido, CambiarEstadoAlbaran o CambiarEstadoFactura.
     */
    public function test_sinPermisoNoSeCambia(): void
    {
        $idAlbaran = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1.0, '2026-11-30');

        $ventana = $this->despachar(['pulsado' => 'modalCambioEstado', 'dedonde' => 'albaran'], false);
        $cambio = $this->despachar(['pulsado' => 'cambiarEstadoDocumentos', 'dedonde' => 'albaran', 'ids' => [(string) $idAlbaran], 'estado' => 'Procesado'], false);

        self::assertStringContainsString('No tiene permiso para cambiar el estado.', (string) ($ventana['error'] ?? ''));
        self::assertStringContainsString('No tiene permiso para cambiar el estado.', (string) ($cambio['error'] ?? ''));
        self::assertSame('Guardado', $this->estado('albclit', $idAlbaran));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     *
     * @group defecto
     * @group listado
     * @group estados
     * @group critico
     *
     * @que-ocurre-hoy No hay orden.
     * @que-deberia-ocurrir Un estado que no es del documento se rechaza y no se cambia nada.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Aceptar solo los estados de la ventana.
     */
    public function test_unEstadoFueraDeLaListaSeRechaza(): void
    {
        $idAlbaran = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1.0, '2026-11-30');

        $respuesta = $this->cambiar('albaran', [$idAlbaran], 'Inventado');

        self::assertStringContainsString('El estado no es válido.', (string) ($respuesta['error'] ?? ''));
        self::assertSame('Guardado', $this->estado('albclit', $idAlbaran));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     *
     * @group defecto
     * @group listado
     * @group borrador
     * @group critico
     *
     * @que-ocurre-hoy No hay orden.
     * @que-deberia-ocurrir Con un documento marcado con un temporal abierto, no se cambia nada y se dice cuál es;
     *   confirmado, se cambian todos.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Buscar el temporal de cada documento antes de cambiar y preguntar.
     */
    public function test_conUnTemporalPreguntaAntes(): void
    {
        $idLibre = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1.0, '2026-11-30');
        $idEditado = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1.0, '2026-11-30', ['estado' => 'Sin Guardar']);
        $this->siembra->albaranTemporal([], [], ['Numalbcli' => $idEditado]);

        $sinConfirmar = $this->cambiar('albaran', [$idLibre, $idEditado], 'Guardado');
        $antes = [$this->estado('albclit', $idLibre), $this->estado('albclit', $idEditado)];
        $confirmado = $this->cambiar('albaran', [$idLibre, $idEditado], 'Procesado', '1');

        self::assertSame([$idEditado], array_map('intval', $sinConfirmar['temporales'] ?? []), 'Dice cuál tiene temporal');
        self::assertSame(['Guardado', 'Sin Guardar'], $antes, 'Sin confirmar no cambia ninguno');
        self::assertArrayNotHasKey('temporales', $confirmado);
        self::assertSame('Procesado', $this->estado('albclit', $idLibre));
        self::assertSame('Procesado', $this->estado('albclit', $idEditado));
    }

    /** @param int[] $ids */
    private function cambiar(string $dedonde, array $ids, string $estado, string $confirmado = '0'): array
    {
        return $this->despachar([
            'pulsado'    => 'cambiarEstadoDocumentos',
            'dedonde'    => $dedonde,
            'ids'        => array_map('strval', $ids),
            'estado'     => $estado,
            'confirmado' => $confirmado,
        ], true);
    }

    private function estado(string $tabla, int $id): string
    {
        return (string) $this->db->query("SELECT estado FROM {$tabla} WHERE id = {$id}")->fetch_row()[0];
    }

    /** @param array<string, mixed> $post */
    private function despachar(array $post, bool $conPermiso): array
    {
        $permisos = $conPermiso
            ? new class {
                public function getAccion($accion, $vista = []): int
                {
                    return 1;
                }
            }
            : new class {
                public function getAccion($accion, $vista = []): int
                {
                    return 0;
                }
            };
        $respuesta = DespachoTareas::invocar(self::RUTA_TAREAS, $this->db, $post, ['ClasePermisos' => $permisos]);
        if (is_string($respuesta)) {
            $respuesta = json_decode($respuesta, true);
        }

        return is_array($respuesta) ? $respuesta : [];
    }
}
