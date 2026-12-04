<?php

/**
 * Las flechas globales de la factura de cliente: con un hueco entre dos facturas, la siguiente lleva a la que existe.
 *
 * La pantalla se pinta en un PHP aparte, que siembra sus facturas —del cliente por defecto, porque la ficha del cliente
 * se lee por otra conexión, y con el número igual al identificador, como las guarda el programa— en su propia
 * transacción, sin confirmarla.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class FacturaVentaFlechasIntegracionTest extends CasoIntegracion
{
    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/factura.php:473-482
     *
     * @group defecto
     * @group factura
     * @group bajo
     *
     * @que-ocurre-hoy La flecha global siguiente enlaza con el identificador más uno, exista o no.
     * @que-deberia-ocurrir Que lleve a la factura siguiente que existe.
     * @por-que-ocurre Suma uno al identificador en lugar de buscarla.
     * @como-deberia-funcionar Buscarla como las flechas del cliente.
     */
    public function test_conUnHuecoLaFlechaGlobalLlevaALaSiguienteQueExiste(): void
    {
        [$pagina, $siguiente, $hueco] = $this->pintar();

        self::assertStringContainsString('factura.php?id=' . $siguiente . '&accion=ver" title="Factura Siguiente"', $pagina);
        self::assertStringNotContainsString('factura.php?id=' . $hueco . '&accion=ver" title="Factura Siguiente"', $pagina);
    }

    /** @return array{0: string, 1: string, 2: string} La página, la factura siguiente y el identificador que falta. */
    private function pintar(): array
    {
        $siembra = new Siembra($this->db);
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $siembra->usuarioPorDefecto(), 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $siembra->tiendaPorDefecto(), 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_venta/factura.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_venta', true) . ');'
            . ' require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $BDTpv->begin_transaction();'
            . ' require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' $s = new \\TPVFox\\Test\\Siembra\\Siembra($BDTpv); $a = $s->articulo("Articulo de las flechas de factura");'
            . ' $primera = $s->facturarAlbaranCliente($s->ventaAlbaranCliente($a, 1.0, "2026-02-03"));'
            . ' $BDTpv->query("UPDATE facclit SET Numfaccli = id WHERE id = " . $primera);'
            // Un hueco: un alta que no queda, como una factura borrada
            . ' $BDTpv->query("INSERT INTO facclit (Numfaccli, Fecha, idTienda, idUsuario, idCliente, estado, total) SELECT 0, Fecha, idTienda, idUsuario, idCliente, estado, total FROM facclit WHERE id = " . $primera);'
            . ' $hueco = $BDTpv->insert_id; $BDTpv->query("DELETE FROM facclit WHERE id = " . $hueco);'
            . ' $segunda = $s->facturarAlbaranCliente($s->ventaAlbaranCliente($a, 1.0, "2026-02-04"));'
            . ' $BDTpv->query("UPDATE facclit SET Numfaccli = id WHERE id = " . $segunda);'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE modulo = \'mod_venta\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' register_shutdown_function(function () use (&$segunda, &$hueco) { echo "\n@@ID@@" . $segunda . "@@" . $hueco; });'
            . ' $_GET = array("id" => (string) $primera, "accion" => "ver"); $_POST = array();'
            . ' include "factura.php";';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);
        [$pagina, $ids] = array_pad(explode('@@ID@@', implode("\n", $salida), 2), 2, '0@@0');
        [$siguiente, $hueco] = array_pad(explode('@@', trim($ids)), 2, '0');

        return [$pagina, $siguiente, $hueco];
    }
}
