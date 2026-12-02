<?php
/**
 * La pasada que pide la primera página tras iniciar sesión: solo con sesión y con el disparo
 * activo en la configuración.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\PrecargaInicial;
use TPVFox\Test\Siembra\EscenarioTareasCron;

final class DisparoSesionIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private EscenarioTareasCron $siembra;

    private int $diarioPrevio;

    protected function setUp(): void
    {
        parent::setUp();
        PrecargaInicial::hacer();
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/TareasCron.php');
        $this->siembra = new EscenarioTareasCron($this->db);
        // Ninguna tarea de la base se lanza: lo que se mira es si hay pasada
        $this->siembra->soloLasDelCaso();
        $this->diarioPrevio = $this->siembra->ultimaEntradaDelDiario();
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_tareas_cron'");
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/lazy.php
     *
     * @group esperado
     * @group disparo
     * @group alto
     *
     * @que-ocurre-hoy No hay disparo al iniciar sesión.
     * @que-deberia-ocurrir Que, con sesión y el disparo activo, haya pasada, anotada en el diario.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Lanzar el planificador desde `lazy.php`.
     */
    public function test_T1_conSesionYElDisparoActivoHayPasada(): void
    {
        // La pasada corre aparte: aquí, con el intérprete de prueba, que anota cómo se le llamó
        $salida = (string) tempnam(sys_get_temp_dir(), 'interprete-');
        putenv('TPVFOX_TEST_INTERPRETE_SALIDA=' . $salida);
        (new \ConfiguracionTareas())->guardar(['disparo_sesion' => 'Si', 'interprete' => (string) realpath(__DIR__ . '/../../../support/interprete-de-prueba.sh')]);

        $respuesta = $this->pedir(true);

        self::assertSame(['ok' => true], $respuesta);
        $entradas = array_column($this->siembra->diarioDesde($this->diarioPrevio), 'descripcion');
        self::assertSame(['Disparo al iniciar sesión'], $entradas, 'La pasada no corre en la petición');
        $limite = microtime(true) + 3;
        while ((string) @file_get_contents($salida) === '' && microtime(true) < $limite) {
            usleep(50000);
        }
        self::assertSame(RUTA_TPVFOX . '/app/executeWithCron.php', trim((string) file_get_contents($salida)), 'Lanza la pasada aparte');
        @unlink($salida);
        putenv('TPVFOX_TEST_INTERPRETE_SALIDA');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/lazy.php
     *
     * @group esperado
     * @group disparo
     * @group alto
     *
     * @que-ocurre-hoy No hay disparo al iniciar sesión.
     * @que-deberia-ocurrir Que, con el disparo inactivo, no haya pasada.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Mirar la configuración antes de nada.
     */
    public function test_T2_conElDisparoInactivoNoHayPasada(): void
    {
        (new \ConfiguracionTareas())->guardar(['disparo_sesion' => 'No']);

        $this->pedir(true);

        self::assertSame([], $this->siembra->diarioDesde($this->diarioPrevio));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/lazy.php
     *
     * @group esperado
     * @group disparo
     * @group critico
     *
     * @que-ocurre-hoy No hay disparo al iniciar sesión.
     * @que-deberia-ocurrir Que, sin sesión, la petición se rechace sin pasada.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Comprobar la sesión antes de nada.
     */
    public function test_T3_sinSesionNoHayPasada(): void
    {
        (new \ConfiguracionTareas())->guardar(['disparo_sesion' => 'Si']);

        $respuesta = $this->pedir(false);

        self::assertArrayHasKey('error', $respuesta ?? []);
        self::assertSame([], $this->siembra->diarioDesde($this->diarioPrevio));
    }

    /**
     * La petición que hace la primera página tras iniciar sesión, con la sesión iniciada o sin ella.
     *
     * @return array<string,mixed>|null
     */
    private function pedir(bool $conSesion): ?array
    {
        // lazy.php se incluye aquí dentro, y lee $URLCom como variable global
        global $URLCom;

        $sesionAntes = $_SESSION ?? [];
        $_SESSION['estadoTpv'] = $conSesion ? 'Correcto' : 'SinActivar';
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
