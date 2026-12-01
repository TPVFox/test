<?php

/**
 * Enviar por correo al cliente su pedido, su albarán o su factura: la ventana, con el correo de la ficha del cliente y
 * los textos predefinidos; el permiso de enviar; y el sobre de los tres listados.
 *
 * Las órdenes se despachan en el proceso, con un permiso de pega; el envío real no se ejecuta: las pruebas no mandan
 * correos. Los listados se ejecutan en un PHP aparte, con los permisos de ventas a 1 salvo los que se quitan, en una
 * transacción que no se confirma.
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
        $this->db->query("UPDATE clientes SET email = 'cliente@example.com' WHERE idClientes = (SELECT idCliente FROM albclit WHERE id = {$this->idAlbaran})");
    }

    protected function tearDown(): void
    {
        unset($_SESSION['usuarioTpv'], $_SESSION['tiendaTpv']);
        parent::tearDown();
    }

    /**
     * @estado rojo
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
        $respuesta = $this->despachar(['pulsado' => 'obtenerFormularioEmail', 'id' => (string) $this->idAlbaran, 'dedonde' => 'albaran', 'destinatario' => 'otro@example.com'], true);

        $html = (string) ($respuesta['html'] ?? '');
        self::assertStringContainsString('value ="cliente@example.com" readonly', $html, 'El correo de la ficha, fijo');
        self::assertStringNotContainsString('otro@example.com', $html, 'No el que llega del navegador');
        self::assertStringContainsString('Albarán ' . $this->numeroDeAlbaran(), $html, 'El asunto, con el número');
        self::assertStringContainsString('Le adjuntamos el albarán de su entrega.', $html);
    }

    /**
     * @estado rojo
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

        self::assertSame('No tiene permiso para enviar documentos por correo.', $ventana['error'] ?? null);
        self::assertSame('No tiene permiso para enviar documentos por correo.', $envio['error'] ?? null);
    }

    /**
     * @estado rojo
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
        CargaAislada::requerir(RUTA_TPVFOX . '/modulos/mod_venta/funciones.php');
        self::assertTrue(function_exists('correoClienteDocumento'), 'La función existe');

        $conCorreo = \correoClienteDocumento('albaran', $this->idAlbaran, $this->db);
        $this->db->query("UPDATE clientes SET email = '' WHERE idClientes = (SELECT idCliente FROM albclit WHERE id = {$this->idAlbaran})");
        $sinCorreo = \correoClienteDocumento('albaran', $this->idAlbaran, $this->db);

        self::assertSame('cliente@example.com', $conCorreo);
        self::assertSame('', $sinCorreo);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_venta/pedidosListado.php
     * @codigo-afectado modulos/mod_venta/albaranesListado.php
     * @codigo-afectado modulos/mod_venta/facturasListado.php
     * @codigo-afectado modulos/mod_venta/acces.xml
     *
     * @group defecto
     * @group correo
     * @group permisos
     * @group bajo
     *
     * @que-ocurre-hoy Los listados de venta no ofrecen enviar por correo.
     * @que-deberia-ocurrir El sobre en la fila de cada documento cuyo cliente tiene correo, solo con el permiso.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Como en el listado de pedidos de proveedor.
     */
    public function test_losListadosOfrecenElSobreConCorreoYPermiso(): void
    {
        foreach (['pedidosListado.php' => 'pedido', 'albaranesListado.php' => 'albaran', 'facturasListado.php' => 'factura'] as $listado => $dedonde) {
            $con = $this->listado($listado, true, []);
            $sinPermiso = $this->listado($listado, true, ['EnviarEmail']);
            $sinCorreo = $this->listado($listado, false, []);

            self::assertStringContainsString('formularioEnvioEmail(', $con, "$listado, con correo y permiso");
            self::assertStringContainsString('"' . $dedonde . '"', $con);
            self::assertStringNotContainsString('formularioEnvioEmail(', $sinPermiso, "$listado, sin permiso");
            self::assertStringNotContainsString('formularioEnvioEmail(', $sinCorreo, "$listado, sin correo");
        }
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

    /**
     * Un listado de ventas en un PHP aparte, con los clientes con correo o sin él y los permisos de ventas a 1 salvo los
     * que se quitan; la acción nueva, como la deja «Reorganizar permisos».
     *
     * @param list<string> $sinPermiso
     */
    private function listado(string $fichero, bool $conCorreo, array $sinPermiso): string
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => $_SESSION['tiendaTpv'] + ['ano' => date('Y')],
        ];
        $vista = $fichero;
        $quitar = $sinPermiso === [] ? 'FALSE' : 'accion IN (' . implode(', ', array_map(static fn (string $a): string => "'{$a}'", $sinPermiso)) . ')';
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_venta/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_venta', true) . ');'
            . ' require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $BDTpv->begin_transaction();'
            . ' $BDTpv->query("UPDATE clientes SET email = ' . ($conCorreo ? '\'cliente@example.com\'' : '\'\'') . '");'
            . ' new ClasePermisos($Usuario, $BDTpv);'
            . ' $BDTpv->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) SELECT ' . $this->idUsuario . ', \'mod_venta\', \'' . $vista . '\', \'EnviarEmail\', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM permisos WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_venta\' AND vista = \'' . $vista . '\' AND accion = \'EnviarEmail\')");'
            . ' $BDTpv->query("UPDATE permisos SET permiso = IF(' . $quitar . ', 0, 1) WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_venta\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $_GET = array(); $_POST = array();'
            . ' include ' . var_export($fichero, true) . ';';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);

        return implode("\n", $salida);
    }
}
