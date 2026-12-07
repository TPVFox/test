<?php
/**
 * Las lecturas de la hoja de conteo que usan sus pantallas (`TQB/CC-2026-059`, parte 1): si la base falla, devuelven
 * el aviso fijo, ya compuesto, y dejan el detalle en el registro de PHP.
 *
 * El fallo se simula con una clase que falla al leer una tabla: la de la lectura del caso. Cada caso corre en un
 * proceso aparte, dentro de una transacción que se deshace.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class LecturasHojaConteoIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private const AVISO = '<div class="alert alert-danger"><strong>danger </strong><br/> No se pudieron leer las hojas de conteo.</div>';

    private Siembra $siembra;
    private int $tienda;
    private int $usuario;
    private int $articulo;
    private string $registro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
        $this->articulo = $this->siembra->articulo('Costilla', ['iva' => 10]);
        $this->registro = (string) tempnam(sys_get_temp_dir(), 'lecturas');
        ini_set('error_log', $this->registro);
    }

    protected function tearDown(): void
    {
        unlink($this->registro);
        parent::tearDown();
    }

    /** La clase, que falla al leer la tabla que se le diga. */
    private function hojasQueFallanAlLeer(): \ClaseHojasConteo
    {
        return new class extends \ClaseHojasConteo {
            public string $falla = '';

            public function consulta($sql, $params = [])
            {
                if ($this->falla !== '' && str_contains($sql, $this->falla)) {
                    throw new \mysqli_sql_exception('Fallo de prueba al leer ' . $this->falla);
                }

                return parent::consulta($sql, $params);
            }
        };
    }

    /** @return array<string, array{0:string, 1:string}> la lectura y la tabla que falla */
    public static function lecturas(): array
    {
        return [
            'hoja' => ['hoja', 'stocksRegularizaciont'],
            'productos' => ['productos', 'stocksRegularizacion'],
            'tieneAplicados' => ['tieneAplicados', 'stocksRegularizacion'],
            'hojas' => ['hojas', 'stocksRegularizaciont'],
            'contarHojas' => ['contarHojas', 'stocksRegularizaciont'],
            'aplicadosDeLaLista' => ['aplicadosDeLaLista', 'stocksRegularizacion'],
            'contarAplicadosDeLaLista' => ['contarAplicadosDeLaLista', 'stocksRegularizacion'],
            'temporalDelAplicado' => ['temporalDelAplicado', 'stocksRegularizacion'],
            'conteosDelProducto' => ['conteosDelProducto', 'stocksRegularizacion'],
            'aplicadosDelProducto' => ['aplicadosDelProducto', 'stocksRegularizacion'],
            'causasParaDocumentar' => ['causasParaDocumentar', 'proveedores'],
            // Las dos lecturas que salen de las pantallas en la parte 4
            'hojasAbiertas' => ['hojasAbiertas', 'stocksRegularizaciont'],
            'horaServidor' => ['horaServidor', 'NOW()'],
        ];
    }

    /**
     * @dataProvider lecturas
     * @comportamiento Una lectura de las pantallas de la hoja que no puede leer la base devuelve el aviso fijo, ya
     *   compuesto, y deja el detalle en el registro.
     */
    public function test_unaLecturaQueFallaDaElAvisoFijoYQuedaEnElRegistro(string $lectura, string $tabla): void
    {
        $creada = (new \ClaseHojasConteo())->crear($this->tienda, $this->usuario, [$this->articulo]);
        self::assertTrue($creada['ok'] ?? false, json_encode($creada));
        $argumentos = [
            'hoja' => [(int) $creada['id']],
            'productos' => [(int) $creada['id']],
            'tieneAplicados' => [(int) $creada['id']],
            'temporalDelAplicado' => [1],
            'conteosDelProducto' => [$this->articulo, $this->tienda, '2026-01-01 00:00:00', '2026-12-31 23:59:59'],
            'aplicadosDelProducto' => [$this->articulo, $this->tienda, '2026-01-01 00:00:00', '2026-12-31 23:59:59'],
        ];
        $hojas = $this->hojasQueFallanAlLeer();
        $hojas->falla = $tabla;

        $respuesta = $hojas->$lectura(...($argumentos[$lectura] ?? []));

        self::assertSame(['error' => self::AVISO], $respuesta);
        self::assertStringContainsString('Fallo de prueba al leer ' . $tabla, (string) file_get_contents($this->registro));
    }

    /**
     * @comportamiento La configuración para su pantalla, si no puede leer el cliente del consumo interno, devuelve el
     *   aviso fijo y deja el detalle en el registro.
     */
    public function test_laConfiguracionParaLaPantallaQueFallaDaElAvisoFijo(): void
    {
        $cliente = $this->siembra->cliente('Consumo de la tienda');
        $guardada = (new \ClaseHojasConteo())->guardarConfiguracionConteo(['reserva_conteo_minutos' => '10', 'imagenes_url' => '', 'consumo_interno' => (string) $cliente]);
        self::assertSame(['ok' => true], $guardada);
        $hojas = $this->hojasQueFallanAlLeer();
        $hojas->falla = 'FROM clientes';

        $respuesta = $hojas->configuracionParaPantalla();

        self::assertSame(['error' => self::AVISO], $respuesta);
        self::assertStringContainsString('Fallo de prueba al leer FROM clientes', (string) file_get_contents($this->registro));
    }

    /** @comportamiento Las hojas abiertas de la lista son las que están en creación o en conteo. */
    public function test_lasHojasAbiertasSonLasDeCreacionYConteo(): void
    {
        $hojas = new \ClaseHojasConteo();
        $enCreacion = $hojas->crear($this->tienda, $this->usuario, [$this->articulo]);
        $anulada = $hojas->crear($this->tienda, $this->usuario, [$this->articulo]);
        $this->db->query("UPDATE stocksRegularizaciont SET estado = 'Anulada' WHERE id = " . (int) $anulada['id']);

        $ids = array_map('intval', array_column($hojas->hojasAbiertas(), 'id'));

        self::assertContains((int) $enCreacion['id'], $ids);
        self::assertNotContains((int) $anulada['id'], $ids);
    }

    /** @comportamiento La hora del servidor de la base, la que comprueba la hora de fin de la hoja, con fecha y hora. */
    public function test_laHoraDelServidorTraeFechaYHora(): void
    {
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) (new \ClaseHojasConteo())->horaServidor());
    }
}
