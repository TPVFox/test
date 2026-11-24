<?php

/**
 * La descarga en CSV de las facturas de un cliente: el botón de la ficha (`cliente.php`) y la orden
 * `exportarFacturasCsv` de la petición de fondo (`tareas.php`, con `tareas/exportarFacturasCsv.php`).
 *
 * Cada fichero se ejecuta en un PHP aparte, desde la carpeta del módulo, con la sesión de un usuario de
 * pruebas —el de pruebas, sin permisos en el módulo, o el de los recorridos, con todos— o sin ninguna, y
 * una transacción del proceso que no se confirma. El caso siembra con sentencias dentro de esa transacción
 * y guarda en variables de la base (`@nombre`) los números que necesita; en la dirección y en lo enviado,
 * `{@nombre}` se cambia por su valor. Sin facturas o sin permiso, la descarga manda a la ficha: el proceso
 * no recoge la cabecera de la redirección, y el caso comprueba que no escribe nada.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModCliente;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class ExportarFacturasClienteIntegracionTest extends CasoIntegracion
{
    /** Grupo de administrador: todos los permisos. */
    private const CON_PERMISOS = '9';

    /** Grupo sin permisos en el módulo: los del `acces.xml`, a 0. */
    private const SIN_PERMISOS = '1';

    private const BOM = "\xEF\xBB\xBF";

    private const CABECERA = '"Nº factura";Fecha;Cliente;Base;IVA;Total;"ID cliente";Estado';

    private int $idTienda;

    private int $idUsuario;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idTienda = $siembra->tiendaPorDefecto();
        $this->idUsuario = $siembra->usuarioPorDefecto();
    }

    /**
     * Ejecuta un fichero del módulo en un PHP aparte, con el límite de memoria de `$memoria`, y devuelve lo
     * que escribe y su stderr. `$grupo`, el del usuario de la sesión; sin él, sin sesión.
     */
    private function ejecutar(string $fichero, array $get = [], array $post = [], array $preparacion = [], ?string $grupo = self::CON_PERMISOS, string $memoria = '-1'): array
    {
        $sesion = $grupo !== null ? [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => $grupo, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $this->idTienda, 'razonsocial' => 'Tienda de pruebas', 'NombreComercial' => 'Tienda', 'ano' => '2031',
                'direccion' => 'Rúa 1', 'nif' => 'B00000000', 'telefono' => '986000000'],
        ] : [];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = ' . var_export($post !== [] ? 'POST' : 'GET', true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_cliente/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_cliente', true) . ');'
            . ' $_POST = ' . var_export(['pulsado' => $post['pulsado'] ?? ''], true) . ';'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ($grupo !== null ? ' new ClasePermisos($Usuario, $BDTpv);'
                . ' $BDTpv->query("UPDATE permisos SET permiso = IF(accion IS NULL OR accion = \'\', 1, ' . ($grupo === self::CON_PERMISOS ? 1 : 0) . ') WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_cliente\'");'
                . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);' : '')
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $texto = ' . var_export(json_encode(['get' => $get, 'post' => $post]), true) . '; $valores = [];'
            . ' preg_match_all("/\\\\{@(\\\\w+)\\\\}/", $texto, $m); foreach (array_unique($m[1]) as $v) { $valores["{@$v}"] = (string) $BDTpv->query("SELECT @$v")->fetch_row()[0]; }'
            . ' $datos = json_decode(strtr($texto, $valores), true); $_GET = $datos["get"]; $_POST = $datos["post"];'
            . ' echo "@@INICIO@@";'
            . ' include ' . var_export($fichero, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'facturas');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -d memory_limit=' . $memoria . ' -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        $escrito = implode("\n", $salida);
        $posicion = strpos($escrito, '@@INICIO@@');
        $escrito = $posicion === false ? '' : substr($escrito, $posicion + strlen('@@INICIO@@'));
        $ejecucion = ['escrito' => $escrito, 'errores' => (string) file_get_contents($errores)];
        unlink($errores);

        return $ejecucion;
    }

    /** Un cliente, guardado en `@$variable`. */
    private function cliente(string $variable, string $nombre): array
    {
        return ["INSERT INTO clientes (Nombre, estado) VALUES ('$nombre', 'Activo')", "SET @$variable = LAST_INSERT_ID()"];
    }

    /** Una factura del cliente con su número y su IVA. */
    private function factura(string $cliente, int $numero, string $fecha, float $base, int $iva, string $estado = 'Guardado'): array
    {
        $cuota = round($base * $iva / 100, 2);

        return [
            "INSERT INTO facclit (Numfaccli, Fecha, idTienda, idUsuario, idCliente, estado, total) VALUES ($numero, '$fecha', {$this->idTienda}, {$this->idUsuario}, $cliente, '$estado', " . ($base + $cuota) . ')',
            "INSERT INTO faccliIva (idfaccli, Numfaccli, iva, importeIva, totalbase) VALUES (LAST_INSERT_ID(), $numero, $iva, $cuota, $base)",
        ];
    }

    private function pedirDescarga(array $preparacion, ?string $grupo = self::CON_PERMISOS, string $memoria = '-1'): array
    {
        return $this->ejecutar('tareas.php', [], ['pulsado' => 'exportarFacturasCsv', 'idClientes' => '{@c}'], $preparacion, $grupo, $memoria);
    }

    private function sinAvisos(array $ejecucion): void
    {
        self::assertStringNotContainsString('Warning', $ejecucion['errores']);
        self::assertStringNotContainsString('Fatal error', $ejecucion['errores']);
    }

    /**
     * @group exportar
     * @comportamiento La ficha de un cliente con facturas enseña el botón «Descargar facturas» activo, al
     *   lado de «Añadir Incidencia» y como él, que llama a la descarga con el número del cliente; y carga el
     *   JavaScript del módulo con su marca de versión.
     */
    public function test_laFichaConFacturasOfreceElBotonActivo(): void
    {
        $preparacion = array_merge($this->cliente('c', 'Bar Prueba'), $this->factura('@c', 9101, '2031-05-20 12:00:00', 20, 10));

        $ficha = $this->ejecutar('cliente.php', ['id' => '{@c}', 'accion' => 'ver'], [], $preparacion);

        $this->sinAvisos($ficha);
        self::assertMatchesRegularExpression('#<a class="btn btn-default" onclick="descargarFacturasCsv\(\d+\);">Descargar facturas</a>#', $ficha['escrito']);
        self::assertMatchesRegularExpression('#/modulos/mod_cliente/funciones\.js\?v=\d+"#', $ficha['escrito']);
    }

    /**
     * @group exportar
     * @comportamiento La ficha de un cliente sin facturas enseña el botón inactivo, aunque tenga tickets.
     */
    public function test_laFichaSinFacturasEnsenaElBotonInactivo(): void
    {
        $preparacion = array_merge($this->cliente('c', 'Bar Prueba'), [
            "INSERT INTO ticketst (Numticket, Numtempticket, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES (9001, 9001, '2031-05-20 10:00:00', {$this->idTienda}, {$this->idUsuario}, @c, 'Cobrado', 'Efectivo', 0, 10)",
        ]);

        $ficha = $this->ejecutar('cliente.php', ['id' => '{@c}', 'accion' => 'ver'], [], $preparacion);

        $this->sinAvisos($ficha);
        self::assertMatchesRegularExpression('#<a class="btn btn-default disabled" onclick="descargarFacturasCsv\(\d+\);">Descargar facturas</a>#', $ficha['escrito']);
    }

    /**
     * @group exportar
     * @comportamiento La descarga da en un CSV para la hoja de cálculo las facturas del cliente, ordenadas
     *   por número: la marca de UTF-8, una cabecera y una línea por factura con su número, su fecha, el
     *   cliente, la base, el IVA, el total, el número del cliente y el estado, con los valores que pinta el
     *   listado de facturas, separados por punto y coma. Las de otro cliente no salen.
     */
    public function test_laDescargaDaLasFacturasEnUnCsv(): void
    {
        $preparacion = array_merge(
            $this->cliente('otro', 'Otro'),
            $this->factura('@otro', 9100, '2031-05-01 12:00:00', 50, 21),
            $this->cliente('c', 'Bar Prueba'),
            $this->factura('@c', 9102, '2031-06-02 09:00:00', 100, 21, 'Sin Guardar'),
            $this->factura('@c', 9101, '2031-05-20 12:00:00', 20, 10),
        );

        $descarga = $this->pedirDescarga($preparacion);
        $lineas = explode("\n", rtrim($descarga['escrito'], "\n"));

        $this->sinAvisos($descarga);
        self::assertSame(self::BOM . self::CABECERA, $lineas[0]);
        self::assertCount(3, $lineas);
        self::assertMatchesRegularExpression('#^9101;2031-05-20;"Bar Prueba";20\.00;2\.00;22\.00;\d+;Guardado$#', $lineas[1]);
        self::assertMatchesRegularExpression('#^9102;2031-06-02;"Bar Prueba";100\.00;21\.00;121\.00;\d+;"Sin Guardar"$#', $lineas[2]);
        self::assertStringNotContainsString('9100', $descarga['escrito']);
    }

    /**
     * @group exportar
     * @comportamiento Sin facturas, la descarga pedida directamente no escribe nada: manda a la ficha.
     */
    public function test_sinFacturasLaDescargaNoDaFichero(): void
    {
        $descarga = $this->pedirDescarga($this->cliente('c', 'Bar Prueba'));

        $this->sinAvisos($descarga);
        self::assertSame('', $descarga['escrito']);
    }

    /**
     * @group exportar
     * @group permisos
     * @comportamiento Sin sesión, la petición de fondo responde que no hay sesión y no da fichero.
     */
    public function test_sinSesionLaDescargaNoDaFichero(): void
    {
        $preparacion = array_merge($this->cliente('c', 'Bar Prueba'), $this->factura('@c', 9101, '2031-05-20 12:00:00', 20, 10));

        $descarga = $this->pedirDescarga($preparacion, null);

        self::assertStringContainsString('No autenticado', $descarga['escrito']);
        self::assertStringNotContainsString(self::BOM, $descarga['escrito']);
        self::assertStringNotContainsString('9101', $descarga['escrito']);
    }

    /**
     * @group exportar
     * @group permisos
     * @comportamiento Sin el permiso de ver clientes, la descarga no escribe nada: manda a la ficha.
     */
    public function test_sinPermisoLaDescargaNoDaFichero(): void
    {
        $preparacion = array_merge($this->cliente('c', 'Bar Prueba'), $this->factura('@c', 9101, '2031-05-20 12:00:00', 20, 10));

        $descarga = $this->pedirDescarga($preparacion, self::SIN_PERMISOS);

        $this->sinAvisos($descarga);
        self::assertSame('', $descarga['escrito']);
    }

    /**
     * @group exportar
     * @comportamiento Un cliente con 3.000 facturas descarga su CSV entero con el límite de memoria de
     *   128 MB de los servidores, sin error.
     */
    public function test_conMuchasFacturasLaDescargaTerminaConElLimiteDeMemoria(): void
    {
        $numeros = 'SELECT u.d + 10 * de.d + 100 * c.d + 1000 * m.d + 1 AS n FROM (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) u, (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) de, (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) c, (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) m';
        $preparacion = array_merge(
            $this->cliente('c', 'Bar Prueba'),
            ["INSERT INTO facclit (Numfaccli, Fecha, idTienda, idUsuario, idCliente, estado, total) SELECT n, '2031-03-01 10:00:00', {$this->idTienda}, {$this->idUsuario}, @c, 'Guardado', 12.10 FROM ($numeros) AS numeros WHERE n <= 3000",
                'INSERT INTO faccliIva (idfaccli, Numfaccli, iva, importeIva, totalbase) SELECT id, Numfaccli, 21, 2.10, 10 FROM facclit WHERE idCliente = @c'],
        );

        $descarga = $this->pedirDescarga($preparacion, self::CON_PERMISOS, '128M');
        $lineas = explode("\n", rtrim($descarga['escrito'], "\n"));

        $this->sinAvisos($descarga);
        self::assertStringNotContainsString('Allowed memory size', $descarga['errores']);
        self::assertCount(3001, $lineas);
        self::assertStringStartsWith('3000;', $lineas[3000]);
    }
}
