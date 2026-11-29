<?php

/**
 * Abrir la ventana de incidencia y guardarla desde cada módulo que la ofrece: compras, ventas, TPV, cliente y
 * proveedor. Cada módulo despacha sus órdenes `abririncidencia` y `nuevaIncidencia`; aquí se ejecutan con su
 * `tareas.php` en un proceso aparte, con sesión, para ver también los avisos de PHP.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class PuntoUnicoIncidenciasIntegracionTest extends CasoIntegracion
{
    /** El módulo, y el origen con que guarda hoy sus incidencias: las adjuntas de sus documentos lo buscan. */
    private const ORIGENES = [
        'mod_compras' => 'mod_compras',
        'mod_venta' => 'mod_ventas',
        'mod_tpv' => 'mod_tpv',
        'mod_cliente' => 'mod_clientes',
        'mod_proveedor' => 'mod_proveedores',
    ];

    private int $idUsuario;

    private int $idTienda;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->idTienda = $siembra->tiendaPorDefecto();
    }

    /**
     * @estado verde
     *
     * @comportamiento Cada módulo guarda sus incidencias con su origen de hoy, con el documento en los datos.
     */
    public function test_cadaModuloGuardaSuOrigen(): void
    {
        foreach (self::ORIGENES as $modulo => $origen) {
            $guardada = $this->ejecutar($modulo, $this->guardar('Desde ' . $modulo));

            self::assertSame([[$origen, 'Desde ' . $modulo, '{"vista":"albaran","idReal":"31"}']], $guardada['incidencias'], $modulo . "\n" . $guardada['errores']);
        }
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/tareas.php
     * @codigo-afectado modulos/mod_venta/tareas.php
     * @codigo-afectado modulos/mod_tpv/tareas.php
     * @codigo-afectado modulos/mod_cliente/tareas/incidencias_grabar.php
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy Sin el permiso de crear incidencias, desde un documento se abre la ventana y se guarda igual.
     * @que-deberia-ocurrir Que se rechace con su mensaje y no se guarde nada.
     * @por-que-ocurre Solo las órdenes del propio módulo de incidencias consultan el permiso.
     * @como-deberia-funcionar Abrir y guardar en un solo punto, que consulte el permiso para todos los módulos.
     */
    public function test_sinElPermisoDeCrearNoSeCreaDesdeUnDocumento(): void
    {
        $sinCrear = ["UPDATE permisos SET permiso = 0 WHERE idUsuario = :usuario AND modulo = 'mod_incidencias' AND vista = 'ListadoIncidencias.php' AND accion = 'crear'"];
        foreach (array_keys(self::ORIGENES) as $modulo) {
            $abrir = $this->ejecutar($modulo, $this->abrir(), $sinCrear);
            $guardar = $this->ejecutar($modulo, $this->guardar('Sin permiso ' . $modulo), $sinCrear);

            self::assertSame('No tiene permiso para crear incidencias.', $abrir['respuesta']['error'] ?? null, $modulo . ': abrir');
            self::assertSame('No tiene permiso para crear incidencias.', $guardar['respuesta']['error'] ?? null, $modulo . ': guardar');
            self::assertSame([], $guardar['incidencias'], $modulo);
        }
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/tareas.php
     *
     * @group defecto
     * @group guardado
     * @group bajo
     *
     * @que-ocurre-hoy Ventas guarda una incidencia con el mensaje vacío.
     * @que-deberia-ocurrir Que sin mensaje no se guarde nada, como en los demás módulos.
     * @por-que-ocurre Ventas comprueba que el mensaje llegue, no que tenga texto.
     * @como-deberia-funcionar Guardar en un solo punto, que exige el mensaje para todos.
     */
    public function test_sinMensajeNingunModuloGuarda(): void
    {
        foreach (array_keys(self::ORIGENES) as $modulo) {
            self::assertSame([], $this->ejecutar($modulo, $this->guardar(''))['incidencias'], $modulo);
        }
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/tareas.php
     * @codigo-afectado modulos/mod_venta/tareas.php
     * @codigo-afectado modulos/mod_tpv/tareas.php
     * @codigo-afectado modulos/mod_cliente/tareas/incidencias_popup.php
     *
     * @group defecto
     * @group entrada
     * @group bajo
     *
     * @que-ocurre-hoy Si la pantalla no envía la configuración de incidencias, abrir la ventana deja avisos de PHP.
     * @que-deberia-ocurrir Que la tome vacía, como ya hace proveedores.
     * @por-que-ocurre Cada módulo lee la configuración sin comprobar que llegue como lista.
     * @como-deberia-funcionar Abrir en un solo punto, que la tome vacía si no llega.
     */
    public function test_sinConfiguracionLaVentanaNoDejaAvisos(): void
    {
        foreach (array_keys(self::ORIGENES) as $modulo) {
            $abierta = $this->ejecutar($modulo, ['pulsado' => 'abririncidencia', 'dedonde' => 'albaran', 'idReal' => '31']);

            self::assertStringContainsString('inci_mensaje', (string) ($abierta['respuesta']['html'] ?? ''), $modulo);
            self::assertSame('', trim($abierta['errores']), $modulo);
        }
    }

    /** @return array<string,mixed> */
    private function abrir(): array
    {
        return ['pulsado' => 'abririncidencia', 'dedonde' => 'albaran', 'idReal' => '31', 'usuario' => (string) $this->idUsuario,
            'configuracion' => [['descripcion' => 'mostrar_Select', 'valor' => 'No', 'dedonde' => 'albaran']]];
    }

    /** @return array<string,mixed> */
    private function guardar(string $mensaje): array
    {
        return ['pulsado' => 'nuevaIncidencia', 'datos' => '{"vista":"albaran","idReal":"31"}', 'dedonde' => 'albaran', 'estado' => 'No resuelto',
            'mensaje' => $mensaje, 'usuario' => (string) $this->idUsuario, 'fecha' => '2026-11-29', 'numIncidencia' => '0'];
    }

    /**
     * Ejecuta la orden del módulo con sesión, en una transacción que no se confirma, y devuelve la respuesta, los
     * avisos de PHP y las incidencias que ha guardado.
     *
     * @param array<string,mixed> $formulario
     * @param list<string> $preparacion
     * @return array{respuesta:mixed,errores:string,incidencias:list<list<string>>}
     */
    private function ejecutar(string $modulo, array $formulario, array $preparacion = []): array
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $this->idTienda, 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas'],
        ];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/' . $modulo . '/tareas.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/' . $modulo, true) . ');'
            . ' $_POST = ["pulsado" => ""]; require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(str_replace(":usuario", "' . $this->idUsuario . '", $sql)); }'
            . ' if (' . var_export($preparacion !== [], true) . ') { $ClasePermisos = new ClasePermisos($_SESSION["usuarioTpv"], $BDTpv); }'
            . ' $antes = (int) $BDTpv->query("SELECT COALESCE(MAX(id), 0) FROM modulo_incidencia")->fetch_row()[0];'
            . ' $_POST = ' . var_export($formulario, true) . ';'
            . ' $foto = function () use ($BDTpv, $antes) { return $BDTpv->query("SELECT dedonde, mensaje, datos FROM modulo_incidencia WHERE id > " . $antes . " ORDER BY id")->fetch_all(); };'
            // Algunas órdenes cierran la conexión al terminar: la foto se toma también en cuanto escriben la respuesta.
            . ' $GLOBALS["ultimaFoto"] = []; ob_start(function ($salida) use ($foto) { try { $GLOBALS["ultimaFoto"] = $foto(); } catch (Throwable $e) { } return $salida; }, 1);'
            . ' register_shutdown_function(function () use ($foto) { try { $datos = $foto(); } catch (Throwable $e) { $datos = $GLOBALS["ultimaFoto"]; }'
            . ' echo "\n@@DATOS@@" . json_encode($datos, JSON_INVALID_UTF8_SUBSTITUTE); });'
            . ' include "tareas.php";';

        $errores = (string) tempnam(sys_get_temp_dir(), 'incidencias');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -d error_log=/dev/null -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        [$escrito, $incidencias] = array_pad(explode('@@DATOS@@', implode("\n", $salida), 2), 2, 'null');
        $ejecucion = ['respuesta' => json_decode(trim($escrito), true), 'errores' => (string) file_get_contents($errores), 'incidencias' => json_decode($incidencias, true) ?? []];
        unlink($errores);

        return $ejecucion;
    }
}
