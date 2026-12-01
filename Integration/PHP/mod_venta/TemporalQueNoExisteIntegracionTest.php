<?php

/**
 * El pedido y el albarán de venta abiertos con un temporal que ya no existe (`?tActual=`): al volver o recargar tras
 * cancelarlo, o si otro lo borró. Deben avisar y pintar la página entera, no terminar en un error de la base.
 *
 * Cada pantalla se pinta en un PHP aparte, con la sesión del usuario de pruebas y sin escribir nada.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class TemporalQueNoExisteIntegracionTest extends CasoIntegracion
{
    private const NO_EXISTE = 987654321;

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/pedido.php:91-144
     * @codigo-afectado modulos/mod_venta/albaran.php
     *
     * @group defecto
     * @group borrador
     * @group medio
     *
     * @que-ocurre-hoy Con un temporal que ya no existe, la pantalla termina en un error de la base y no se pinta.
     * @que-deberia-ocurrir El aviso «El temporal N ya no existe.» con el enlace al listado, en la página entera.
     * @por-que-ocurre Sin datos del temporal, la consulta del usuario que lo creó sale vacía.
     * @como-deberia-funcionar Comprobar que el temporal existe antes de usar sus datos.
     */
    public function test_conUnTemporalQueNoExisteAvisa(): void
    {
        foreach (['pedido.php' => 'pedidosListado.php', 'albaran.php' => 'albaranesListado.php'] as $fichero => $listado) {
            $pagina = $this->pintar($fichero);

            self::assertStringContainsString('El temporal ' . self::NO_EXISTE . ' ya no existe.', $pagina, $fichero);
            self::assertStringContainsString('href="' . $listado . '"', $pagina, $fichero);
            self::assertStringContainsString('</html>', $pagina, $fichero . ', la página entera');
        }
    }

    private function pintar(string $fichero): string
    {
        $siembra = new Siembra($this->db);
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $siembra->usuarioPorDefecto(), 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $siembra->tiendaPorDefecto(), 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_venta/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_venta', true) . ');'
            . ' require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $_GET = array("tActual" => "' . self::NO_EXISTE . '"); $_POST = array();'
            . ' include ' . var_export($fichero, true) . ';';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);

        return implode("\n", $salida);
    }
}
