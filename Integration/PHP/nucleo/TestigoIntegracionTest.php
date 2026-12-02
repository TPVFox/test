<?php
/**
 * El testigo de un solo uso de las peticiones que cambian datos: se crea en la sesión para un
 * formulario y vale una sola vez, solo para ese formulario.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\Nucleo;

use PHPUnit\Framework\TestCase;

final class TestigoIntegracionTest extends TestCase
{
    private array $sesionAntes = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once RUTA_TPVFOX . '/clases/ClaseTestigo.php';
        $this->sesionAntes = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->sesionAntes;
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado clases/ClaseTestigo.php
     *
     * @group esperado
     * @group testigo
     * @group alto
     *
     * @que-ocurre-hoy No hay testigo: nada en una petición prueba que venga de la pantalla.
     * @que-deberia-ocurrir Que un testigo creado para un formulario valga una vez, y la segunda no.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Guardarlo en la sesión y borrarlo al gastarlo.
     */
    public function test_T1_unTestigoValeUnaSolaVez(): void
    {
        $testigo = (new \ClaseTestigo())->crear('tareas_ficha');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $testigo);
        self::assertTrue((new \ClaseTestigo())->gastar('tareas_ficha', $testigo));
        self::assertFalse((new \ClaseTestigo())->gastar('tareas_ficha', $testigo));
    }

    /**
     * @estado verde
     * @codigo-afectado clases/ClaseTestigo.php
     *
     * @group esperado
     * @group testigo
     * @group medio
     *
     * @que-ocurre-hoy No hay testigo.
     * @que-deberia-ocurrir Que el testigo de un formulario no valga para otro.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Guardar los testigos por formulario.
     */
    public function test_T2_unTestigoDeOtroFormularioNoVale(): void
    {
        $testigo = (new \ClaseTestigo())->crear('tareas_ficha');

        self::assertFalse((new \ClaseTestigo())->gastar('tareas_lista', $testigo));
        self::assertTrue((new \ClaseTestigo())->gastar('tareas_ficha', $testigo), 'Sigue valiendo para el suyo');
    }

    /**
     * @estado verde
     * @codigo-afectado clases/ClaseTestigo.php
     *
     * @group esperado
     * @group testigo
     * @group alto
     *
     * @que-ocurre-hoy No hay testigo.
     * @que-deberia-ocurrir Que un testigo que no se creó, o ninguno, no valga.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Comprobar que está entre los de la sesión.
     */
    public function test_T3_unTestigoInventadoNoVale(): void
    {
        (new \ClaseTestigo())->crear('tareas_ficha');

        self::assertFalse((new \ClaseTestigo())->gastar('tareas_ficha', str_repeat('a', 32)));
        self::assertFalse((new \ClaseTestigo())->gastar('tareas_ficha', ''));
        self::assertFalse((new \ClaseTestigo())->gastar('tareas_ficha', null));
    }
}
