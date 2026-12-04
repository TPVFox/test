<?php

/**
 * En «ver», las cajas del cliente del pedido, el albarán y la factura no lanzan la búsqueda con Enter: con ella se volvía
 * a poder añadir productos y grabar un temporal del documento que solo se miraba. Al editar, sí la lanzan.
 *
 * Cada pantalla se pinta en un PHP aparte, que siembra su documento —del cliente por defecto, porque la ficha del
 * cliente se lee por otra conexión— en su propia transacción, sin confirmarla.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class ClienteEnVerIntegracionTest extends CasoIntegracion
{
    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/pedido.php
     * @codigo-afectado modulos/mod_venta/albaran.php
     * @codigo-afectado modulos/mod_venta/factura.php
     *
     * @group defecto
     * @group robustez
     * @group medio
     *
     * @que-ocurre-hoy En «ver», Enter en las cajas del cliente lanza su búsqueda y vuelve a permitir añadir productos.
     * @que-deberia-ocurrir En «ver», las cajas del cliente no llevan eventos de teclado; al editar, sí.
     * @por-que-ocurre La caja se pinta de solo lectura, pero con su `onkeydown`.
     * @como-deberia-funcionar Pintar el evento solo cuando no se está viendo.
     */
    public function test_enVerLasCajasDelClienteNoLanzanLaBusqueda(): void
    {
        foreach (['pedido.php', 'albaran.php', 'factura.php'] as $fichero) {
            $ver = $this->pintar($fichero, 'ver');
            $editar = $this->pintar($fichero, 'editar');
            foreach (['id_cliente', 'Cliente'] as $caja) {
                preg_match('/<input[^>]*id="' . $caja . '"[^>]*>/s', $ver, $enVer);
                preg_match('/<input[^>]*id="' . $caja . '"[^>]*>/s', $editar, $alEditar);
                self::assertStringNotContainsString('controlEventos', $enVer[0] ?? 'sin caja', "{$fichero}, {$caja}, en «ver»");
                self::assertStringContainsString('controlEventos', $alEditar[0] ?? '', "{$fichero}, {$caja}, al editar");
            }
        }
    }

    private function pintar(string $fichero, string $accion): string
    {
        $siembra = new Siembra($this->db);
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $siembra->usuarioPorDefecto(), 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $siembra->tiendaPorDefecto(), 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $siembraDelDocumento = [
            'pedido.php' => '$s->pedidoVentaCliente($a, 1.0, "2026-02-03")',
            'albaran.php' => '$s->ventaAlbaranCliente($a, 1.0, "2026-02-03")',
            'factura.php' => '$s->facturarAlbaranCliente($s->ventaAlbaranCliente($a, 1.0, "2026-02-03"))',
        ][$fichero];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_venta/' . $fichero . '";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_venta', true) . ');'
            . ' require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $BDTpv->begin_transaction();'
            . ' require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' $s = new \\TPVFox\\Test\\Siembra\\Siembra($BDTpv); $a = $s->articulo("Articulo del cliente en ver");'
            . ' $id = ' . $siembraDelDocumento . ';'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE modulo = \'mod_venta\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $_GET = array("id" => (string) $id, "accion" => "' . $accion . '"); $_POST = array();'
            . ' include "' . $fichero . '";';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);

        return implode("\n", $salida);
    }
}
