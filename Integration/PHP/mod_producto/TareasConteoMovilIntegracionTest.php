<?php

/**
 * Las órdenes de contar desde el móvil (`modulos/mod_producto/tareas.php`, `TQB/CC-2026-013`): el siguiente producto,
 * guardar lo contado y saltar. Sin sesión o sin el permiso de contar de la hoja, ninguna orden hace nada.
 *
 * Cada petición se ejecuta en un PHP aparte, desde la carpeta del módulo, con la sesión del usuario de pruebas, en una
 * transacción sobre su conexión que nunca se confirma; lo que necesita se siembra en ella.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class TareasConteoMovilIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private int $idTienda;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->idTienda = $siembra->tiendaPorDefecto();
    }

    /** @comportamiento Con el permiso de contar, siguiente, guardar y saltar funcionan. */
    public function test_conElPermisoSiguienteGuardarYSaltarFuncionan(): void
    {
        $siguiente = $this->ejecutar(['pulsado' => 'siguienteConteoMovil', 'id' => ':h1'], $this->hojaConUnProducto(), true);
        $guardar = $this->ejecutar(['pulsado' => 'guardarConteoMovil', 'id' => ':h1', 'idLinea' => ':l1', 'cantidad' => '3'], $this->hojaConUnProducto(), true);
        $saltar = $this->ejecutar(['pulsado' => 'saltarConteoMovil', 'id' => ':h1', 'idLinea' => ':l1'], $this->hojaConUnProducto(), true);

        self::assertTrue($siguiente['respuesta']['ok'] ?? false, json_encode($siguiente['respuesta']));
        self::assertSame('Pera', $siguiente['respuesta']['linea']['articulo_name']);
        self::assertTrue($guardar['respuesta']['ok'] ?? false, json_encode($guardar['respuesta']));
        self::assertEquals(3.0, $guardar['contado']);
        self::assertTrue($saltar['respuesta']['ok'] ?? false, json_encode($saltar['respuesta']));
        self::assertEquals(5.0, $guardar['stock'], 'Contar no cambia el stock');
    }

    /** @comportamiento Sin el permiso de contar, ninguna orden hace nada. */
    public function test_sinElPermisoNingunaOrdenHaceNada(): void
    {
        $ordenes = [
            ['pulsado' => 'siguienteConteoMovil', 'id' => ':h1'],
            ['pulsado' => 'guardarConteoMovil', 'id' => ':h1', 'idLinea' => ':l1', 'cantidad' => '3'],
            ['pulsado' => 'saltarConteoMovil', 'id' => ':h1', 'idLinea' => ':l1'],
            ['pulsado' => 'imagenConteoMovil', 'idArticulo' => ':a1'],
        ];
        foreach ($ordenes as $orden) {
            $peticion = $this->ejecutar($orden, $this->hojaConUnProducto(), false);

            self::assertFalse($peticion['respuesta']['ok'] ?? true, $orden['pulsado']);
            self::assertStringContainsString('permiso', $peticion['respuesta']['motivo'] ?? '', $orden['pulsado']);
            self::assertEquals(-1.0, $peticion['contado'], $orden['pulsado'] . ': no se guardó nada');
            self::assertNull($peticion['reservado'], $orden['pulsado'] . ': no se reservó nada');
        }
    }

    /** @comportamiento La orden de la precarga de imágenes (`TQB/CC-2026-034`) pide el permiso de contar; con él, da los productos de la hoja sin reservar ni contar nada. */
    public function test_laOrdenDeLaPrecargaPideElPermisoYNoReservaNiCuenta(): void
    {
        $sin = $this->ejecutar(['pulsado' => 'imagenesConteoMovil', 'id' => ':h1'], $this->hojaConUnProducto(), false);
        $con = $this->ejecutar(['pulsado' => 'imagenesConteoMovil', 'id' => ':h1'], $this->hojaConUnProducto(), true);

        self::assertFalse($sin['respuesta']['ok'] ?? true);
        self::assertStringContainsString('permiso', $sin['respuesta']['motivo'] ?? '');
        self::assertTrue($con['respuesta']['ok'] ?? false, json_encode($con['respuesta']) . $con['errores']);
        self::assertCount(1, $con['respuesta']['productos']);
        self::assertNull($con['reservado'], 'No se reservó nada');
        self::assertEquals(-1.0, $con['contado'], 'No se contó nada');
    }

    /** @comportamiento La orden de la precarga rechaza una hoja de otra tienda. */
    public function test_laOrdenDeLaPrecargaRechazaUnaHojaDeOtraTienda(): void
    {
        $preparacion = [
            "INSERT INTO tiendas (tipoTienda, razonsocial, nif, telefono, estado, NombreComercial, direccion, ano) VALUES ('principal', 'Otra tienda', 'X0000000Y', '000000000', 'Activo', 'Otra tienda', 'Sin direccion', '2026')",
            "INSERT INTO articulos (iva, articulo_name, estado, fecha_creado, ultimoCoste, tipo) VALUES (4, 'Pera', 'Activo', NOW(), 2, 'unidad')",
            "INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES ('2026-12-04 09:00:00', (SELECT MAX(idTienda) FROM tiendas), :usuario, 'A mano', 'En creación')",
            "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, estado) VALUES (:h1, :a1, (SELECT MAX(idTienda) FROM tiendas), 'Sin contar')",
        ];

        $peticion = $this->ejecutar(['pulsado' => 'imagenesConteoMovil', 'id' => ':h1'], $preparacion, true);

        self::assertFalse($peticion['respuesta']['ok'] ?? true, json_encode($peticion['respuesta']));
    }

    /** @return list<string> */
    private function hojaConUnProducto(): array
    {
        return [
            "INSERT INTO articulos (iva, articulo_name, estado, fecha_creado, ultimoCoste, tipo) VALUES (4, 'Pera', 'Activo', NOW(), 2, 'unidad')",
            'INSERT INTO articulosStocks (idArticulo, idTienda, stockOn, stockMin, stockMax) VALUES (:a1, :tienda, 5, 0, 0)',
            "INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES ('2026-12-04 09:00:00', :tienda, :usuario, 'A mano', 'En creación')",
            "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, estado) VALUES (:h1, :a1, :tienda, 'Sin contar')",
        ];
    }

    /**
     * Ejecuta la petición en un PHP aparte, en una transacción que no se confirma, y devuelve su respuesta, lo contado
     * (-1 si nada), el stock del producto y quién tiene reservada la línea. Los permisos de la hoja, el de contar según
     * pida el caso.
     *
     * @param array<string, mixed> $formulario
     * @param list<string> $preparacion
     * @return array<string, mixed>
     */
    private function ejecutar(array $formulario, array $preparacion, bool $puedeContar): array
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $this->idTienda, 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas'],
        ];
        $marcas = ['articulos' => ':a', 'stocksRegularizaciont' => ':h', 'stocksRegularizacion' => ':l'];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ' . var_export(dirname(RUTA_TPVFOX), true) . '; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_producto/tareas.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_producto', true) . ');'
            . ' $_POST = ["pulsado" => ""]; require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ' $BDTpv->query("UPDATE permisos SET permiso = ' . ($puedeContar ? 1 : 0) . ' WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_producto\' AND vista = \'hojaConteo.php\' AND accion = \'Contar\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $ids = [":usuario" => "' . $this->idUsuario . '", ":tienda" => "' . $this->idTienda . '"]; $cuentas = []; $marcas = ' . var_export($marcas, true) . ';'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(strtr($sql, $ids)); $id = $BDTpv->insert_id;'
            . ' if (preg_match("/^INSERT INTO (\\\\w+) /", $sql, $t) && isset($marcas[$t[1]])) { $cuentas[$t[1]] = ($cuentas[$t[1]] ?? 0) + 1; $ids[$marcas[$t[1]] . $cuentas[$t[1]]] = (string) $id; } }'
            . ' $_POST = json_decode(strtr(' . var_export((string) json_encode($formulario), true) . ', $ids), true);'
            . ' register_shutdown_function(function () use ($BDTpv, &$ids) { echo "\n@@DATOS@@" . json_encode(['
            . ' "contado" => (float) ($BDTpv->query("SELECT IFNULL(stockFinal, -1) FROM stocksRegularizacion WHERE id = " . (int) ($ids[":l1"] ?? 0))->fetch_row()[0] ?? -1),'
            . ' "reservado" => $BDTpv->query("SELECT idUsuarioCuenta FROM stocksRegularizacion WHERE id = " . (int) ($ids[":l1"] ?? 0))->fetch_row()[0] ?? null,'
            . ' "stock" => (float) ($BDTpv->query("SELECT stockOn FROM articulosStocks WHERE idArticulo = " . (int) ($ids[":a1"] ?? 0))->fetch_row()[0] ?? 0)], JSON_INVALID_UTF8_SUBSTITUTE); });'
            . ' include "tareas.php";';

        $errores = (string) tempnam(sys_get_temp_dir(), 'movil');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -d error_log=/dev/null -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        [$escrito, $estado] = array_pad(explode('@@DATOS@@', implode("\n", $salida), 2), 2, 'null');
        $estado = (json_decode($estado, true) ?? []) + ['contado' => -2.0, 'reservado' => 'sin dato', 'stock' => -1.0];
        $ejecucion = ['respuesta' => json_decode(trim($escrito), true), 'escrito' => $escrito, 'errores' => (string) file_get_contents($errores)] + $estado;
        unlink($errores);

        return $ejecucion;
    }
}
