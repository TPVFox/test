<?php

/**
 * El albaran de cliente por la impresora de tickets, como ticket o como hoja de entrega: la ventana que elige el
 * modelo, la orden que lo imprime y los botones del listado y del albaran.
 *
 * Las ordenes se despachan en el proceso, con un permiso de pega; la impresora es un fichero de la carpeta del caso,
 * puesto en la configuracion del TPV del usuario de pruebas. Las pantallas se ejecutan en un PHP aparte, con los
 * permisos de ventas a 1 salvo los que se quitan, en una transaccion que no se confirma.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\DespachoTareas;
use TPVFox\Test\Siembra\Siembra;

final class AlbaranTicketIntegracionTest extends CasoIntegracion
{
    private const RUTA_TAREAS = RUTA_TPVFOX . '/modulos/mod_venta/tareas.php';

    private Siembra $siembra;

    private int $idUsuario;

    private int $idAlbaran;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siembra = new Siembra($this->db);
        $this->idUsuario = $this->siembra->usuarioPorDefecto();
        $_SESSION['usuarioTpv'] = ['id' => $this->idUsuario];
        $_SESSION['tiendaTpv'] = ['idTienda' => $this->siembra->tiendaPorDefecto(), 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'nif' => 'B00000000', 'direccion' => 'Calle de pruebas 1', 'telefono' => '986000000'];
        $idArticulo = $this->siembra->articulo('Solomillo de cerdo de ticket');
        $this->idAlbaran = $this->siembra->ventaAlbaranCliente($idArticulo, 2.0, '2026-11-30');
        $this->carpeta = sys_get_temp_dir() . '/albaran-ticket-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->carpeta, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->carpeta . '/*') ?: [] as $fichero) {
            unlink($fichero);
        }
        rmdir($this->carpeta);
        unset($_SESSION['usuarioTpv'], $_SESSION['tiendaTpv']);
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group defecto
     * @group albaran
     * @group impreso
     * @group medio
     *
     * @que-ocurre-hoy El albaran solo sale en PDF.
     * @que-deberia-ocurrir Una ventana con los dos modelos, y el albaran como ticket en la impresora del TPV del
     *   usuario: la tienda, «ALBARAN» y su numero, el cliente, sus lineas con precio e importe y el total.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Componer el albaran con la forma del ticket y mandarlo a la impresora de tickets.
     */
    public function test_elAlbaranSaleComoTicketEnLaImpresoraDelTpv(): void
    {
        $this->impresoraDelTpv(true);

        $ventana = $this->despachar(['pulsado' => 'abrirImprimirTicket', 'id' => (string) $this->idAlbaran], true);
        $respuesta = $this->despachar(['pulsado' => 'imprimirTicketAlbaran', 'id' => (string) $this->idAlbaran, 'modelo' => 'ticket'], true);

        self::assertStringContainsString("imprimirTicketAlbaran(" . $this->idAlbaran . ", 'ticket')", (string) ($ventana['html'] ?? ''));
        self::assertStringContainsString("imprimirTicketAlbaran(" . $this->idAlbaran . ", 'entrega')", (string) ($ventana['html'] ?? ''));
        self::assertArrayNotHasKey('error', $respuesta);
        $impreso = (string) file_get_contents($this->carpeta . '/impresora');
        foreach (['Tienda de pruebas', 'ALBARAN', 'Numero:' . $this->numeroDeAlbaran(), 'Solomillo de cerdo de ticket', 'Total:'] as $esperado) {
            self::assertStringContainsString($esperado, $impreso);
        }
        self::assertStringNotContainsString('Forma pago', $impreso, 'Sin la forma de pago del ticket de caja');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group defecto
     * @group albaran
     * @group impreso
     * @group medio
     *
     * @que-ocurre-hoy No hay hoja de entrega.
     * @que-deberia-ocurrir La hoja de entrega lleva los productos y sus cantidades, sin precios ni total.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar El mismo albaran, sin las columnas de precio, el desglose ni el total.
     */
    public function test_laHojaDeEntregaNoLlevaPrecios(): void
    {
        $this->impresoraDelTpv(true);

        $respuesta = $this->despachar(['pulsado' => 'imprimirTicketAlbaran', 'id' => (string) $this->idAlbaran, 'modelo' => 'entrega'], true);

        self::assertArrayNotHasKey('error', $respuesta);
        $impreso = (string) file_get_contents($this->carpeta . '/impresora');
        self::assertStringContainsString('ENTREGA', $impreso);
        self::assertStringContainsString('Solomillo de cerdo de ticket', $impreso);
        self::assertStringNotContainsString('Total:', $impreso);
        self::assertStringNotContainsString(' X ', $impreso, 'Sin precio por unidad');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     *
     * @group defecto
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy No hay orden.
     * @que-deberia-ocurrir Sin el permiso de imprimir ticket, se rechaza; sin impresora, se avisa. En los dos, nada se
     *   imprime.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Consultar el permiso y comprobar la impresora antes de imprimir.
     */
    public function test_sinPermisoOSinImpresoraNoSeImprime(): void
    {
        $this->impresoraDelTpv(true);
        $sinPermiso = $this->despachar(['pulsado' => 'imprimirTicketAlbaran', 'id' => (string) $this->idAlbaran, 'modelo' => 'ticket'], false);
        $impresoSinPermiso = (string) file_get_contents($this->carpeta . '/impresora');

        $this->impresoraDelTpv(false);
        $sinImpresora = $this->despachar(['pulsado' => 'imprimirTicketAlbaran', 'id' => (string) $this->idAlbaran, 'modelo' => 'ticket'], true);

        self::assertStringContainsString('No tiene permiso para imprimir el albarán por ticket.', (string) ($sinPermiso['error'] ?? ''));
        self::assertSame('', $impresoSinPermiso);
        self::assertStringContainsString('No se encuentra la impresora de tickets.', (string) ($sinImpresora['error'] ?? ''));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/albaranesListado.php
     * @codigo-afectado modulos/mod_venta/albaran.php
     * @codigo-afectado modulos/mod_venta/acces.xml
     *
     * @group defecto
     * @group permisos
     * @group bajo
     *
     * @que-ocurre-hoy No hay boton.
     * @que-deberia-ocurrir «Imprimir ticket» en las opciones generales del listado y en el albaran guardado, solo con
     *   su permiso.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Pintarlo si el permiso lo da, como «Ver».
     */
    public function test_elBotonSaleSoloConSuPermiso(): void
    {
        [$listado] = $this->pantalla('albaranesListado.php', []);
        [$listadoSin] = $this->pantalla('albaranesListado.php', ['ImprimirTicket']);
        [$albaran, $id] = $this->pantalla('albaran.php', []);
        [$albaranSin] = $this->pantalla('albaran.php', ['ImprimirTicket']);

        self::assertStringContainsString("metodoClick('imprimirTicket','albaran')", $listado);
        self::assertStringNotContainsString("metodoClick('imprimirTicket','albaran')", $listadoSin);
        self::assertStringContainsString('abrirImprimirTicket(' . $id . ')', $albaran);
        self::assertStringNotContainsString('abrirImprimirTicket(', $albaranSin);
    }

    private function numeroDeAlbaran(): int
    {
        return (int) $this->db->query('SELECT Numalbcli FROM albclit WHERE id = ' . $this->idAlbaran)->fetch_row()[0];
    }

    /** La impresora de la configuracion del TPV del usuario: un fichero de la carpeta del caso, vacio, o uno que no existe. */
    private function impresoraDelTpv(bool $existe): void
    {
        $ruta = $this->carpeta . ($existe ? '/impresora' : '/no-existe');
        if ($existe) {
            file_put_contents($ruta, '');
        }
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = {$this->idUsuario} AND nombre_modulo = 'mod_tpv'");
        $configuracion = json_encode(['impresora_ticket' => $ruta, 'corte_tickets' => 'No'], JSON_UNESCAPED_SLASHES);
        $sentencia = $this->db->prepare("INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (?, 'mod_tpv', ?, NOW())");
        $sentencia->bind_param('is', $this->idUsuario, $configuracion);
        $sentencia->execute();
    }

    /** @param array<string, string> $post */
    private function despachar(array $post, bool $conPermiso): mixed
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
     * Una pantalla de ventas en un PHP aparte, con la sesion del usuario de pruebas y los permisos de ventas a 1 salvo
     * los que se quitan, en una transaccion que no se confirma. El albaran lo graba alli, guardado, con los datos del
     * del caso: el de la transaccion del caso no se ve desde otro proceso.
     *
     * @param list<string> $sinPermiso
     * @return array{0: string, 1: int} La pagina y el albaran que enseña.
     */
    private function pantalla(string $fichero, array $sinPermiso): array
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => $_SESSION['tiendaTpv'] + ['ano' => date('Y')],
        ];
        $albaran = $this->db->query('SELECT Fecha, idTienda, idUsuario, idCliente, total FROM albclit WHERE id = ' . $this->idAlbaran)->fetch_assoc();
        $quitar = $sinPermiso === [] ? 'FALSE' : 'accion IN (' . implode(', ', array_map(static fn (string $a): string => "'{$a}'", $sinPermiso)) . ')';
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_venta/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_venta', true) . ');'
            . ' require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $BDTpv->begin_transaction();'
            . ' $f = ' . var_export($albaran, true) . ';'
            . ' $BDTpv->query("INSERT INTO albclit (Numtemp_albcli, Fecha, idTienda, idUsuario, idCliente, estado, total) VALUES (0, \'" . $f["Fecha"] . "\', " . (int) $f["idTienda"] . ", " . (int) $f["idUsuario"] . ", " . (int) $f["idCliente"] . ", \'Guardado\', " . (float) $f["total"] . ")");'
            . ' $idAlbaran = $BDTpv->insert_id; $BDTpv->query("UPDATE albclit SET Numalbcli = id WHERE id = " . $idAlbaran);'
            . ' register_shutdown_function(function () use ($idAlbaran) { echo "\n@@ID@@" . $idAlbaran; });'
            . ' new ClasePermisos($Usuario, $BDTpv);'
            // La accion nueva, como la deja «Reorganizar permisos» al instalar: las de una vista que ya existe no se crean solas
            . ' $BDTpv->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) SELECT ' . $this->idUsuario . ', \'mod_venta\', \'albaranesListado.php\', \'ImprimirTicket\', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM permisos WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_venta\' AND accion = \'ImprimirTicket\')");'
            . ' $BDTpv->query("UPDATE permisos SET permiso = IF(' . $quitar . ', 0, 1) WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_venta\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $_GET = ' . var_export($fichero === 'albaran.php' ? ['id' => 'ALBARAN'] : [], true) . ';'
            . ' if (isset($_GET["id"])) { $_GET["id"] = (string) $idAlbaran; } $_POST = array();'
            . ' include ' . var_export($fichero, true) . ';';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);
        [$pagina, $id] = array_pad(explode('@@ID@@', implode("\n", $salida), 2), 2, '0');

        return [$pagina, (int) $id];
    }
}
