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

    /**
     * @codigo-afectado modulos/mod_balanza/clases/ClaseComunicacionBalanza.php:413-487
     *
     * @group defecto
     * @group driver
     * @group alto
     *
     * @que-ocurre-hoy El envío se escribe con el driver anterior vivo, y el nuevo se lanza sin esperar a que
     *   termine: sus procesos de envío leen el fichero nuevo y la parada los corta en pleno envío, y el nuevo no
     *   puede abrir el puerto que el anterior aún tiene (RD-2026-040).
     * @que-deberia-ocurrir Que el driver anterior y sus procesos hijos hayan terminado antes de escribir el envío.
     * @por-que-ocurre Se escribe el fichero antes de parar el driver, y la parada no espera.
     * @como-deberia-funcionar Parar el driver lanzado, esperar a que terminen él y sus hijos, y después escribir. Se
     *   corrige en el modo de espera (fichero `modo-espera` en la carpeta de la balanza).
     */
    public function test_elEnvioSeEscribeConElDriverAnteriorTerminado(): void
    {
        $this->driver("echo ACTIV > fin.dat\n"
            . "( while ! grep -q PARAR fin.dat; do sleep 0.2; done; sleep 2 ) &\n"
            . "echo 'Balanza OK' >> logs/BalttyEstadoBalanzas.log\n"
            . "trap 'echo PARAR > fin.dat; exit 0' TERM\n"
            . "while :; do sleep 1; done\n");
        touch($this->carpeta . '/modo-espera');
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);
        $traductor->ejecutarDriverBalanza();
        $anterior = trim((string) file_get_contents($this->carpeta . '/baltty.pid'));
        exec('ps -o pid= --ppid ' . escapeshellarg($anterior), $hijos);
        $this->procesos = array_merge($this->procesos, array_map('trim', $hijos));

        $escrito = $traductor->escribirEnvio($this->carpeta, 'ENVIO');

        self::assertSame(5, $escrito);
        self::assertSame('ENVIO', file_get_contents($this->carpeta . '/filetx'));
        self::assertNotEmpty($hijos);
        self::assertSame([], array_values(array_filter(array_merge([$anterior], $hijos), fn ($p) => $this->vivo(trim($p)))));
    }

    /** @para-que-sirve Un driver anterior que no termina no deja escribir el envío ni lanzar otro. */
    public function test_unDriverQueNoTerminaNoDejaEscribirElEnvio(): void
    {
        $this->driver("echo 'Balanza OK' >> logs/BalttyEstadoBalanzas.log\ntrap '' TERM\nwhile :; do sleep 1; done\n");
        touch($this->carpeta . '/modo-espera');
        file_put_contents($this->carpeta . '/filetx', 'ANTERIOR');
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);
        $traductor->ejecutarDriverBalanza();
        $anterior = trim((string) file_get_contents($this->carpeta . '/baltty.pid'));

        $escrito = $traductor->escribirEnvio($this->carpeta, 'ENVIO');
        exec('kill -9 ' . escapeshellarg($anterior));

        self::assertFalse($escrito);
        self::assertSame('ANTERIOR', file_get_contents($this->carpeta . '/filetx'));
        self::assertStringContainsString('sigue con el envío anterior', implode(' ', $traductor->getAlertas()));
    }

    /**
     * @codigo-afectado modulos/mod_balanza/clases/ClaseComunicacionBalanza.php:542-554
     *
     * @group defecto
     * @group driver
     * @group alto
     *
     * @que-ocurre-hoy El estado del driver se lee al segundo de lanzarlo: si todavía no lo ha escrito, el envío
     *   da «No se pudo determinar el estado de la balanza» y se para el driver a medio arrancar.
     * @que-deberia-ocurrir Que se espere a que el driver diga si la balanza responde o la rechaza.
     * @por-que-ocurre Se espera un segundo fijo.
     * @como-deberia-funcionar Mirar el registro cada medio segundo hasta que diga «Balanza OK» o el rechazo. Se
     *   corrige en el modo de espera.
     */
    public function test_seEsperaAQueElDriverEscribaSuEstado(): void
    {
        $this->driver("sleep 2\necho 'Balanza OK' >> logs/BalttyEstadoBalanzas.log\ntrap 'exit 0' TERM\nwhile :; do sleep 1; done\n");
        touch($this->carpeta . '/modo-espera');
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);

        $lanzado = $traductor->ejecutarDriverBalanza();
        $pid = trim((string) @file_get_contents($this->carpeta . '/baltty.pid'));

        self::assertTrue($lanzado);
        self::assertTrue($pid !== '' && $this->vivo($pid));
    }

    /** @para-que-sirve En el modo de espera, una balanza que rechaza la comunicación sigue dando error y parando el driver. */
    public function test_unaBalanzaQueRechazaParaElDriver(): void
    {
        $this->driver("echo 'La balanza rechaza la comunicación' >> logs/BalttyEstadoBalanzas.log\ntrap 'exit 0' TERM\nwhile :; do sleep 1; done\n");
        touch($this->carpeta . '/modo-espera');
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);

        $lanzado = $traductor->ejecutarDriverBalanza();

        self::assertFalse($lanzado);
        self::assertFileDoesNotExist($this->carpeta . '/baltty.pid');
    }

    /** @para-que-sirve En el modo de espera, un driver que no dice nada sigue dando error y se para. */
    public function test_unDriverQueNoEscribeSuEstadoSePara(): void
    {
        $this->driver("trap 'exit 0' TERM\nwhile :; do sleep 1; done\n");
        touch($this->carpeta . '/modo-espera');
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);

        $lanzado = $traductor->ejecutarDriverBalanza();

        self::assertFalse($lanzado);
        self::assertFileDoesNotExist($this->carpeta . '/baltty.pid');
    }

    /** @para-que-sirve Sin el modo de espera, el envío se escribe como siempre: sin parar el driver anterior. */
    public function test_sinModoDeEsperaElEnvioSeEscribeComoSiempre(): void
    {
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);
        $traductor->ejecutarDriverBalanza();
        $anterior = trim((string) file_get_contents($this->carpeta . '/baltty.pid'));

        $escrito = $traductor->escribirEnvio($this->carpeta, 'ENVIO');

        self::assertSame(5, $escrito);
        self::assertSame('ENVIO', file_get_contents($this->carpeta . '/filetx'));
        self::assertTrue($this->vivo($anterior));
    }

    /** @para-que-sirve Sin el modo de espera, el estado se lee al segundo, como siempre. */
    public function test_sinModoDeEsperaElEstadoSeLeeAlSegundo(): void
    {
        $this->driver("sleep 2\necho 'Balanza OK' >> logs/BalttyEstadoBalanzas.log\ntrap 'exit 0' TERM\nwhile :; do sleep 1; done\n");
        $traductor = new \ClaseComunicacionBalanza();
        $traductor->setRutaBalanza($this->carpeta);

        $lanzado = $traductor->ejecutarDriverBalanza();

        self::assertFalse($lanzado);
    }

    private function driver(string $guion): void
    {
        file_put_contents($this->carpeta . '/baltty', "#!/bin/sh\n" . $guion);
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
