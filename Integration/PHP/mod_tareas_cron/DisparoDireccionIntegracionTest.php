<?php
/**
 * El disparo de las tareas por una dirección con clave, para un cron externo: solo con la dirección
 * activa en la configuración y la clave que coincide.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\PrecargaInicial;
use TPVFox\Test\Siembra\EscenarioTareasCron;

final class DisparoDireccionIntegracionTest extends CasoIntegracion
{
    private const CLAVE = '0123456789abcdef0123456789abcdef';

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
     * @codigo-afectado app/cron.php
     *
     * @group esperado
     * @group disparo
     * @group alto
     *
     * @que-ocurre-hoy No hay dirección para lanzar las tareas desde un cron externo.
     * @que-deberia-ocurrir Que, con la dirección inactiva en la configuración, la petición se rechace y no
     *   haya pasada, aunque traiga la clave.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Comprobar el modo antes de nada.
     */
    public function test_T1_conLaDireccionInactivaSeRechazaSinPasada(): void
    {
        $this->configurar('No', self::CLAVE);

        $respuesta = $this->pedir(self::CLAVE);

        self::assertArrayHasKey('error', $respuesta ?? []);
        self::assertSame([], $this->siembra->diarioDesde($this->diarioPrevio), 'Sin pasada');
    }

    /**
     * @estado verde
     * @codigo-afectado app/cron.php
     *
     * @group esperado
     * @group disparo
     * @group critico
     *
     * @que-ocurre-hoy No hay dirección para lanzar las tareas desde un cron externo.
     * @que-deberia-ocurrir Que una clave que no coincide, o la falta de clave, se rechace sin pasada, también
     *   cuando la configuración no tiene clave.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Comparar la clave recibida con la guardada, que no puede estar vacía.
     */
    public function test_T2_unaClaveQueNoCoincideOVaciaSeRechaza(): void
    {
        $this->configurar('Si', self::CLAVE);
        $errores = [$this->pedir('otra'), $this->pedir(null)];
        $this->configurar('Si', '');
        $errores[] = $this->pedir('');

        foreach ($errores as $respuesta) {
            self::assertArrayHasKey('error', $respuesta ?? []);
        }
        self::assertSame([], $this->siembra->diarioDesde($this->diarioPrevio), 'Sin pasada');
    }

    /**
     * @estado verde
     * @codigo-afectado app/cron.php
     *
     * @group esperado
     * @group disparo
     * @group alto
     *
     * @que-ocurre-hoy No hay dirección para lanzar las tareas desde un cron externo.
     * @que-deberia-ocurrir Que, con la dirección activa y la clave que coincide, haya pasada, anotada en el
     *   diario, y la respuesta diga que se hizo.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Lanzar el planificador y responder.
     */
    public function test_T3_conLaClaveCorrectaHayPasada(): void
    {
        // La pasada corre aparte: aquí, con el intérprete de prueba, que anota cómo se le llamó
        $salida = (string) tempnam(sys_get_temp_dir(), 'interprete-');
        putenv('TPVFOX_TEST_INTERPRETE_SALIDA=' . $salida);
        (new \ConfiguracionTareas())->guardar(['disparo_direccion' => 'Si', 'clave' => self::CLAVE, 'interprete' => (string) realpath(__DIR__ . '/../../../support/interprete-de-prueba.sh')]);

        $respuesta = $this->pedir(self::CLAVE);

        self::assertSame(['datos' => ['lanzada' => true]], $respuesta);
        $entradas = array_column($this->siembra->diarioDesde($this->diarioPrevio), 'descripcion');
        self::assertSame(['Disparo por dirección'], $entradas, 'La pasada no corre en la petición');
        $limite = microtime(true) + 3;
        while ((string) @file_get_contents($salida) === '' && microtime(true) < $limite) {
            usleep(50000);
        }
        self::assertSame(RUTA_TPVFOX . '/app/executeWithCron.php', trim((string) file_get_contents($salida)), 'Lanza la pasada aparte');
        @unlink($salida);
        putenv('TPVFOX_TEST_INTERPRETE_SALIDA');
    }

    private function configurar(string $direccion, string $clave): void
    {
        (new \ConfiguracionTareas())->guardar(['disparo_direccion' => $direccion, 'clave' => $clave]);
    }

    /**
     * Una petición de un cron externo a la dirección, con esa clave o sin ella. Devuelve la respuesta
     * decodificada.
     *
     * @return array<string,mixed>|null
     */
    private function pedir(?string $clave): ?array
    {
        // cron.php se incluye aquí dentro, y lee $URLCom como variable global
        global $URLCom;

        $_GET = $clave === null ? [] : ['clave' => $clave];
        ob_start();
        try {
            require RUTA_TPVFOX . '/app/cron.php';
        } finally {
            $salida = (string) ob_get_clean();
            $_GET = [];
        }

        return json_decode(trim($salida), true);
    }
}
