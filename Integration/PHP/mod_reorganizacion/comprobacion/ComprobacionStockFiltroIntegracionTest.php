<?php
/**
 * La comprobación del vigente acotada a unas familias o a unos proveedores, elegidos antes de empezar:
 * qué productos entran —cada familia con sus subfamilias, cada proveedor con todos sus productos sea
 * cual sea el estado del vínculo, y dentro del tipo se suman—, que cada uno entre una sola vez, que el
 * filtro viaje igual en todos los lotes y que el resultado lo nombre sin cambiar lo que se emite al
 * otro ejercicio.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModReorganizacion\Comprobacion;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\DespachoTareas;
use TPVFox\Test\Siembra\Siembra;

final class ComprobacionStockFiltroIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private const PROVEEDOR_DE_CIERRE = 112;
    private const RUTA_TAREAS = RUTA_TPVFOX . '/modulos/mod_reorganizacion/tareas.php';
    private const VISTA = 'ListadoReorganizar.php';

    private Siembra $siembra;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION ??= [];
        $this->siembra = new Siembra($this->db);
        $this->incluirTPVFox('/modulos/mod_reorganizacion/clases/ClaseComprobacionStockExtraccion.php');
        $this->incluirTPVFox('/modulos/mod_reorganizacion/clases/ClaseComprobacionStockContexto.php');
        $this->incluirTPVFox('/modulos/mod_reorganizacion/clases/ClaseComprobacionStockEmision.php');
    }

    protected function tearDown(): void
    {
        unset($_SESSION['tiendaTpv']);
        parent::tearDown();
    }

    private function contexto(array $cambios = []): array
    {
        return array_merge([
            'ok' => true,
            'ano' => $this->ano(),
            'idTienda' => (string) $this->siembra->tiendaPorDefecto(),
            'momento' => $this->ano() . '-07-01T10:00:00+02:00',
            'fechaCorte' => $this->ano() . '-06-30',
            'ventanaDias' => 0,
            'umbralFraccionado' => 0.05,
            'umbralMagnitud' => 0.5,
            'umbralPorVenta' => 0.010,
            'timingVentanaDias' => 1,
            'proveedorCierre' => self::PROVEEDOR_DE_CIERRE,
            'familiasExcluidas' => [],
        ], $cambios);
    }

    /** Un producto que baja de cero en el ejercicio: vende sin haber recibido nada. */
    private function negativo(string $nombre, array $opciones = []): int
    {
        $id = $this->siembra->articulo($nombre, $opciones);
        $this->siembra->ventaTicket($id, 4.0, $this->ano() . '-02-01');
        return $id;
    }

    /** Una familia con una subfamilia y otra familia aparte, cada una con un producto que baja de cero. */
    private function familias(): array
    {
        $padre = $this->siembra->familia('Filtro padre');
        $hija = $this->siembra->familia('Filtro hija', $padre);
        $otra = $this->siembra->familia('Filtro otra');
        return [
            'padre' => $padre,
            'hija' => $hija,
            'otra' => $otra,
            'enPadre' => $this->negativo('En la familia', ['familia' => $padre]),
            'enHija' => $this->negativo('En la subfamilia', ['familia' => $hija]),
            'enOtra' => $this->negativo('En otra familia', ['familia' => $otra]),
        ];
    }

    private function iniciar(array $post): array
    {
        $_SESSION['tiendaTpv'] = ['ano' => $this->ano(), 'idTienda' => (string) $this->siembra->tiendaPorDefecto(), 'razonsocial' => 'Pruebas'];
        return DespachoTareas::invocar(
            self::RUTA_TAREAS,
            $this->db,
            ['pulsado' => 'iniciarComprobacionStockVigente'] + $post,
            $this->sesion([['ComprobarExistencias', 1]])
        );
    }

    /** Todos los productos repartidos en los lotes, en un solo arreglo. */
    private function productosDeLosLotes(array $respuesta): array
    {
        return array_merge([], ...$respuesta['lotes']);
    }

    private function filtroDeFamilia(int $idFamilia, string $nombre, int $productos): array
    {
        return ['tipo' => 'familia', 'ids' => [$idFamilia], 'nombres' => [$nombre], 'productos' => $productos];
    }

    /**
     * @comportamiento Con una familia elegida, los lotes traen los productos de la familia y de sus
     *   subfamilias, y ninguno más; el contexto nombra la familia y cuántos productos da.
     */
    public function test_T1_unaFamiliaTraeSusProductosYLosDeSusSubfamilias(): void
    {
        $f = $this->familias();

        $respuesta = $this->iniciar(['idsFamiliaFiltro' => (string) $f['padre']]);

        self::assertTrue($respuesta['ok'], $respuesta['motivo'] ?? '');
        $productos = $this->productosDeLosLotes($respuesta);
        sort($productos);
        self::assertSame([$f['enPadre'], $f['enHija']], $productos);
        self::assertSame($this->filtroDeFamilia($f['padre'], 'Filtro padre', 2), $respuesta['contexto']['filtroDeCatalogo']);
    }

    /**
     * @comportamiento Con un proveedor elegido, entran todos los productos vinculados a él, con el
     *   vínculo activo o de baja; el producto sin ningún proveedor no entra.
     */
    public function test_T2_unProveedorTraeSusProductosSeaCualSeaElEstadoDelVinculo(): void
    {
        $proveedor = $this->siembra->proveedor('Proveedor del filtro');
        $activo = $this->negativo('Vínculo activo');
        $deBaja = $this->negativo('Vínculo de baja');
        $sinProveedor = $this->negativo('Sin proveedor');
        $this->siembra->articuloProveedor($activo, $proveedor, 1.0);
        $this->siembra->articuloProveedor($deBaja, $proveedor, 1.0, ['estado' => 'Baja']);

        $respuesta = $this->iniciar(['idsProveedorFiltro' => (string) $proveedor]);

        self::assertTrue($respuesta['ok'], $respuesta['motivo'] ?? '');
        $productos = $this->productosDeLosLotes($respuesta);
        sort($productos);
        self::assertSame([$activo, $deBaja], $productos);
        self::assertNotContains($sinProveedor, $productos);
        self::assertSame(['tipo' => 'proveedor', 'ids' => [$proveedor], 'nombres' => ['Proveedor del filtro'], 'productos' => 2], $respuesta['contexto']['filtroDeCatalogo']);
    }

    /** @comportamiento Un producto que está en la familia y en una subfamilia suya sale una sola vez. */
    public function test_T3_unProductoQueCumpleElFiltroPorDosCaminosSaleUnaVez(): void
    {
        $f = $this->familias();
        $this->db->query("INSERT INTO articulosFamilias (idArticulo, idFamilia) VALUES ({$f['enPadre']}, {$f['hija']})");

        $respuesta = $this->iniciar(['idsFamiliaFiltro' => (string) $f['padre']]);

        self::assertTrue($respuesta['ok'], $respuesta['motivo'] ?? '');
        $productos = $this->productosDeLosLotes($respuesta);
        self::assertSame(count($productos), count(array_unique($productos)));
        self::assertSame(2, $respuesta['contexto']['filtroDeCatalogo']['productos']);
    }

    /**
     * @comportamiento Familias y proveedores a la vez, o una familia o un proveedor que no existe
     *   entre los elegidos, se rechazan sin empezar: la comprobación no devuelve contexto ni lotes.
     */
    public function test_T4_dosFiltrosAlaVezOUnoQueNoExisteSeRechazan(): void
    {
        $f = $this->familias();
        $proveedor = $this->siembra->proveedor('Proveedor del filtro');

        foreach ([
            ['idsFamiliaFiltro' => (string) $f['padre'], 'idsProveedorFiltro' => (string) $proveedor],
            ['idsFamiliaFiltro' => $f['padre'] . ',999999'],
            ['idsProveedorFiltro' => $proveedor . ',999999'],
        ] as $post) {
            $respuesta = $this->iniciar($post);
            self::assertFalse($respuesta['ok'], json_encode($post));
            self::assertArrayNotHasKey('lotes', $respuesta);
        }
    }

    /** @comportamiento Cada producto filtrado da la misma fila con el filtro que sin él. */
    public function test_T5_unProductoFiltradoDaLaMismaFilaQueSinFiltro(): void
    {
        $f = $this->familias();
        $ids = [$f['enPadre'], $f['enHija']];
        $extraccion = new \ClaseComprobacionStockExtraccion();
        $filtrado = $this->contexto(['filtroDeCatalogo' => $this->filtroDeFamilia($f['padre'], 'Filtro padre', 2)]);

        $conFiltro = $extraccion->extraer($filtrado, false, $ids);
        $sinFiltro = $extraccion->extraer($this->contexto(), false, $ids);

        self::assertCount(2, $conFiltro);
        self::assertSame($sinFiltro, $conFiltro);
    }

    /** @comportamiento Un lote que trae un producto de fuera del filtro no lo lee. */
    public function test_T6_unLoteConUnProductoDeFueraDelFiltroNoLoLee(): void
    {
        $f = $this->familias();
        $filtrado = $this->contexto(['filtroDeCatalogo' => $this->filtroDeFamilia($f['padre'], 'Filtro padre', 2)]);

        $resultado = (new \ClaseComprobacionStockExtraccion())->extraer($filtrado, false, [$f['enPadre'], $f['enOtra']]);

        self::assertSame([$f['enPadre']], array_column($resultado, 'idArticulo'));
    }

    /** @comportamiento Un contexto que vuelve con otro filtro que el que salió se rechaza antes de leer. */
    public function test_T7_unContextoConElFiltroCambiadoSeRechaza(): void
    {
        $f = $this->familias();
        $_SESSION['tiendaTpv'] = ['ano' => $this->ano(), 'idTienda' => (string) $this->siembra->tiendaPorDefecto()];
        $contexto = new \ClaseComprobacionStockContexto();
        $filtrado = $this->contexto(['filtroDeCatalogo' => $this->filtroDeFamilia($f['padre'], 'Filtro padre', 2)]);
        $resumen = $contexto->resumenDeContexto($filtrado);

        $cambiado = ['filtroDeCatalogo' => $this->filtroDeFamilia($f['otra'], 'Filtro otra', 1)] + $filtrado;
        $sinFiltro = $filtrado;
        unset($sinFiltro['filtroDeCatalogo']);

        self::assertFalse($contexto->reanudar($cambiado, $resumen)['ok']);
        self::assertFalse($contexto->reanudar($sinFiltro, $resumen)['ok']);
        $reanudado = $contexto->reanudar($filtrado, $resumen);
        $contexto->cerrar();
        self::assertTrue($reanudado['ok']);
    }

    /**
     * @comportamiento El resultado compuesto nombra el filtro con su número de productos; sin filtro,
     *   la cabecera no lo menciona.
     */
    public function test_T8_laCabeceraDelResultadoNombraElFiltro(): void
    {
        $f = $this->familias();
        $filtrado = $this->contexto(['filtroDeCatalogo' => $this->filtroDeFamilia($f['padre'], 'Filtro padre', 2)]);

        $conFiltro = $this->componer($filtrado, [$f['enPadre'], $f['enHija']]);
        $sinFiltro = $this->componer($this->contexto(), [$f['enPadre'], $f['enHija']]);

        self::assertTrue($conFiltro['ok'], $conFiltro['motivo'] ?? '');
        self::assertStringContainsString('Filtro padre', $conFiltro['html']);
        self::assertStringContainsString('2 productos', $conFiltro['html']);
        self::assertTrue($sinFiltro['ok'], $sinFiltro['motivo'] ?? '');
        self::assertStringNotContainsString('Filtro padre', $sinFiltro['html']);
    }

    /**
     * @comportamiento Lo que se emite al otro ejercicio no cambia de formato con el filtro: el contexto
     *   de cálculo de la composición lleva los mismos campos con filtro que sin él, y el conjunto de
     *   productos emitidos es lo que declara que el resultado es parcial.
     */
    public function test_T9_elContextoEmitidoTieneLosMismosCamposConFiltroQueSinEl(): void
    {
        $f = $this->familias();
        $ids = [$f['enPadre'], $f['enHija']];
        $filtrado = $this->contexto(['filtroDeCatalogo' => $this->filtroDeFamilia($f['padre'], 'Filtro padre', 2)]);
        $_SESSION['usuarioTpv'] = ['id' => 1];
        $emision = new \ClaseComprobacionStockEmision();
        $filas = (new \ClaseComprobacionStockExtraccion())->extraer($filtrado, false, $ids);

        $conFiltro = $emision->componer($filas, $filtrado, false, $ids);
        $sinFiltro = $emision->componer($filas, $this->contexto(), false, $ids);
        unset($_SESSION['usuarioTpv']);

        self::assertSame(array_keys($sinFiltro['contexto']), array_keys($conFiltro['contexto']));
        self::assertSame($ids, $conFiltro['contexto']['filtro']);
    }

    /**
     * @comportamiento Con dos familias elegidas, entran los productos de las dos —con sus subfamilias—,
     *   cada uno una vez, y el contexto las nombra en orden de identificador.
     */
    public function test_T10_dosFamiliasSeSuman(): void
    {
        $f = $this->familias();
        $sinFamilia = $this->negativo('Sin familia');

        $respuesta = $this->iniciar(['idsFamiliaFiltro' => $f['otra'] . ',' . $f['padre'] . ',' . $f['padre']]);

        self::assertTrue($respuesta['ok'], $respuesta['motivo'] ?? '');
        $productos = $this->productosDeLosLotes($respuesta);
        sort($productos);
        self::assertSame([$f['enPadre'], $f['enHija'], $f['enOtra']], $productos);
        self::assertNotContains($sinFamilia, $productos);
        self::assertSame(
            ['tipo' => 'familia', 'ids' => [$f['padre'], $f['otra']], 'nombres' => ['Filtro padre', 'Filtro otra'], 'productos' => 3],
            $respuesta['contexto']['filtroDeCatalogo']
        );
    }

    /**
     * @comportamiento Con dos proveedores elegidos, entran los productos de los dos, y el que es de los
     *   dos sale una vez.
     */
    public function test_T11_dosProveedoresSeSumanYElProductoComunSaleUnaVez(): void
    {
        $uno = $this->siembra->proveedor('Proveedor uno');
        $dos = $this->siembra->proveedor('Proveedor dos');
        $deUno = $this->negativo('De uno');
        $deDos = $this->negativo('De dos');
        $deLosDos = $this->negativo('De los dos');
        $this->siembra->articuloProveedor($deUno, $uno, 1.0);
        $this->siembra->articuloProveedor($deDos, $dos, 1.0);
        $this->siembra->articuloProveedor($deLosDos, $uno, 1.0);
        $this->siembra->articuloProveedor($deLosDos, $dos, 1.0, ['estado' => 'Baja']);

        $respuesta = $this->iniciar(['idsProveedorFiltro' => $uno . ',' . $dos]);

        self::assertTrue($respuesta['ok'], $respuesta['motivo'] ?? '');
        $productos = $this->productosDeLosLotes($respuesta);
        sort($productos);
        self::assertSame([$deUno, $deDos, $deLosDos], $productos);
        self::assertSame(3, $respuesta['contexto']['filtroDeCatalogo']['productos']);
    }

    /** @comportamiento Con varias familias, la cabecera las nombra todas con el número de productos. */
    public function test_T12_laCabeceraNombraVariasFamilias(): void
    {
        $f = $this->familias();
        $filtrado = $this->contexto(['filtroDeCatalogo' => ['tipo' => 'familia', 'ids' => [$f['padre'], $f['otra']], 'nombres' => ['Filtro padre', 'Filtro otra'], 'productos' => 3]]);

        $respuesta = $this->componer($filtrado, [$f['enPadre'], $f['enHija'], $f['enOtra']]);

        self::assertTrue($respuesta['ok'], $respuesta['motivo'] ?? '');
        self::assertStringContainsString('Familias Filtro padre, Filtro otra (3 productos)', $respuesta['html']);
    }

    /** Compone, por la tarea, un único lote con los productos indicados y el contexto dado. */
    private function componer(array $operacion, array $ids): array
    {
        $_SESSION['tiendaTpv'] = ['ano' => $this->ano(), 'idTienda' => (string) $this->siembra->tiendaPorDefecto(), 'razonsocial' => 'Pruebas'];
        $resumen = (new \ClaseComprobacionStockContexto())->resumenDeContexto($operacion);
        $filas = (new \ClaseComprobacionStockExtraccion())->extraer($operacion, false, $ids);
        $lote = ['filas' => $filas, 'resumen' => (new \ClaseComprobacionStockEmision())->resumenDeLote($resumen, $filas)];

        return DespachoTareas::invocar(self::RUTA_TAREAS, $this->db, [
            'pulsado' => 'componerComprobacionStockVigente',
            'contexto' => json_encode($operacion),
            'resumen' => $resumen,
            'lotes' => json_encode([$lote]),
        ], $this->sesion([['ComprobarExistencias', 1]]));
    }

    /**
     * La sesión de un usuario nuevo con las acciones de la vista del listado que fije el caso.
     *
     * @param list<array{0:string,1:int}> $acciones acción y valor
     */
    private function sesion(array $acciones): array
    {
        require_once RUTA_TPVFOX . '/clases/ClasePermisos.php';
        $nombre = 'prueba_filtro_' . bin2hex(random_bytes(3));
        $this->db->query("INSERT INTO usuarios (username, password, fecha, group_id, estado, nombre) VALUES ('$nombre', MD5('x'), CURDATE(), 1, 'activo', 'Prueba')");
        $usuario = ['id' => (int) $this->db->insert_id, 'group_id' => 1];

        new \ClasePermisos($usuario, $this->db);
        foreach ($acciones as [$accion, $valor]) {
            $this->db->query("DELETE FROM permisos WHERE idUsuario = {$usuario['id']} AND modulo = 'mod_reorganizacion' AND vista = '" . self::VISTA . "' AND accion = '$accion'");
            $this->db->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES ({$usuario['id']}, 'mod_reorganizacion', '" . self::VISTA . "', '$accion', $valor)");
        }

        return ['ClasePermisos' => new \ClasePermisos($usuario, $this->db), 'Usuario' => $usuario, 'Tienda' => ['idTienda' => $this->siembra->tiendaPorDefecto()]];
    }
}
