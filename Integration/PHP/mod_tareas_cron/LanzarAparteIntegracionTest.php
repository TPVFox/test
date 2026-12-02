<?php
/**
 * Los disparos web no corren las tareas: lanzan aparte el planificador de la línea de órdenes, con
 * el intérprete de PHP de la configuración. Aquí el intérprete es uno de prueba, que no ejecuta nada
 * y anota con qué argumentos se le llamó.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\PrecargaInicial;
use TPVFox\Test\RegistroDeTareas;
use TPVFox\Test\Siembra\EscenarioTareasCron;

final class LanzarAparteIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private const CLAVE = '0123456789abcdef0123456789abcdef';

    private EscenarioTareasCron $tareas;

    private int $diarioPrevio;

    private int $incidenciaPrevia;

    private string $salida;

    protected function setUp(): void
    {
        parent::setUp();
        PrecargaInicial::hacer();
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/TareasCron.php');
        RegistroDeTareas::vaciar();
        $this->tareas = new EscenarioTareasCron($this->db);
        $this->tareas->soloLasDelCaso();
        $this->diarioPrevio = $this->tareas->ultimaEntradaDelDiario();
        $this->incidenciaPrevia = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat')->fetch_row()[0];
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_tareas_cron'");
        $this->salida = (string) tempnam(sys_get_temp_dir(), 'interprete-');
        putenv('TPVFOX_TEST_INTERPRETE_SALIDA=' . $this->salida);
    }

    protected function tearDown(): void
    {
        @unlink($this->salida);
        putenv('TPVFOX_TEST_INTERPRETE_SALIDA');
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas.php
     *
     * @group esperado
     * @group disparo
     * @group alto
     *
     * @que-ocurre-hoy Ejecutar corre la tarea dentro de la petición, que queda ocupada hasta que acaba.
     * @que-deberia-ocurrir Que la lance aparte, con el planificador de la línea de órdenes y la tarea
     *   pedida, y responda enseguida que la ha lanzado.
     * @por-que-ocurre `tareas.php` ejecuta la tarea.
     * @como-deberia-funcionar Lanzar en segundo plano `executeWithCron.php --tarea=N`.
     */
    public function test_T1_ejecutarLanzaLaTareaAparteYRespondeQueLaHaLanzado(): void
    {
        $this->interprete($this->interpreteDePrueba());
        $id = $this->tareas->tarea('Tarea que anota', 'TareaQueAnota');

        $respuesta = $this->pedirEjecucion((string) $id);

        self::assertSame(0, $respuesta['error'] ?? null);
        self::assertStringStartsWith('Lanzada', (string) $respuesta['mensaje']);
        self::assertSame([RUTA_TPVFOX . '/app/executeWithCron.php --tarea=' . $id], $this->llamadas());
        self::assertSame(0, RegistroDeTareas::vecesQueSeEjecuto($id), 'La tarea no corre en la petición');
    }

    /**
     * @estado verde
     * @codigo-afectado app/cron.php
     *
     * @group esperado
     * @group disparo
     * @group alto
     *
     * @que-ocurre-hoy El disparo por dirección corre la pasada dentro de la petición.
     * @que-deberia-ocurrir Que la lance aparte y responda enseguida.
     * @por-que-ocurre `cron.php` ejecuta el planificador.
     * @como-deberia-funcionar Lanzar en segundo plano `executeWithCron.php`.
     */
    public function test_T2_elDisparoPorDireccionLanzaLaPasadaAparte(): void
    {
        $this->interprete($this->interpreteDePrueba(), ['disparo_direccion' => 'Si', 'clave' => self::CLAVE]);

        $respuesta = $this->pedirDireccion();

        self::assertSame(['datos' => ['lanzada' => true]], $respuesta);
        self::assertSame([RUTA_TPVFOX . '/app/executeWithCron.php'], $this->llamadas());
        self::assertSame(['Disparo por dirección'], $this->diario());
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/lazy.php
     *
     * @group esperado
     * @group disparo
     * @group alto
     *
     * @que-ocurre-hoy El disparo al iniciar sesión corre la pasada dentro de la petición.
     * @que-deberia-ocurrir Que la lance aparte y responda enseguida.
     * @por-que-ocurre `lazy.php` ejecuta el planificador.
     * @como-deberia-funcionar Lanzar en segundo plano `executeWithCron.php`.
     */
    public function test_T3_elDisparoAlIniciarSesionLanzaLaPasadaAparte(): void
    {
        $this->interprete($this->interpreteDePrueba(), ['disparo_sesion' => 'Si']);

        $respuesta = $this->pedirSesion();

        self::assertSame(['ok' => true], $respuesta);
        self::assertSame([RUTA_TPVFOX . '/app/executeWithCron.php'], $this->llamadas());
        self::assertSame(['Disparo al iniciar sesión'], $this->diario());
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/TareasCron.php
     *
     * @group esperado
     * @group disparo
     * @group alto
     *
     * @que-ocurre-hoy No hay proceso aparte.
     * @que-deberia-ocurrir Que, si el intérprete no existe, no se lance nada, se anote en el diario y
     *   el responsable de las tareas reciba una incidencia; y Ejecutar lo diga.
     * @por-que-ocurre No hay proceso aparte.
     * @como-deberia-funcionar Comprobar que se puede lanzar antes de hacerlo.
     */
    public function test_T4_sinInterpreteNoLanzaNadaYAvisa(): void
    {
        $this->interprete('/no/existe/php');
        $id = $this->tareas->tarea('Tarea que anota', 'TareaQueAnota');

        $respuesta = $this->pedirEjecucion((string) $id);

        self::assertNotSame(0, $respuesta['error'] ?? null);
        self::assertStringContainsString('No se pueden lanzar las tareas', (string) $respuesta['mensaje']);
        self::assertSame([], $this->llamadas());
        self::assertSame(0, RegistroDeTareas::vecesQueSeEjecuto($id));
        self::assertCount(1, array_filter($this->diario(), static fn (string $e): bool => str_starts_with($e, 'No se pueden lanzar las tareas')));
        self::assertSame(1, $this->incidenciasDeNoSePuede());
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/TareasCron.php
     *
     * @group esperado
     * @group disparo
     * @group medio
     *
     * @que-ocurre-hoy No hay proceso aparte.
     * @que-deberia-ocurrir Que un segundo intento fallido no deje otra incidencia mientras la primera
     *   siga abierta.
     * @por-que-ocurre No hay proceso aparte.
     * @como-deberia-funcionar Buscar una abierta con ese texto antes de crearla.
     */
    public function test_T5_unSegundoIntentoNoDejaOtraIncidencia(): void
    {
        $this->interprete('/no/existe/php', ['disparo_sesion' => 'Si']);

        $this->pedirSesion();
        $this->pedirSesion();

        self::assertSame(1, $this->incidenciasDeNoSePuede());
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/ConfiguracionTareas.php
     *
     * @group esperado
     * @group configuracion
     * @group medio
     *
     * @que-ocurre-hoy La configuración no tiene intérprete.
     * @que-deberia-ocurrir Que guarde la ruta del intérprete y rechace un valor que no es una ruta.
     * @por-que-ocurre No existe el dato.
     * @como-deberia-funcionar Un dato más en `parametros.xml`, validado al guardar.
     */
    public function test_T6_laConfiguracionGuardaElInterpreteYRechazaLoQueNoEsUnaRuta(): void
    {
        $configuracion = new \ConfiguracionTareas();

        self::assertNotFalse($configuracion->guardar(['interprete' => '/usr/bin/php8.4']));
        self::assertSame('/usr/bin/php8.4', $configuracion->leer()['interprete'] ?? null);
        self::assertFalse($configuracion->guardar(['interprete' => 'php; rm -rf /']));
        self::assertSame('/usr/bin/php8.4', $configuracion->leer()['interprete']);
    }

    private function interpreteDePrueba(): string
    {
        return (string) realpath(__DIR__ . '/../../../support/interprete-de-prueba.sh');
    }

    /** El intérprete en la configuración de la instalación, con lo demás que pida el caso. */
    private function interprete(string $ruta, array $mas = []): void
    {
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/ConfiguracionTareas.php');
        // Escrito directamente: el caso de un intérprete que no existe no depende de la validación
        $configuracion = array_merge((new \ConfiguracionTareas())->porDefecto(), $mas, ['interprete' => $ruta]);
        $alta = $this->db->prepare("INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'mod_tareas_cron', ?, NOW())");
        $json = json_encode($configuracion);
        $alta->bind_param('s', $json);
        $alta->execute();
    }

    /**
     * Las llamadas al intérprete de prueba: espera un momento, porque corre en segundo plano.
     *
     * @return list<string>
     */
    private function llamadas(): array
    {
        $limite = microtime(true) + 3;
        do {
            $contenido = (string) @file_get_contents($this->salida);
            if ($contenido !== '') {
                break;
            }
            usleep(50000);
        } while (microtime(true) < $limite);

        return $contenido === '' ? [] : explode("\n", trim($contenido));
    }

    /** @return list<string> */
    private function diario(): array
    {
        return array_column($this->tareas->diarioDesde($this->diarioPrevio), 'descripcion');
    }

    private function incidenciasDeNoSePuede(): int
    {
        return (int) $this->db->query(
            "SELECT COUNT(*) FROM modulo_incidenciat c JOIN modulo_incidencia a ON a.num_incidencia = c.id"
            . " WHERE c.origen = 'mod_tareas_cron' AND a.mensaje LIKE 'No se pueden lanzar las tareas%' AND c.id > " . $this->incidenciaPrevia
        )->fetch_row()[0];
    }

    /** Ejecutar desde la lista, con sesión y el permiso del módulo, sobre la raíz de pruebas. */
    private function pedirEjecucion(string $identificador): ?array
    {
        global $URLCom;

        $directorio = (string) getcwd();
        chdir(RegistroDeTareas::raiz() . '/modulos/mod_tareas_cron');
        $_POST = ['tareaid' => $identificador];
        // El testigo que pone la lista, como lo envía Ejecutar
        $this->incluirTPVFox('/clases/ClaseTestigo.php');
        $_SERVER['HTTP_X_TESTIGO'] = (new \ClaseTestigo())->crear('tareas_lista');
        $_SESSION['estadoTpv'] = 'Correcto';
        $ClasePermisos = new class {
            public function getAccion($accion, $mod_vista = array())
            {
                return ($mod_vista['modulo'] ?? '') === 'mod_tareas_cron' ? 1 : '';
            }
        };
        ob_start();
        try {
            require RUTA_TPVFOX . '/modulos/mod_tareas_cron/tareas.php';
        } finally {
            $salida = (string) ob_get_clean();
            $_POST = [];
            unset($_SERVER['HTTP_X_TESTIGO']);
            unset($_SESSION['estadoTpv']);
            chdir($directorio);
        }

        return json_decode(trim($salida), true);
    }

    /** Un cron externo que llama a la dirección con la clave. */
    private function pedirDireccion(): ?array
    {
        global $URLCom;

        $_GET = ['clave' => self::CLAVE];
        ob_start();
        try {
            require RUTA_TPVFOX . '/app/cron.php';
        } finally {
            $salida = (string) ob_get_clean();
            $_GET = [];
        }

        return json_decode(trim($salida), true);
    }

    /** La petición de la primera página tras iniciar sesión. */
    private function pedirSesion(): ?array
    {
        global $URLCom;

        $sesionAntes = $_SESSION ?? [];
        $_SESSION['estadoTpv'] = 'Correcto';
        $directorio = (string) getcwd();
        chdir(RUTA_TPVFOX . '/modulos/mod_tareas_cron');
        ob_start();
        try {
            require RUTA_TPVFOX . '/modulos/mod_tareas_cron/lazy.php';
        } finally {
            $salida = (string) ob_get_clean();
            chdir($directorio);
            $_SESSION = $sesionAntes;
        }

        return json_decode(trim($salida), true);
    }
}
