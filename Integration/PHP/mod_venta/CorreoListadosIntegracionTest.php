<?php

/**
 * El sobre de enviar por correo en los listados de pedidos, albaranes y facturas de cliente: en la fila de cada
 * documento cuyo cliente tiene correo, solo con el permiso.
 *
 * Los listados se ejecutan en un PHP aparte, con los permisos de ventas a 1 salvo los que se quitan y la acción nueva
 * como la deja «Reorganizar permisos», en una transacción que no se confirma. El caso no escribe nada en la suya: el
 * proceso aparte cambia los correos de los clientes y se bloquearía con una fila sin confirmar. Los documentos de los
 * listados los siembra el proceso aparte, en su transacción: la base de pruebas solo trae el esquema.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class CorreoListadosIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private array $tienda;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->tienda = ['idTienda' => $siembra->tiendaPorDefecto(), 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'nif' => 'B00000000', 'direccion' => 'Calle de pruebas 1', 'telefono' => '986000000', 'ano' => date('Y')];
    }

    /**
     * @estado verde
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
            'tiendaTpv' => $this->tienda,
        ];
        $vista = $fichero;
        $quitar = $sinPermiso === [] ? 'FALSE' : 'accion IN (' . implode(', ', array_map(static fn (string $a): string => "'{$a}'", $sinPermiso)) . ')';
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_venta/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_venta', true) . ');'
            . ' require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $BDTpv->begin_transaction();'
            // Un pedido, un albarán y una factura propios: la base de pruebas solo trae el esquema
            . ' require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' $siembra = new \\TPVFox\\Test\\Siembra\\Siembra($BDTpv); $idArticulo = $siembra->articulo("Articulo del sobre");'
            . ' $siembra->pedidoVentaCliente($idArticulo, 1.0, date("Y-m-d"));'
            . ' $siembra->facturarAlbaranCliente($siembra->ventaAlbaranCliente($idArticulo, 1.0, date("Y-m-d")));'
            . ' $siembra->ventaAlbaranCliente($idArticulo, 1.0, date("Y-m-d"));'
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
