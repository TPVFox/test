<?php

/**
 * Las flechas de avanzar y retroceder del albarán de cliente: la búsqueda del anterior y el siguiente, por el número y
 * con el identificador del hallado, y las flechas de la pantalla, solo en «ver».
 *
 * La pantalla se pinta en un PHP aparte, que siembra sus dos albaranes en su propia transacción, sin confirmarla.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class AlbaranVentaFlechasIntegracionTest extends CasoIntegracion
{
    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_venta/clases/albaranesVentas.php
     *
     * @group mejora
     * @group albaran
     * @group bajo
     *
     * @que-ocurre-hoy El albarán no tiene cómo buscar el anterior y el siguiente.
     * @que-deberia-ocurrir Se buscan por el número, de todos o de un cliente, y se devuelve el identificador del
     *   hallado; sin ninguno, 0.
     * @por-que-ocurre No existe la búsqueda.
     * @como-deberia-funcionar Como la de la factura, devolviendo el identificador.
     */
    public function test_laNavegacionEntreAlbaranes(): void
    {
        $this->incluirTPVFox('/modulos/mod_venta/clases/albaranesVentas.php');
        $albaranes = new \AlbaranesVentas($this->db);
        $siembra = new Siembra($this->db);
        $cliente = $siembra->cliente('Cliente de las flechas');
        $otro = $siembra->cliente('Otro cliente de las flechas');
        $ids = [];
        foreach ([[90001, $cliente], [90002, $otro], [90003, $cliente]] as [$numero, $idCliente]) {
            $this->db->query("INSERT INTO albclit (Numalbcli, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES ({$numero}, '2026-02-03', {$siembra->tiendaPorDefecto()}, {$siembra->usuarioPorDefecto()}, {$idCliente}, 'Guardado', 'Efectivo', 0, 1)");
            $ids[$numero] = (string) $this->db->insert_id;
        }

        self::assertSame([$ids[90003], $ids[90001]], [(string) $albaranes->getAlbaranAnteriorSiguiente(90001, $cliente, 'siguiente'), (string) $albaranes->getAlbaranAnteriorSiguiente(90003, $cliente, 'anterior')]);
        self::assertSame([$ids[90002], $ids[90002]], [(string) $albaranes->getAlbaranAnteriorSiguiente(90001, 0, 'siguiente'), (string) $albaranes->getAlbaranAnteriorSiguiente(90003, 0, 'anterior')]);
        self::assertSame(0, $albaranes->getAlbaranAnteriorSiguiente(90003, $cliente, 'siguiente'));
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_venta/albaran.php
     *
     * @group mejora
     * @group albaran
     * @group bajo
     *
     * @que-ocurre-hoy El albarán no tiene flechas.
     * @que-deberia-ocurrir En «ver», las flechas al siguiente de todos y del cliente; al editar, ninguna.
     * @por-que-ocurre Solo la factura las tiene.
     * @como-deberia-funcionar Como las de la factura.
     */
    public function test_enVerLasFlechasYAlEditarNinguna(): void
    {
        [$ver, $siguiente] = $this->pintar('');
        [$editar] = $this->pintar('editar');

        self::assertStringContainsString('albaran.php?id=' . $siguiente . '&accion=ver" title="Albarán Siguiente"', $ver);
        self::assertStringContainsString('albaran.php?id=' . $siguiente . '&accion=ver" title="Albarán Siguiente de este cliente"', $ver);
        self::assertStringNotContainsString('title="Albarán Siguiente', $editar);
    }

    /** @return array{0: string, 1: string} La página y el identificador del albarán siguiente. */
    private function pintar(string $accion): array
    {
        $siembra = new Siembra($this->db);
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $siembra->usuarioPorDefecto(), 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $siembra->tiendaPorDefecto(), 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_venta/albaran.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_venta', true) . ');'
            . ' require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $BDTpv->begin_transaction();'
            . ' require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' $s = new \\TPVFox\\Test\\Siembra\\Siembra($BDTpv); $a = $s->articulo("Articulo de las flechas"); $c = $s->cliente("Cliente de las flechas");'
            . ' $primero = $s->ventaAlbaranCliente($a, 1.0, "2026-02-03", ["idCliente" => $c]);'
            . ' $segundo = $s->ventaAlbaranCliente($a, 1.0, "2026-02-04", ["idCliente" => $c]);'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE modulo = \'mod_venta\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' register_shutdown_function(function () use (&$segundo) { echo "\n@@ID@@" . $segundo; });'
            . ' $_GET = array("id" => (string) $primero' . ($accion === '' ? '' : ', "accion" => "' . $accion . '"') . '); $_POST = array();'
            . ' include "albaran.php";';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);
        [$pagina, $id] = array_pad(explode('@@ID@@', implode("\n", $salida), 2), 2, '0');

        return [$pagina, trim($id)];
    }
}
