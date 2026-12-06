<?php

/**
 * El aviso de la pantalla del albarán de cliente cuando el albarán tiene incidencias (TQB/CC-2026-011, FM-142): si
 * documenta aplicados de conteo, su corrección desaparecería al modificarlo. Sale al modificar; no al ver ni sin
 * incidencias. La pantalla se pinta en un PHP aparte, en una transacción que no se confirma.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class AvisoIncidenciasAlbaranVentaIntegracionTest extends CasoIntegracion
{
    private const AVISO = 'tiene incidencias. Si documenta aplicados de conteo';

    /** @comportamiento Al modificar un albarán de cliente con incidencias la pantalla avisa; sin incidencias, o al verlo, no. */
    public function test_modificarUnAlbaranDeVentaConIncidenciasAvisa(): void
    {
        self::assertStringNotContainsString(self::AVISO, $this->pintar('editar', false));
        self::assertStringContainsString(self::AVISO, $this->pintar('editar', true));
        self::assertStringNotContainsString(self::AVISO, $this->pintar('ver', true), 'Solo al modificar, no al ver');
    }

    private function pintar(string $accion, bool $conIncidencia): string
    {
        $siembra = new Siembra($this->db);
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $siembra->usuarioPorDefecto(), 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $siembra->tiendaPorDefecto(), 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $incidencia = $conIncidencia
            ? ' $BDTpv->query("INSERT INTO modulo_incidenciat (estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (\'Abierta\', " . $Usuario["id"] . ", " . $Usuario["id"] . ", NOW(), \'mod_venta\', NOW())");'
            . ' $BDTpv->query("INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES (LAST_INSERT_ID(), NOW(), " . $Usuario["id"] . ", \'mod_ventas\', \'albaran\', " . $id . ", \'Revisar\', \'{}\', \'0\')");'
            : '';
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_venta/albaran.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_venta', true) . ');'
            . ' require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $BDTpv->begin_transaction();'
            . ' require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . ' $s = new \\TPVFox\\Test\\Siembra\\Siembra($BDTpv); $a = $s->articulo("Articulo con incidencia");'
            . ' $id = $s->ventaAlbaranCliente($a, 1.0, "2026-02-03");'
            . $incidencia
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE modulo = \'mod_venta\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $_GET = array("id" => (string) $id, "accion" => "' . $accion . '"); $_POST = array();'
            . ' include "albaran.php";';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);

        return implode("\n", $salida);
    }
}
