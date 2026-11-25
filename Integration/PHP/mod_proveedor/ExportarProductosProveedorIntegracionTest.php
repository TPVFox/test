<?php

/**
 * La descarga en CSV de los productos de un proveedor: el botón de su listado
 * (`OtrasVistas/ListadoProductosDeProveedor.php`) y la orden `exportarProductosCsv` de la petición de fondo
 * (`tareas.php`, con `Tareas/exportarProductosCsv.php`).
 *
 * Como `ExportarFacturasProveedorIntegracionTest`: cada fichero en un PHP aparte, con la sesión del usuario
 * de pruebas —con todos los permisos del módulo o sin ninguno— o sin sesión, y una transacción que no se
 * confirma. Sin productos o sin permiso, la descarga vuelve a la pantalla: el proceso no recoge la cabecera
 * de la redirección, y el caso comprueba que no escribe nada.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProveedor;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class ExportarProductosProveedorIntegracionTest extends CasoIntegracion
{
    /** Grupo de administrador: todos los permisos. */
    private const CON_PERMISOS = '9';

    /** Grupo sin permisos en el módulo: los del `acces.xml`, a 0. */
    private const SIN_PERMISOS = '1';

    private const BOM = "\xEF\xBB\xBF";

    private const CABECERA = 'ID;Producto;Relación;"Último coste";"Ref. proveedor";"Coste proveedor";"Fecha actualización";Precio;"Códigos de barras";Stock;Estado;Movimientos';

    private int $idTienda;

    private int $idUsuario;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idTienda = $siembra->tiendaPorDefecto();
        $this->idUsuario = $siembra->usuarioPorDefecto();
    }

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
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_proveedor/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_proveedor', true) . ');'
            . ' $_POST = ' . var_export(['pulsado' => $post['pulsado'] ?? ''], true) . ';'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ($grupo !== null ? ' new ClasePermisos($Usuario, $BDTpv);'
                . ' $BDTpv->query("UPDATE permisos SET permiso = IF(accion IS NULL OR accion = \'\', 1, ' . ($grupo === self::CON_PERMISOS ? 1 : 0) . ') WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_proveedor\'");'
                . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);' : '')
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $texto = ' . var_export(json_encode(['get' => $get, 'post' => $post]), true) . '; $valores = [];'
            . ' preg_match_all("/\\\\{@(\\\\w+)\\\\}/", $texto, $m); foreach (array_unique($m[1]) as $v) { $valores["{@$v}"] = (string) $BDTpv->query("SELECT @$v")->fetch_row()[0]; }'
            . ' $datos = json_decode(strtr($texto, $valores), true); $_GET = $datos["get"]; $_POST = $datos["post"];'
                       . ' include ' . var_export($fichero, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'productos');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -d memory_limit=' . $memoria . ' -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        $ejecucion = ['escrito' => implode("\n", $salida), 'errores' => (string) file_get_contents($errores)];
        unlink($errores);

        return $ejecucion;
    }

    /** Un proveedor, guardado en `@$variable`. */
    private function proveedor(string $variable, string $nif, string $nombre): array
    {
        return [
            "INSERT INTO proveedores (nif, fecha_creado, nombrecomercial, razonsocial, direccion, estado) VALUES ('$nif', '2020-01-01 00:00:00', '$nombre', '$nombre SL', 'Rúa do Porto 1', 'Activo')",
            "SET @$variable = LAST_INSERT_ID()",
        ];
    }

    /** Un producto con precio, ficha de tienda, stock y el coste y la referencia de `$proveedor`; `$principal`, su principal. */
    private function producto(string $variable, string $nombre, string $principal, string $proveedor, string $referencia, float $coste): array
    {
        return [
            "INSERT INTO articulos (articulo_name, estado, fecha_creado, ultimoCoste, tipo, iva, idProveedor, costepromedio, beneficio) VALUES ('$nombre', 'Activo', '2020-01-01', 2, 'unidad', 21, $principal, 2, 0)",
            "SET @$variable = LAST_INSERT_ID()",
            "INSERT INTO articulosPrecios (idArticulo, pvpCiva, pvpSiva, idTienda) VALUES (@$variable, 2.42, 2, {$this->idTienda})",
            "INSERT INTO articulosTiendas (idArticulo, idTienda, crefTienda, estado) VALUES (@$variable, {$this->idTienda}, 'REF', 'Activo')",
            "INSERT INTO articulosStocks (idArticulo, idTienda, stockOn, stockMin, stockMax) VALUES (@$variable, {$this->idTienda}, 10, 0, 0)",
            "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado) VALUES (@$variable, $proveedor, '$referencia', $coste, '2031-01-01', 'Activo')",
        ];
    }

    private function pedirDescarga(array $preparacion, ?string $grupo = self::CON_PERMISOS, string $memoria = '-1'): array
    {
        return $this->ejecutar('tareas.php', [], ['pulsado' => 'exportarProductosCsv', 'idProveedor' => '{@p}'], $preparacion, $grupo, $memoria);
    }

    private function sinAvisos(array $ejecucion): void
    {
        self::assertStringNotContainsString('Warning', $ejecucion['errores']);
        self::assertStringNotContainsString('Fatal error', $ejecucion['errores']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_proveedor/OtrasVistas/ListadoProductosDeProveedor.php
     *
     * @group exportar
     * @group defecto
     * @group bajo
     *
     * @que-ocurre-hoy El listado de productos de un proveedor no se puede descargar.
     * @que-deberia-ocurrir Que el listado lleve el botón «Descargar CSV» con el número del proveedor.
     * @por-que-ocurre La descarga es nueva (`TQO/CC-2026-005`).
     * @como-deberia-funcionar Un botón junto a «Imprimir selección».
     */
    public function test_elListadoOfreceLaDescarga(): void
    {
        $preparacion = array_merge($this->proveedor('p', 'B70000001', 'Huerta Prueba'), $this->producto('a', 'Tomate Prueba', '@p', '@p', 'TOM-1', 2.10));

        $pantalla = $this->ejecutar('OtrasVistas/ListadoProductosDeProveedor.php', ['id' => '{@p}'], [], $preparacion);

        self::assertMatchesRegularExpression('/descargarProductosCsv\(\d+\)/', $pantalla['escrito']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group exportar
     * @group defecto
     * @group bajo
     *
     * @que-ocurre-hoy Los productos de un proveedor no se pueden sacar a una hoja de cálculo.
     * @que-deberia-ocurrir Que la descarga dé todos sus productos, principales primero, con las columnas de
     *   la pantalla, la relación y los movimientos; ninguno de otro proveedor.
     * @por-que-ocurre La descarga es nueva.
     * @como-deberia-funcionar Componer los productos con la misma función que la pantalla.
     */
    public function test_laDescargaDaLosProductosEnUnCsv(): void
    {
        $preparacion = array_merge(
            $this->proveedor('otro', 'B70000002', 'Panadería Prueba'),
            $this->producto('pan', 'Pan Prueba', '@otro', '@otro', 'PAN-1', 1.10),
            $this->proveedor('p', 'B70000001', 'Huerta Prueba'),
            $this->producto('a', 'Tomate Prueba', '@p', '@p', 'TOM-1', 2.10),
            $this->producto('b', 'Pimiento Prueba', 'NULL', '@p', 'PIM-1', 3.20),
            ["INSERT INTO articulosCodigoBarras (idArticulo, codBarras) VALUES (@a, '8400000000017')",
             "INSERT INTO albprot (Numalbpro, Su_numero, Fecha, idTienda, idUsuario, idProveedor, estado, formaPago, entregado, total_siniva, total) VALUES (1, 'SU-1', '2031-01-01', {$this->idTienda}, {$this->idUsuario}, @p, 'Guardado', 'Efectivo', 0, 2, 2.42)",
             "INSERT INTO albprolinea (idalbpro, Numalbpro, idArticulo, ncant, nunidades, estadoLinea, ref_prov, costeSiva, iva, nfila) VALUES (LAST_INSERT_ID(), 1, @a, 1, 1, 'Activo', '', 2, 21, 1)"],
        );

        $descarga = $this->pedirDescarga($preparacion);
        $lineas = explode("\n", rtrim($descarga['escrito'], "\n"));

        $this->sinAvisos($descarga);
        self::assertSame(self::BOM . self::CABECERA, $lineas[0]);
        self::assertCount(3, $lineas);
        self::assertMatchesRegularExpression('#^\d+;"Tomate Prueba";Principal;2\.00;TOM-1;2\.10;2031-01-01;2\.42;8400000000017;10;Activo;Sí$#', $lineas[1]);
        self::assertMatchesRegularExpression('#^\d+;"Pimiento Prueba";Asociado;2\.00;PIM-1;3\.20;2031-01-01;2\.42;;10;Activo;No$#', $lineas[2]);
        self::assertStringNotContainsString('PAN-1', $descarga['escrito']);
    }

    /**
     * @group exportar
     * @comportamiento Sin productos, la descarga pedida directamente no escribe nada: vuelve a la pantalla.
     */
    public function test_sinProductosLaDescargaNoDaFichero(): void
    {
        $descarga = $this->pedirDescarga($this->proveedor('p', 'B70000001', 'Huerta'));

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
        $preparacion = array_merge($this->proveedor('p', 'B70000001', 'Huerta'), $this->producto('a', 'Tomate Prueba', '@p', '@p', 'TOM-1', 2.10));

        $descarga = $this->pedirDescarga($preparacion, null);

        self::assertStringContainsString('No autenticado', $descarga['escrito']);
        self::assertStringNotContainsString('TOM-1', $descarga['escrito']);
    }

    /**
     * @group exportar
     * @group permisos
     * @comportamiento Sin el permiso de ver proveedores, la descarga no escribe nada: vuelve a la pantalla.
     */
    public function test_sinPermisoLaDescargaNoDaFichero(): void
    {
        $preparacion = array_merge($this->proveedor('p', 'B70000001', 'Huerta'), $this->producto('a', 'Tomate Prueba', '@p', '@p', 'TOM-1', 2.10));

        $descarga = $this->pedirDescarga($preparacion, self::SIN_PERMISOS);

        $this->sinAvisos($descarga);
        self::assertSame('', $descarga['escrito']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group exportar
     * @group defecto
     * @group medio
     *
     * @que-ocurre-hoy Los productos de un proveedor no se pueden descargar.
     * @que-deberia-ocurrir Que un proveedor con 500 productos descargue su CSV entero con el límite de memoria
     *   de 128 MB de los servidores, sin error.
     * @por-que-ocurre La descarga es nueva; ya ha pasado otras veces al presentar muchos datos (`RD-2026-031`).
     * @como-deberia-funcionar Escribir cada línea según se compone.
     */
    public function test_conMuchosProductosLaDescargaTerminaConElLimiteDeMemoria(): void
    {
        $numeros = '(SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)';
        $preparacion = array_merge(
            $this->proveedor('p', 'B70000001', 'Huerta'),
            ["INSERT INTO articulos (articulo_name, estado, fecha_creado, ultimoCoste, tipo, iva, idProveedor, costepromedio, beneficio) SELECT CONCAT('Exportar muchos ', a.n * 100 + b.n * 10 + c.n), 'Activo', '2020-01-01', 1, 'unidad', 21, @p, 1, 0 FROM $numeros a, $numeros b, (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4) c",
             "INSERT INTO articulosPrecios (idArticulo, pvpCiva, pvpSiva, idTienda) SELECT idArticulo, 1.21, 1, {$this->idTienda} FROM articulos WHERE articulo_name LIKE 'Exportar muchos %'",
             "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado) SELECT idArticulo, @p, CONCAT('R-', idArticulo), 1, '2031-01-01', 'Activo' FROM articulos WHERE articulo_name LIKE 'Exportar muchos %'"],
        );

        $descarga = $this->pedirDescarga($preparacion, self::CON_PERMISOS, '128M');
        $lineas = explode("\n", rtrim($descarga['escrito'], "\n"));

        self::assertStringNotContainsString('Allowed memory size', $descarga['errores']);
        self::assertCount(501, $lineas);
    }
}
