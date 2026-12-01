<?php

/**
 * `cancelarAlbaran()`, `cancelarFactura()` y `cancelarPedido()` de `funciones.php`:
 * eliminan el registro temporal de un documento sin guardar, y con un albaran o factura
 * devuelven los adjuntos (pedidos o albaranes) que llevaba a estado 'Guardado'.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CargaAislada;
use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class CancelarDocumentosIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;
    private int $idArticulo;

    protected function setUp(): void
    {
        parent::setUp();
        CargaAislada::requerir(RUTA_TPVFOX . '/modulos/mod_venta/funciones.php');
        $this->incluirTPVFox('/modulos/mod_venta/clases/albaranesVentas.php');
        $this->incluirTPVFox('/modulos/mod_venta/clases/pedidosVentas.php');
        $this->incluirTPVFox('/modulos/mod_venta/clases/facturasVentas.php');

        $this->siembra = new Siembra($this->db);
        $this->idArticulo = $this->siembra->articulo('Articulo de cancelacion');
    }

    public function test_cancelarAlbaran_conIdTemporalCeroAvisaQueSoloSeCancelaLoTemporal(): void
    {
        $respuesta = \cancelarAlbaran(0, $this->db);

        self::assertSame('Info!', $respuesta['tipo']);
    }

    public function test_cancelarAlbaran_conTemporalRealLoElimina(): void
    {
        $idTemp = $this->siembra->albaranTemporal([['idArticulo' => $this->idArticulo, 'nunidades' => 1]]);

        $respuesta = \cancelarAlbaran($idTemp, $this->db);

        self::assertSame([], $respuesta, 'Sin error, cancelarAlbaran devuelve el array vacio con el que empezo');
        $fila = $this->db->query("SELECT COUNT(*) c FROM albcliltemporales WHERE id=$idTemp")->fetch_assoc();
        self::assertSame('0', $fila['c']);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php:126
     *
     * @group defecto
     * @group albaran
     * @group adjuntos
     * @group alto
     *
     * @que-ocurre-hoy Cancelar un albarán temporal con un pedido adjunto termina en un error de la base y no cancela.
     * @que-deberia-ocurrir Que borre el temporal y devuelva el pedido a «Guardado».
     * @por-que-ocurre Lee el pedido por la clave `idPedCli`, y el adjunto se guarda con `id` y `NumAdjunto`.
     * @como-deberia-funcionar Leer el pedido por su `id`.
     */
    public function test_cancelarAlbaran_conUnPedidoAdjuntoLoDevuelveAGuardado(): void
    {
        $idPedido = $this->siembra->pedidoVentaCliente($this->idArticulo, 1.0, '2026-11-30', ['estado' => 'Facturado']);
        $adjunto = ['id' => (string) $idPedido, 'NumAdjunto' => (string) ($idPedido + 1), 'fecha' => '2026-11-30', 'total' => '1.82', 'estado' => 'Activo', 'nfila' => '1'];
        $idTemp = $this->siembra->albaranTemporal([['idArticulo' => $this->idArticulo, 'nunidades' => 1]], [$adjunto]);

        $error = null;
        try {
            \cancelarAlbaran($idTemp, $this->db);
        } catch (\mysqli_sql_exception $e) {
            $error = $e->getMessage();
        }

        self::assertNull($error, 'Sin error de la base');
        self::assertSame('0', $this->db->query("SELECT COUNT(*) FROM albcliltemporales WHERE id=$idTemp")->fetch_row()[0], 'El temporal, borrado');
        self::assertSame('Guardado', $this->db->query("SELECT estado FROM pedclit WHERE id=$idPedido")->fetch_row()[0], 'El pedido, otra vez Guardado');
    }

    public function test_cancelarFactura_conIdTemporalCeroAvisaQueSoloSeCancelaLoTemporal(): void
    {
        $respuesta = \cancelarFactura(0, $this->db);

        self::assertSame('Info!', $respuesta['tipo']);
    }

    public function test_cancelarFactura_conTemporalRealLoElimina(): void
    {
        $idTemp = $this->siembra->facturaTemporal([['idArticulo' => $this->idArticulo, 'nunidades' => 1]]);

        $respuesta = \cancelarFactura($idTemp, $this->db);

        self::assertSame([], $respuesta);
        $fila = $this->db->query("SELECT COUNT(*) c FROM faccliltemporales WHERE id=$idTemp")->fetch_assoc();
        self::assertSame('0', $fila['c']);
    }

    public function test_cancelarPedido_conIdTemporalCeroAvisaQueSoloSeCancelaLoTemporal(): void
    {
        $respuesta = \cancelarPedido(0, $this->db);

        self::assertSame('Info!', $respuesta['tipo']);
    }

    public function test_cancelarPedido_conTemporalRealLoElimina(): void
    {
        $idTemp = $this->siembra->pedidoTemporal([['idArticulo' => $this->idArticulo, 'nunidades' => 1]]);

        $respuesta = \cancelarPedido($idTemp, $this->db);

        self::assertSame([], $respuesta);
        $fila = $this->db->query("SELECT COUNT(*) c FROM pedcliltemporales WHERE id=$idTemp")->fetch_assoc();
        self::assertSame('0', $fila['c']);
    }
}
