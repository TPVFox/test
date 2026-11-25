<?php

/**
 * El driver de la balanza (`modulos/mod_balanza/clases/ClaseComunicacionBalanza.php`): cómo se lanza y
 * cómo se para.
 *
 * El driver es uno de prueba, en una carpeta del caso que se borra al terminar: escribe en el registro
 * que la balanza responde y espera. Los procesos que se lanzan se terminan al acabar cada caso. Los avisos
 * que la clase escribe en el registro de errores de PHP se descartan.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModBalanza;

use PHPUnit\Framework\TestCase;

final class DriverBalanzaTest extends TestCase
{
    private string $carpeta;

    private string|false $registroErrores;

    private string $directorioInicial;

    /** @var list<string> */
    private array $procesos = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once RUTA_TPVFOX . '/modulos/mod_balanza/clases/ClaseComunicacionBalanza.php';
        $this->carpeta = sys_get_temp_dir() . '/driver-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->carpeta . '/logs', 0755, true);
        file_put_contents($this->carpeta . '/baltty', "#!/bin/sh\necho 'Balanza OK' >> logs/BalttyEstadoBalanzas.log\ntrap 'exit 0' TERM\nwhile :; do sleep 1; done\n");
        chmod($this->carpeta . '/baltty', 0755);
        $this->registroErrores = ini_set('error_log', '/dev/null');
        $this->directorioInicial = (string) getcwd();
    }

    protected function tearDown(): void
    {
        chdir($this->directorioInicial);
        foreach ($this->procesos as $pid) {
            exec('kill ' . escapeshellarg($pid) . ' 2>/dev/null');
        }
        $pid = @file_get_contents($this->carpeta . '/baltty.pid');
        if ($pid !== false && ctype_digit(trim($pid))) {
            exec('kill ' . escapeshellarg(trim($pid)) . ' 2>/dev/null');
        }
        ini_set('error_log', (string) $this->registroErrores);
        foreach (glob($this->carpeta . '/logs/*') ?: [] as $fichero) {
            unlink($fichero);
        }
        rmdir($this->carpeta . '/logs');
        foreach (glob($this->carpeta . '/*') ?: [] as $fichero) {
            unlink($fichero);
        }
        rmdir($this->carpeta);
        parent::tearDown();
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_balanza/clases/ClaseComunicacionBalanza.php:397-421,588-609
     *
     * @group defecto
     * @group driver
     * @group alto
     *
     * @que-ocurre-hoy Parar el driver termina todo proceso que nombre la ruta del driver, aunque no sea el
     *   driver ni lo haya lanzado el programa.
     * @que-deberia-ocurrir Que pare solo el driver que se lanzó.
     * @por-que-ocurre Los procesos se buscan por su línea de órdenes, con la ruta del driver.
     * @como-deberia-funcionar Guardar el número del proceso al lanzarlo y parar ese.
     */
    public function test_pararElDriverNoTerminaOtrosProcesos(): void
    {
        $ajeno = $this->lanzar('sh -c ' . escapeshellarg('while :; do sleep 1; done') . ' ' . escapeshellarg($this->carpeta . '/baltty'));
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);

        $traductor->reiniciarBalanzaEnEjecucion();

        self::assertTrue($this->vivo($ajeno));
    }

    /** @comportamiento Lanzar el driver lo deja en marcha, y pararlo termina ese proceso. */
    public function test_elDriverQueSeLanzaSePara(): void
    {
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);

        $lanzado = $traductor->ejecutarDriverBalanza();
        $pid = trim((string) @file_get_contents($this->carpeta . '/baltty.pid'));
        $enMarcha = $pid !== '' && $this->vivo($pid);
        $parado = $traductor->reiniciarBalanzaEnEjecucion();
        usleep(1500000);

        self::assertSame([true, true, true], [$lanzado, $enMarcha, $parado]);
        self::assertFalse($this->vivo($pid));
    }

    private function lanzar(string $orden): string
    {
        exec($orden . ' > /dev/null 2>&1 & echo $!', $salida);
        $pid = trim($salida[0] ?? '');
        $this->procesos[] = $pid;

        return $pid;
    }

    private function vivo(string $pid): bool
    {
        exec('ps -o stat= -p ' . escapeshellarg($pid), $salida);
        $estado = trim($salida[0] ?? '');

        return $estado !== '' && $estado[0] !== 'Z';
    }
}
