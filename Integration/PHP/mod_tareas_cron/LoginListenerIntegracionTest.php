<?php
/**
 * La marca que deja el inicio de sesión para lanzar las tareas, y el script que la primera página
 * escribe con ella, solo si el disparo al iniciar sesión está activo.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;

final class LoginListenerIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/ConfiguracionTareas.php');
        $this->incluirTPVFox('/app/TareasCron/LoginListener.php');
        $this->sesionOriginal = $_SESSION ?? null;
        $_SESSION = [];
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_tareas_cron'");
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sesionOriginal ?? [];
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado app/TareasCron/LoginListener.php
     *
     * @group esperado
     * @group disparo
     * @group medio
     *
     * @que-ocurre-hoy El escuchador del inicio de sesión solo escribe en el registro de errores.
     * @que-deberia-ocurrir Que deje en la sesión la marca de una pasada pendiente.
     * @por-que-ocurre Es un esqueleto.
     * @como-deberia-funcionar Marcar la sesión.
     */
    public function test_T1_elInicioDeSesionDejaLaPasadaPendiente(): void
    {
        (new \LoginListener())->execute();

        self::assertTrue($_SESSION['tareasAlIniciarSesion'] ?? false);
    }

    /**
     * @estado verde
     * @codigo-afectado app/TareasCron/LoginListener.php
     *
     * @group esperado
     * @group disparo
     * @group medio
     *
     * @que-ocurre-hoy No hay disparo al iniciar sesión.
     * @que-deberia-ocurrir Que, con el disparo activo, la primera página escriba el script que pide la
     *   pasada, y la siguiente ya no.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Consumir la marca la primera vez.
     */
    public function test_T2_conElDisparoActivoElScriptSaleUnaSolaVez(): void
    {
        (new \ConfiguracionTareas())->guardar(['disparo_sesion' => 'Si']);
        (new \LoginListener())->execute();

        $primera = \LoginListener::scriptPendiente('http://servidor/TPVFox');
        $segunda = \LoginListener::scriptPendiente('http://servidor/TPVFox');

        self::assertStringContainsString('http://servidor/TPVFox/modulos/mod_tareas_cron/lazy.php', $primera);
        self::assertSame('', $segunda);
    }

    /**
     * @estado verde
     * @codigo-afectado app/TareasCron/LoginListener.php
     *
     * @group esperado
     * @group disparo
     * @group medio
     *
     * @que-ocurre-hoy No hay disparo al iniciar sesión.
     * @que-deberia-ocurrir Que, con el disparo inactivo, no se escriba nada y la marca se consuma igual.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Mirar la configuración antes de escribir el script.
     */
    public function test_T3_conElDisparoInactivoNoSaleNada(): void
    {
        (new \ConfiguracionTareas())->guardar(['disparo_sesion' => 'No']);
        (new \LoginListener())->execute();

        self::assertSame('', \LoginListener::scriptPendiente('http://servidor/TPVFox'));
        self::assertArrayNotHasKey('tareasAlIniciarSesion', $_SESSION);
    }
}
