<?php

/**
 * Repetir un pedido de cliente desde el listado (`modulos/mod_venta/tareas.php`, orden `repetirPedido`): un temporal
 * con el cliente y, de cada línea activa, el producto y las unidades al precio vigente —la tarifa del cliente o el
 * PVP—; un producto de baja, eliminado y avisado; con el permiso de crear; el pedido original, intacto.
 *
 * La orden se despacha en el proceso, con un permiso de pega.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\DespachoTareas;
use TPVFox\Test\Siembra\Siembra;

final class RepetirPedidoVentaIntegracionTest extends CasoIntegracion
{
    private const RUTA_TAREAS = RUTA_TPVFOX . '/modulos/mod_venta/tareas.php';

    private Siembra $siembra;

    private int $idUsuario;

    private int $idTienda;

    private int $idCliente;

    private int $conTarifa;

    private int $sinTarifa;

    private int $deBaja;

    private int $idPedido;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siembra = new Siembra($this->db);
        $this->idUsuario = $this->siembra->usuarioPorDefecto();
        $this->idTienda = $this->siembra->tiendaPorDefecto();
        $_SESSION['usuarioTpv'] = ['id' => $this->idUsuario];
        $_SESSION['tiendaTpv'] = ['idTienda' => $this->idTienda];
        $this->idCliente = $this->siembra->cliente('Cliente que repite');
        // Un producto con tarifa del cliente, otro a su PVP y otro de baja; en el pedido, a otros precios
        $this->conTarifa = $this->siembra->articulo('Pan con tarifa', ['iva' => 4]);
        $this->siembra->precioYTienda($this->conTarifa, 2.08, 2.0, 1);
        $this->db->query("INSERT INTO articulosClientes (idArticulo, idClientes, pvpSiva, pvpCiva, fechaActualizacion, estado) VALUES ({$this->conTarifa}, {$this->idCliente}, 1.5, 1.56, NOW(), 1)");
        $this->sinTarifa = $this->siembra->articulo('Leche a su precio', ['iva' => 4]);
        $this->siembra->precioYTienda($this->sinTarifa, 3.12, 3.0, 1);
        $this->deBaja = $this->siembra->articulo('Galleta de baja', ['iva' => 4, 'estado' => 'Baja']);
        $this->siembra->precioYTienda($this->deBaja, 1.04, 1.0, 1);
        $this->idPedido = $this->siembra->pedidoVentaCliente($this->conTarifa, 4.0, '2026-11-20', ['idCliente' => $this->idCliente]);
        $this->siembra->lineaPedidoVentaCliente($this->idPedido, $this->sinTarifa, 2.0);
        $this->siembra->lineaPedidoVentaCliente($this->idPedido, $this->deBaja, 1.0);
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
     * @group mejora
     * @group pedido
     * @group medio
     *
     * @que-ocurre-hoy No se puede repetir un pedido.
     * @que-deberia-ocurrir Un temporal sin pedido, del mismo cliente, con el producto y las unidades de cada línea al
     *   precio vigente —la tarifa del cliente o el PVP—, a nombre de la sesión; el pedido original, intacto.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Tomar el producto y las unidades y buscarlo como al añadirlo a mano.
     */
    public function test_repetirUnPedidoCreaSuTemporalAlPrecioVigente(): void
    {
        $respuesta = $this->despachar(['pulsado' => 'repetirPedido', 'id' => (string) $this->idPedido], true);

        $temporal = $this->db->query('SELECT * FROM pedcliltemporales WHERE id = ' . (int) ($respuesta['id'] ?? 0))->fetch_assoc();
        self::assertNotNull($temporal, 'El temporal existe');
        self::assertSame([(string) $this->idCliente, null, (string) $this->idUsuario, (string) $this->idTienda], [$temporal['idCliente'], $temporal['Numpedcli'], $temporal['idUsuario'], $temporal['idTienda']]);
        self::assertStringStartsWith(date('Y-m-d'), (string) $temporal['Fecha']);
        $lineas = json_decode((string) $temporal['Productos'], true);
        self::assertSame([(string) $this->conTarifa, 4.0, 1.5, 1.56, 6.0, 'Activo'], [(string) $lineas[0]['idArticulo'], (float) $lineas[0]['nunidades'], (float) $lineas[0]['pvpSiva'], (float) $lineas[0]['precioCiva'], (float) $lineas[0]['importe'], $lineas[0]['estadoLinea']], 'La tarifa del cliente');
        self::assertSame([(string) $this->sinTarifa, 2.0, 3.0, 6.0], [(string) $lineas[1]['idArticulo'], (float) $lineas[1]['nunidades'], (float) $lineas[1]['pvpSiva'], (float) $lineas[1]['importe']], 'El PVP');
        self::assertSame(12.48, (float) $temporal['total']);
        self::assertSame('Guardado', $this->db->query('SELECT estado FROM pedclit WHERE id = ' . $this->idPedido)->fetch_row()[0], 'El pedido original, igual');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group mejora
     * @group pedido
     * @group medio
     *
     * @que-ocurre-hoy No se puede repetir un pedido.
     * @que-deberia-ocurrir Un producto de baja se copia eliminado, sin contar, y la respuesta lo nombra para avisar.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar La línea del producto de baja, con el estado «Eliminado».
     */
    public function test_unProductoDeBajaSeCopiaEliminadoYSeAvisa(): void
    {
        $respuesta = $this->despachar(['pulsado' => 'repetirPedido', 'id' => (string) $this->idPedido], true);

        $productos = (string) ($this->db->query('SELECT Productos FROM pedcliltemporales WHERE id = ' . (int) ($respuesta['id'] ?? 0))->fetch_row()[0] ?? '[]');
        $lineas = json_decode($productos, true);
        self::assertCount(3, $lineas);
        self::assertSame([(string) $this->deBaja, 'Eliminado'], [(string) $lineas[2]['idArticulo'], $lineas[2]['estadoLinea']]);
        self::assertSame(['Galleta de baja'], $respuesta['bajas'] ?? null);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     *
     * @group mejora
     * @group pedido
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy No se puede repetir un pedido.
     * @que-deberia-ocurrir Sin el permiso de crear pedidos, la orden se rechaza y no crea nada.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Consultar el permiso Crear del listado de pedidos.
     */
    public function test_sinElPermisoDeCrearNoSeRepite(): void
    {
        $antes = $this->cuantosTemporales();

        $respuesta = $this->despachar(['pulsado' => 'repetirPedido', 'id' => (string) $this->idPedido], false);

        self::assertStringContainsString('No tiene permiso para crear pedidos.', (string) ($respuesta['error'] ?? ''));
        self::assertSame($antes, $this->cuantosTemporales());
    }

    private function cuantosTemporales(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM pedcliltemporales WHERE idCliente = ' . $this->idCliente)->fetch_row()[0];
    }

    /** @param array<string, string> $post */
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
