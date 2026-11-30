<?php

/**
 * Las incidencias de la ficha de un proveedor o de un cliente, detrás de un botón: sale con alguna activa, dice
 * cuántas, y la tabla queda oculta hasta pulsarlo. Sin ninguna activa, nada.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class BotonIncidenciasFichaIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->idUsuario = (new Siembra($this->db))->usuarioPorDefecto();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group bajo
     *
     * @que-ocurre-hoy La ficha pinta la tabla de incidencias directamente.
     * @que-deberia-ocurrir Con alguna activa, el botón con cuántas hay y la tabla oculta; solo con resueltas, o sin
     *   ninguna, nada.
     * @por-que-ocurre La ficha pinta las adjuntas tal cual.
     * @como-deberia-funcionar El botón y la tabla en un bloque oculto.
     */
    public function test_elBotonSaleConAlgunaActivaYLaTablaQuedaOculta(): void
    {
        $incidencias = new \ClaseIncidencia($this->db);
        $abierta = ['num_incidencia' => 7, 'mensaje' => 'Faltan cajas', 'estadoActual' => 'Abierta', 'fecha_creacion' => '2026-11-30', 'responsable' => 'Ana'];
        $enEspera = ['num_incidencia' => 8, 'mensaje' => 'Abono', 'estadoActual' => 'En espera', 'fecha_creacion' => '2026-11-30', 'responsable' => 'Ana'];
        $resuelta = ['num_incidencia' => 9, 'mensaje' => 'Precio', 'estadoActual' => 'Resuelta', 'fecha_creacion' => '2026-11-30', 'responsable' => 'Ana'];

        $conActivas = $incidencias->htmlIncidenciasFicha([$abierta, $enEspera, $resuelta]);

        self::assertStringContainsString('<a class="btn btn-info" onclick="mostrarIncidenciasFicha()">Mostrar incidencias (2 activas)</a>', $conActivas);
        self::assertMatchesRegularExpression('#<div id="incidenciasFicha" hidden>.*nº 9.*</div>#s', $conActivas, 'La tabla, oculta y con las resueltas');
        self::assertSame('', $incidencias->htmlIncidenciasFicha([$resuelta]), 'Solo resueltas, nada');
        self::assertSame('', $incidencias->htmlIncidenciasFicha([]), 'Sin incidencias, nada');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_proveedor/proveedor.php
     *
     * @group defecto
     * @group documentos
     * @group bajo
     *
     * @que-ocurre-hoy La ficha del proveedor pinta su tabla de incidencias a la vista.
     * @que-deberia-ocurrir El botón y la tabla oculta.
     * @por-que-ocurre La ficha pinta las adjuntas tal cual.
     * @como-deberia-funcionar La ficha pinta el bloque de la clase.
     */
    public function test_laFichaDelProveedorTieneElBoton(): void
    {
        $idProveedor = (int) $this->db->query('SELECT MIN(idProveedor) FROM proveedores')->fetch_row()[0];
        $marca = 'bot' . bin2hex(random_bytes(3));
        $preparacion = [
            'SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1',
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, 'Abierta', {$this->idUsuario}, {$this->idUsuario}, NOW(), 'mod_proveedores', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado, vista, id_documento) VALUES (@num, NOW(), {$this->idUsuario}, 'mod_proveedores', '$marca', '{\"vista\":\"proveedor\",\"idReal\":\"$idProveedor\"}', 'Abierta', {$this->idUsuario}, 'proveedor', $idProveedor)",
        ];

        $html = $this->pintarProveedor($idProveedor, $preparacion);

        self::assertStringContainsString('onclick="mostrarIncidenciasFicha()">Mostrar incidencias (', $html);
        self::assertMatchesRegularExpression('#<div id="incidenciasFicha" hidden>.*' . $marca . '#s', $html);
    }

    /** @param list<string> $preparacion */
    private function pintarProveedor(int $idProveedor, array $preparacion): string
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => 1, 'razonsocial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_proveedor/proveedor.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_proveedor', true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo IN (\'mod_incidencias\', \'mod_proveedor\')");'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $_GET = ["id" => "' . $idProveedor . '"];'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include "proveedor.php";';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);

        return implode("\n", $salida);
    }
}
