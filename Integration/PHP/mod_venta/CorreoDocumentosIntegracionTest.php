<?php

/**
 * Enviar por correo al cliente su pedido, su albarán o su factura: la ventana, con el correo de la ficha del cliente y
 * los textos predefinidos; y el permiso de enviar. El sobre de los listados, en CorreoListadosIntegracionTest.
 *
 * Las órdenes se despachan en el proceso, con un permiso de pega; el envío real no se ejecuta: las pruebas no mandan
 * correos.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CargaAislada;
use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\DespachoTareas;
use TPVFox\Test\Siembra\Siembra;

final class CorreoDocumentosIntegracionTest extends CasoIntegracion
{
    private const RUTA_TAREAS = RUTA_TPVFOX . '/modulos/mod_venta/tareas.php';

    private Siembra $siembra;

    private int $idUsuario;

    private int $idAlbaran;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siembra = new Siembra($this->db);
        $this->idUsuario = $this->siembra->usuarioPorDefecto();
        $_SESSION['usuarioTpv'] = ['id' => $this->idUsuario];
        $_SESSION['tiendaTpv'] = ['idTienda' => $this->siembra->tiendaPorDefecto(), 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'nif' => 'B00000000', 'direccion' => 'Calle de pruebas 1', 'telefono' => '986000000'];
        $idArticulo = $this->siembra->articulo('Articulo de correo');
        $this->idAlbaran = $this->siembra->ventaAlbaranCliente($idArticulo, 1.0, '2026-11-30');
    }

    /** El correo en la ficha del cliente del albarán del caso. */
    private function conCorreoEnLaFicha(): void
    {
        $this->db->query("UPDATE clientes SET email = 'cliente@example.com' WHERE idClientes = (SELECT idCliente FROM albclit WHERE id = {$this->idAlbaran})");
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
     * @codigo-afectado modulos/mod_venta/parametros.xml
     *
     * @group defecto
     * @group albaran
     * @group correo
     * @group medio
     *
     * @que-ocurre-hoy Un documento de cliente no se puede enviar por correo.
     * @que-deberia-ocurrir La ventana de envío con el correo de la ficha del cliente, fijo, y el asunto y el texto
     *   predefinidos del documento, con su número.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Como el envío de pedidos de compras, con el destinatario tomado de la ficha.
     */
    public function test_laVentanaLlevaElCorreoDelClienteYLosTextosPredefinidos(): void
    {
        $this->conCorreoEnLaFicha();
        $respuesta = $this->despachar(['pulsado' => 'obtenerFormularioEmail', 'id' => (string) $this->idAlbaran, 'dedonde' => 'albaran', 'destinatario' => 'otro@example.com'], true);

        $html = (string) ($respuesta['html'] ?? '');
        self::assertStringContainsString('value ="cliente@example.com" readonly', $html, 'El correo de la ficha, fijo');
        self::assertStringNotContainsString('otro@example.com', $html, 'No el que llega del navegador');
        self::assertStringContainsString('Albarán ' . $this->numeroDeAlbaran(), $html, 'El asunto, con el número');
        self::assertStringContainsString('Le adjuntamos el albarán de su entrega.', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     *
     * @group defecto
     * @group correo
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy No hay orden.
     * @que-deberia-ocurrir Sin el permiso de enviar por correo, la ventana y el envío se rechazan.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Consultar el permiso EnviarEmail del listado del documento.
     */
    public function test_sinPermisoNoSeAbreNiSeEnvia(): void
    {
        $ventana = $this->despachar(['pulsado' => 'obtenerFormularioEmail', 'id' => (string) $this->idAlbaran, 'dedonde' => 'albaran'], false);
        $envio = $this->despachar(['pulsado' => 'enviarEmail', 'id' => (string) $this->idAlbaran, 'dedonde' => 'albaran', 'asunto' => 'A', 'message' => 'B'], false);

        self::assertStringContainsString('No tiene permiso para enviar documentos por correo.', (string) ($ventana['error'] ?? ''));
        self::assertStringContainsString('No tiene permiso para enviar documentos por correo.', (string) ($envio['error'] ?? ''));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group defecto
     * @group correo
     * @group medio
     *
     * @que-ocurre-hoy No existe la función.
     * @que-deberia-ocurrir El destinatario de un documento es el correo de la ficha de su cliente; sin correo, ninguno.
     * @por-que-ocurre No existe la función.
     * @como-deberia-funcionar Leer el cliente del documento y su correo.
     */
    public function test_elDestinatarioEsElCorreoDeLaFichaDelCliente(): void
    {
        $this->conCorreoEnLaFicha();
        CargaAislada::requerir(RUTA_TPVFOX . '/modulos/mod_venta/funciones.php');
        $this->incluirTPVFox('/clases/cliente.php');
        $this->incluirTPVFox('/modulos/mod_venta/clases/pedidosVentas.php');
        $this->incluirTPVFox('/modulos/mod_venta/clases/albaranesVentas.php');
        $this->incluirTPVFox('/modulos/mod_venta/clases/facturasVentas.php');
        self::assertTrue(function_exists('correoClienteDocumento'), 'La función existe');

        $conCorreo = \correoClienteDocumento('albaran', $this->idAlbaran, $this->db);
        $this->db->query("UPDATE clientes SET email = '' WHERE idClientes = (SELECT idCliente FROM albclit WHERE id = {$this->idAlbaran})");
        $sinCorreo = \correoClienteDocumento('albaran', $this->idAlbaran, $this->db);

        self::assertSame('cliente@example.com', $conCorreo);
        self::assertSame('', $sinCorreo);
    }

    private function numeroDeAlbaran(): int
    {
        return (int) $this->db->query('SELECT Numalbcli FROM albclit WHERE id = ' . $this->idAlbaran)->fetch_row()[0];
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
