<?php
/**
 * La comprobación del vigente por lotes: el catálogo se recorre en varias peticiones, cada una con
 * sus productos, sobre un contexto de operación que se fija al empezar y viaja a las siguientes con
 * su resumen; al terminar, los lotes se componen en una sola composición, que es la que se pinta y
 * se descarga. Y cada petición del bucle pide su acción en la vista del listado.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModReorganizacion\Comprobacion;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\DespachoTareas;
use TPVFox\Test\Siembra\EscenarioComprobacionStock;
use TPVFox\Test\Siembra\Siembra;

final class ComprobacionStockLotesIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private const PROVEEDOR_DE_CIERRE = 112;
    private const RUTA_TAREAS = RUTA_TPVFOX . '/modulos/mod_reorganizacion/tareas.php';
    private const VISTA = 'ListadoReorganizar.php';

    private Siembra $siembra;
    private EscenarioComprobacionStock $escenario;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION ??= [];
        $this->siembra = new Siembra($this->db);
        $this->escenario = $this->nuevoEscenario($this->siembra);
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

    /** Las filas indexadas por producto, para comparar dos resultados sin depender del orden. */
    private function porProducto(array $filas): array
    {
        $indice = [];
        foreach ($filas as $fila) {
            $indice[$fila['idArticulo']] = $fila;
        }
        ksort($indice);
        return $indice;
    }

    /** Siembra varios productos que bajan de cero y uno que no, y devuelve sus identificadores. */
    private function sembrarVarios(): array
    {
        return [
            $this->escenario->E05()['idArticulo'],
            $this->escenario->E07()['idArticulo'],
            $this->escenario->E10()['idArticulo'],
            $this->escenario->E20()['idArticulo'],
            $this->escenario->E56(self::PROVEEDOR_DE_CIERRE)['idArticulo'],
        ];
    }

    /**
     * @comportamiento El catálogo repartido en lotes da las mismas filas, con los mismos valores, que
     *   el catálogo de una vez: el resultado de cada producto solo depende de sus movimientos.
     */
    public function test_T1_laUnionDeLosLotesEsElCatalogoDeUnaVez(): void
    {
        $ids = $this->sembrarVarios();
        $extraccion = new \ClaseComprobacionStockExtraccion();

        $deUnaVez = $this->porProducto(array_filter(
            $extraccion->extraer($this->contexto()),
            fn ($fila) => in_array($fila['idArticulo'], $ids, true)
        ));
        $porLotes = $this->porProducto(array_merge(
            $extraccion->extraer($this->contexto(), false, array_slice($ids, 0, 2)),
            $extraccion->extraer($this->contexto(), false, array_slice($ids, 2))
        ));

        self::assertNotEmpty($deUnaVez);
        self::assertSame($deUnaVez, $porLotes);
    }

    /** @comportamiento Un lote solo devuelve productos suyos, y de ellos solo los que bajan de cero. */
    public function test_T2_unLoteSoloDevuelveSusProductosQueBajanDeCero(): void
    {
        $ids = $this->sembrarVarios();
        $sostenido = $ids[2];

        $resultado = (new \ClaseComprobacionStockExtraccion())->extraer($this->contexto(), false, [$ids[0], $sostenido]);

        self::assertSame([$ids[0]], array_column($resultado, 'idArticulo'));
    }

    /** @comportamiento Una venta posterior a la fecha de corte no entra en el lote. */
    public function test_T3_unMovimientoPosteriorAlCorteNoEntra(): void
    {
        $id = $this->escenario->E10()['idArticulo'];
        $this->siembra->ventaTicket($id, 100.0, $this->ano() . '-07-01');

        $resultado = (new \ClaseComprobacionStockExtraccion())->extraer($this->contexto(), false, [$id]);

        self::assertSame([], $resultado);
    }

    /**
     * @comportamiento La columna de incidencia de un producto es la misma pidiendo al detector solo
     *   los productos del lote que bajan de cero que pidiéndole el catálogo entero.
     */
    public function test_T4_laIncidenciaEsLaMismaPidiendoSoloLosNegativosDelLote(): void
    {
        $ids = $this->sembrarVarios();
        $extraccion = new \ClaseComprobacionStockExtraccion();

        $deUnaVez = $this->porProducto(array_filter(
            $extraccion->extraer($this->contexto()),
            fn ($fila) => in_array($fila['idArticulo'], $ids, true)
        ));
        $enLote = $this->porProducto($extraccion->extraer($this->contexto(), false, $ids));

        self::assertSame(array_column($deUnaVez, 'tipoIncidencia', 'idArticulo'), array_column($enLote, 'tipoIncidencia', 'idArticulo'));
    }

    /**
     * @comportamiento El contexto vuelve del navegador con el resumen que salió: igual, se reconoce;
     *   alterado en un umbral o en la fecha de corte, o sin resumen, se rechaza antes de leer.
     */
    public function test_T5_elContextoQueVuelveSeReconoceOSeRechaza(): void
    {
        $_SESSION['tiendaTpv'] = ['ano' => $this->ano(), 'idTienda' => (string) $this->siembra->tiendaPorDefecto()];
        $contexto = new \ClaseComprobacionStockContexto();
        $operacion = $this->contexto();
        $resumen = $contexto->resumenDeContexto($operacion);

        self::assertFalse($contexto->reanudar(['fechaCorte' => $this->ano() . '-07-30'] + $operacion, $resumen)['ok']);
        self::assertFalse($contexto->reanudar(['umbralMagnitud' => 9.0] + $operacion, $resumen)['ok']);
        self::assertFalse($contexto->reanudar($operacion, '')['ok']);

        $reanudado = $contexto->reanudar($operacion, $resumen);
        $contexto->cerrar();
        self::assertTrue($reanudado['ok']);
        self::assertSame($operacion['fechaCorte'], $reanudado['fechaCorte']);
    }

    /** @comportamiento Un contexto de otro ejercicio o de otra tienda que la sesión se rechaza. */
    public function test_T6_unContextoDeOtroEjercicioOTiendaQueLaSesionSeRechaza(): void
    {
        $_SESSION['tiendaTpv'] = ['ano' => $this->anoAnterior(), 'idTienda' => (string) $this->siembra->tiendaPorDefecto()];
        $contexto = new \ClaseComprobacionStockContexto();
        $operacion = $this->contexto();

        self::assertFalse($contexto->reanudar($operacion, $contexto->resumenDeContexto($operacion))['ok']);
    }

    /**
     * @comportamiento Los lotes se componen solo si cada uno vuelve con su resumen; un lote con una
     *   fila cambiada en el camino no se compone.
     */
    public function test_T7_losLotesSeComponenSoloSiVuelvenComoSalieron(): void
    {
        $ids = $this->sembrarVarios();
        $contexto = new \ClaseComprobacionStockContexto();
        $emision = new \ClaseComprobacionStockEmision();
        $operacion = $this->contexto();
        $resumen = $contexto->resumenDeContexto($operacion);
        $filas = (new \ClaseComprobacionStockExtraccion())->extraer($operacion, false, $ids);
        $lote = ['filas' => $filas, 'resumen' => $emision->resumenDeLote($resumen, $filas)];

        $admitidos = $emision->lotesAdmisibles($resumen, [$lote]);
        self::assertTrue($admitidos['ok']);
        self::assertSame($filas, $admitidos['filas']);

        $alterado = $lote;
        $alterado['filas'][0]['minimoAlcanzado'] = -999.0;
        self::assertFalse($emision->lotesAdmisibles($resumen, [$alterado])['ok']);
        self::assertFalse($emision->lotesAdmisibles($resumen, [['filas' => $filas]])['ok']);
    }

    /**
     * @comportamiento Sin la acción de la vista del listado, cada petición de la Comprobación se
     *   rechaza: empezar y los lotes del vigente sin «ComprobarExistencias», admitir sin
     *   «AdmitirComprobacion», y descargar sin «ExportarComprobacion».
     */
    public function test_T8_cadaPeticionPideSuAccionEnLaVistaDelListado(): void
    {
        $sinNinguna = $this->sesion([['ComprobarExistencias', 0], ['AdmitirComprobacion', 0], ['ExportarComprobacion', 0]]);

        foreach (['iniciarComprobacionStockVigente', 'loteComprobacionStockVigente', 'componerComprobacionStockVigente', 'admitirComprobacionStock', 'exportarComprobacionStockXML', 'exportarInformeComprobacionStock'] as $pulsado) {
            $respuesta = DespachoTareas::invocar(self::RUTA_TAREAS, $this->db, ['pulsado' => $pulsado], $sinNinguna);
            self::assertIsArray($respuesta, $pulsado);
            self::assertFalse($respuesta['ok'], $pulsado);
            self::assertStringContainsString('permiso', $respuesta['motivo'], $pulsado);
        }
    }

    /** @comportamiento Con la acción, empezar el vigente devuelve el contexto, su resumen y los lotes. */
    public function test_T9_empezarDevuelveElContextoSuResumenYLosLotes(): void
    {
        $this->sembrarVarios();
        $_SESSION['tiendaTpv'] = ['ano' => $this->ano(), 'idTienda' => (string) $this->siembra->tiendaPorDefecto(), 'razonsocial' => 'Pruebas'];
        $sesion = $this->sesion([['ComprobarExistencias', 1]]);

        $respuesta = DespachoTareas::invocar(self::RUTA_TAREAS, $this->db, ['pulsado' => 'iniciarComprobacionStockVigente'], $sesion);

        self::assertTrue($respuesta['ok'], $respuesta['motivo'] ?? '');
        self::assertSame(
            (new \ClaseComprobacionStockContexto())->resumenDeContexto($respuesta['contexto']),
            $respuesta['resumen']
        );
        self::assertNotEmpty($respuesta['lotes']);
        foreach ($respuesta['lotes'] as $lote) {
            self::assertLessThanOrEqual(500, count($lote));
        }
    }

    /**
     * La sesión de un usuario nuevo con las acciones de la vista del listado que fije el caso.
     *
     * @param list<array{0:string,1:int}> $acciones acción y valor
     */
    private function sesion(array $acciones): array
    {
        require_once RUTA_TPVFOX . '/clases/ClasePermisos.php';
        $nombre = 'prueba_comprobar_' . bin2hex(random_bytes(3));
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
