<?php

/**
 * Las órdenes de contar desde un pedido de compras (`modulos/mod_compras/tareas.php`, `TQB/CC-2026-012`): «Contar» crea la
 * hoja del pedido, la pregunta de los productos de peso a 0 los ofrece y la hoja de 0 se crea y se aplica según los
 * permisos de la hoja de conteo y de regularizar. Sin el permiso de crear hojas, ninguna orden hace nada.
 *
 * Cada petición se ejecuta en un PHP aparte, desde la carpeta del módulo, con la sesión del usuario de pruebas, en una
 * transacción sobre su conexión que nunca se confirma; lo que necesita se siembra en ella.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModCompras;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class TareasContarPedidoIntegracionTest extends CasoIntegracion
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

    /** @comportamiento Con el permiso de crear hojas, «Contar» crea la hoja del pedido con su producto. */
    public function test_contarCreaLaHojaDelPedido(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'contarPedido', 'idPedido' => ':ped1', 'idTemporal' => '0'], $this->pedidoConUnProductoDePeso(), true, false);

        self::assertTrue($peticion['respuesta']['ok'] ?? false, json_encode($peticion['respuesta']));
        self::assertTrue($peticion['respuesta']['creada']);
        self::assertSame(1, $peticion['hojas']);
    }

    /** @comportamiento Sin el permiso de crear hojas la orden del estado no da nada ni lista personas (`TQB/CC-2026-039`). */
    public function test_laOrdenDelEstadoNoDaNadaSinElPermiso(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'estadoContarPedido', 'idPedido' => ':ped1', 'idTemporal' => '0'], $this->pedidoConUnProductoDePeso(), false, false);

        self::assertStringContainsString('permiso', $peticion['respuesta']['error'] ?? '');
        self::assertArrayNotHasKey('personas', $peticion['respuesta']);
        self::assertArrayNotHasKey('hoja', $peticion['respuesta']);
    }

    /** @comportamiento Con el permiso, la orden del estado da la hoja abierta del pedido —ninguna, antes de contar— y las personas elegibles. */
    public function test_laOrdenDelEstadoDaLaHojaYLasPersonas(): void
    {
        $preparacion = array_merge($this->pedidoConUnProductoDePeso(), $this->personaQuePuedeContar());
        $sin = $this->ejecutar(['pulsado' => 'estadoContarPedido', 'idPedido' => ':ped1', 'idTemporal' => '0'], $preparacion, true, false);

        self::assertTrue($sin['respuesta']['ok'] ?? false, json_encode($sin['respuesta']));
        self::assertNull($sin['respuesta']['hoja']);
        self::assertContains('Marta', array_column($sin['respuesta']['personas'], 'nombre'));
        self::assertSame(0, $sin['hojas'], 'Consultar no crea la hoja');
    }

    /** @comportamiento «Contar» con un responsable lo deja en la incidencia de la hoja; sin él, sin asignar. */
    public function test_contarConResponsableLoPasaALaIncidencia(): void
    {
        $preparacion = array_merge($this->pedidoConUnProductoDePeso(), $this->personaQuePuedeContar());
        $con = $this->ejecutar(['pulsado' => 'contarPedido', 'idPedido' => ':ped1', 'idTemporal' => '0', 'responsable' => ':u1'], $preparacion, true, false);
        $sin = $this->ejecutar(['pulsado' => 'contarPedido', 'idPedido' => ':ped1', 'idTemporal' => '0'], $preparacion, true, false);

        self::assertTrue($con['respuesta']['ok'] ?? false, json_encode($con['respuesta']));
        self::assertSame([(int) $con['ids'][':u1']], $con['responsables']);
        self::assertSame([0], $sin['responsables'], 'Sin asignar');
    }

    /** @comportamiento Los rechazos de las órdenes del conteo —sin permiso, o el motivo de la hoja— llegan con el formato de aviso del programa. */
    public function test_losRechazosDelConteoLleganComoAviso(): void
    {
        $preparacion = $this->pedidoConUnProductoDePeso();
        $sinPermiso = [];
        foreach (['contarPedido', 'estadoContarPedido', 'actualizarConteoPedido', 'hojaDeCeros'] as $orden) {
            $sinPermiso[$orden] = $this->ejecutar(['pulsado' => $orden, 'idPedido' => ':ped1', 'idTemporal' => '0', 'productos' => [':a1']], $preparacion, false, false);
        }
        $noExiste = $this->ejecutar(['pulsado' => 'estadoContarPedido', 'idPedido' => '999999999', 'idTemporal' => '0'], $preparacion, true, false);

        foreach ($sinPermiso as $orden => $peticion) {
            self::assertStringContainsString('<div class="alert alert-warning">', (string) ($peticion['respuesta']['error'] ?? ''), $orden);
            self::assertStringContainsString('No tiene permiso para crear hojas de conteo.', (string) ($peticion['respuesta']['error'] ?? ''), $orden);
        }
        self::assertStringContainsString('<div class="alert alert-warning">', (string) ($noExiste['respuesta']['error'] ?? ''));
        self::assertStringContainsString('No existe el pedido.', (string) ($noExiste['respuesta']['error'] ?? ''));
    }

    /** @comportamiento Las órdenes del conteo devuelven la ventana compuesta: elegir un pedido, quién se encarga, la pregunta de los 0 y lo que pasó al crear su hoja. */
    public function test_lasOrdenesDelConteoDevuelvenLaVentana(): void
    {
        $preparacion = array_merge($this->pedidoConUnProductoDePeso(), $this->personaQuePuedeContar());
        $sinPedido = $this->ejecutar(['pulsado' => 'estadoContarPedido', 'idPedido' => '0', 'idTemporal' => '0'], $preparacion, true, false);
        $estado = $this->ejecutar(['pulsado' => 'estadoContarPedido', 'idPedido' => ':ped1', 'idTemporal' => '0'], $preparacion, true, false);
        $pregunta = $this->ejecutar(['pulsado' => 'productosA0', 'idPedido' => ':ped1'], $preparacion, true, false);
        $ceros = $this->ejecutar(['pulsado' => 'hojaDeCeros', 'idPedido' => ':ped1', 'productos' => [':a1']], $preparacion, true, true);

        self::assertStringContainsString('seleccionar un pedido', (string) ($sinPedido['respuesta']['html'] ?? ''), json_encode($sinPedido['respuesta']));
        self::assertStringContainsString('Crear la hoja', (string) ($estado['respuesta']['html'] ?? ''));
        self::assertStringContainsString('Marta', (string) ($estado['respuesta']['html'] ?? ''));
        self::assertStringContainsString('Manzana de peso', (string) ($pregunta['respuesta']['html'] ?? ''));
        self::assertStringContainsString('Se ha creado la hoja', (string) ($ceros['respuesta']['html'] ?? ''), json_encode($ceros['respuesta']));
    }

    /** @return list<string> Una persona activa con el permiso de contar las hojas. */
    private function personaQuePuedeContar(): array
    {
        return [
            "INSERT INTO usuarios (username, password, fecha, group_id, estado, nombre) VALUES ('marta', 'sin-uso', '2020-01-01', 1, 'Activo', 'Marta')",
            "INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (:u1, 'mod_producto', 'hojaConteo.php', 'Contar', 1)",
        ];
    }

    /** @comportamiento Sin el permiso de crear hojas ninguna orden hace nada. */
    public function test_sinElPermisoNingunaOrdenHaceNada(): void
    {
        $contar = $this->ejecutar(['pulsado' => 'contarPedido', 'idPedido' => ':ped1', 'idTemporal' => '0'], $this->pedidoConUnProductoDePeso(), false, true);
        $ceros = $this->ejecutar(['pulsado' => 'hojaDeCeros', 'idPedido' => ':ped1', 'productos' => [':a1']], $this->pedidoConUnProductoDePeso(), false, true);
        $ofrece = $this->ejecutar(['pulsado' => 'productosA0', 'idPedido' => ':ped1'], $this->pedidoConUnProductoDePeso(), false, true);

        self::assertStringContainsString('permiso', $contar['respuesta']['error'] ?? '');
        self::assertStringContainsString('permiso', $ceros['respuesta']['error'] ?? '');
        self::assertSame([], $ofrece['respuesta']['productos']);
        self::assertSame([0, 0], [$contar['hojas'], $ceros['hojas']]);
        self::assertEquals(5.0, $ceros['stock']);
    }

    /** @comportamiento La pregunta ofrece los productos de peso del pedido con su stock. */
    public function test_laPreguntaOfreceLosProductosDePeso(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'productosA0', 'idPedido' => ':ped1'], $this->pedidoConUnProductoDePeso(), true, false);

        self::assertCount(1, $peticion['respuesta']['productos']);
        self::assertSame('Manzana de peso', $peticion['respuesta']['productos'][0]['nombre']);
        self::assertEquals(5.0, (float) $peticion['respuesta']['productos'][0]['stock']);
    }

    /** @comportamiento Con crear hojas y sin regularizar, la hoja de 0 queda registrada y el stock no cambia; con regularizar, se aplica. */
    public function test_laHojaDeCerosSoloAplicaConElPermisoDeRegularizar(): void
    {
        $sin = $this->ejecutar(['pulsado' => 'hojaDeCeros', 'idPedido' => ':ped1', 'productos' => [':a1']], $this->pedidoConUnProductoDePeso(), true, false);
        $con = $this->ejecutar(['pulsado' => 'hojaDeCeros', 'idPedido' => ':ped1', 'productos' => [':a1']], $this->pedidoConUnProductoDePeso(), true, true);

        self::assertTrue($sin['respuesta']['ok'] ?? false, json_encode($sin['respuesta']));
        self::assertSame([1, 0], [$sin['hojas'], $sin['respuesta']['aplicados']]);
        self::assertEquals(5.0, $sin['stock']);
        self::assertSame(1, $con['respuesta']['aplicados']);
        self::assertEquals(0.0, $con['stock']);
    }

    /** @return list<string> */
    private function pedidoConUnProductoDePeso(): array
    {
        return [
            "INSERT INTO proveedores (nombrecomercial, razonsocial, nif, direccion, fecha_creado, estado) VALUES ('Frutas compra', 'Frutas compra SL', 'X1', 'Sin direccion', NOW(), 'Activo')",
            "INSERT INTO articulos (iva, articulo_name, estado, fecha_creado, ultimoCoste, tipo) VALUES (4, 'Manzana de peso', 'Activo', NOW(), 2, 'peso')",
            'INSERT INTO articulosStocks (idArticulo, idTienda, stockOn, stockMin, stockMax) VALUES (:a1, :tienda, 5, 0, 0)',
            "INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (901, 0, '2026-02-03', :tienda, :usuario, :p1, 'Guardado', 10, 10.4)",
            "INSERT INTO pedprolinea (idpedpro, Numpedpro, idArticulo, cref, ref_prov, ccodbar, cdetalle, ncant, nunidades, costeSiva, iva, nfila, estadoLinea) VALUES (:ped1, 901, :a1, '1001', '', '', 'Manzana de peso', 5, 5, 2, 4, 1, 'Activo')",
        ];
    }

    /**
     * Ejecuta la petición en un PHP aparte, en una transacción que no se confirma, y devuelve su respuesta, las hojas
     * «De un pedido» que quedaron y el stock del producto sembrado. Los permisos de compras, concedidos; los de crear
     * hojas y regularizar, los que pida el caso.
     *
     * @param array<string, mixed> $formulario
     * @param list<string> $preparacion
     * @return array<string, mixed>
     */
    private function ejecutar(array $formulario, array $preparacion, bool $puedeCrear, bool $puedeRegularizar): array
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $this->idTienda, 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas'],
        ];
        $marcas = ['proveedores' => ':p', 'articulos' => ':a', 'pedprot' => ':ped', 'usuarios' => ':u'];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ' . var_export(dirname(RUTA_TPVFOX), true) . '; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_compras/tareas.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_compras', true) . ');'
            . ' $_POST = ["pulsado" => ""]; require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_compras\'");'
            . ' $BDTpv->query("UPDATE permisos SET permiso = ' . ($puedeCrear ? 1 : 0) . ' WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_producto\' AND vista = \'hojaConteo.php\' AND accion = \'Crear\'");'
            . ' $BDTpv->query("UPDATE permisos SET permiso = ' . ($puedeRegularizar ? 1 : 0) . ' WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_producto\' AND accion = \'regularizar\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $ids = [":usuario" => "' . $this->idUsuario . '", ":tienda" => "' . $this->idTienda . '"]; $cuentas = []; $marcas = ' . var_export($marcas, true) . ';'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(strtr($sql, $ids)); $id = $BDTpv->insert_id;'
            . ' if (preg_match("/^INSERT INTO (\\\\w+) /", $sql, $t) && isset($marcas[$t[1]])) { $cuentas[$t[1]] = ($cuentas[$t[1]] ?? 0) + 1; $ids[$marcas[$t[1]] . $cuentas[$t[1]]] = (string) $id; } }'
            . ' $_POST = json_decode(strtr(' . var_export((string) json_encode($formulario), true) . ', $ids), true);'
            . ' register_shutdown_function(function () use ($BDTpv, &$ids) { echo "\n@@DATOS@@" . json_encode(["ids" => $ids,'
            . ' "responsables" => array_map("intval", array_column($BDTpv->query("SELECT i.id_responsable FROM stocksRegularizaciont h JOIN modulo_incidenciat i ON i.id = h.idIncidencia WHERE h.tipoConteo = \'De un pedido\'")->fetch_all(MYSQLI_ASSOC), "id_responsable")),'
            . ' "hojas" => (int) $BDTpv->query("SELECT COUNT(*) FROM stocksRegularizaciont WHERE tipoConteo = \'De un pedido\'")->fetch_row()[0],'
            . ' "stock" => (float) ($BDTpv->query("SELECT stockOn FROM articulosStocks WHERE idArticulo = " . (int) ($ids[":a1"] ?? 0))->fetch_row()[0] ?? 0)], JSON_INVALID_UTF8_SUBSTITUTE); });'
            . ' include "tareas.php";';

        $errores = (string) tempnam(sys_get_temp_dir(), 'contar');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -d error_log=/dev/null -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        [$escrito, $estado] = array_pad(explode('@@DATOS@@', implode("\n", $salida), 2), 2, 'null');
        $estado = (json_decode($estado, true) ?? []) + ['ids' => [], 'hojas' => -1, 'stock' => -1.0, 'responsables' => []];
        $ejecucion = ['respuesta' => json_decode(trim($escrito), true), 'escrito' => $escrito, 'errores' => (string) file_get_contents($errores)] + $estado;
        unlink($errores);

        return $ejecucion;
    }
}
