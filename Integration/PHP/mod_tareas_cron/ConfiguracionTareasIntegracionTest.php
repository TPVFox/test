<?php
/**
 * La configuración de las tareas programadas: la de la instalación, que se lee sobre los valores
 * por defecto del módulo y se guarda para todos los usuarios.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;

final class ConfiguracionTareasIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/ConfiguracionTareas.php');
        // Sin configuración guardada de la instalación, dentro de la transacción del caso
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_tareas_cron'");
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/ConfiguracionTareas.php
     *
     * @group esperado
     * @group configuracion
     * @group medio
     *
     * @que-ocurre-hoy El módulo no tiene configuración.
     * @que-deberia-ocurrir Que, sin nada guardado, la configuración sean los valores por defecto del
     *   módulo: los dos disparos inactivos, sin clave, y el
     *   administrador como responsable.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Leer los valores por defecto de `parametros.xml`.
     */
    public function test_T1_sinNadaGuardadoLaConfiguracionEsLaDeDefecto(): void
    {
        $configuracion = (new \ConfiguracionTareas())->leer();

        self::assertSame(
            ['disparo_sesion' => 'No', 'disparo_direccion' => 'No', 'clave' => '', 'responsable' => '1', 'interprete' => ''],
            $configuracion
        );
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/ConfiguracionTareas.php
     *
     * @group esperado
     * @group configuracion
     * @group medio
     *
     * @que-ocurre-hoy El módulo no tiene configuración.
     * @que-deberia-ocurrir Que lo guardado se lea después, para todos los usuarios, y que guardar
     *   otra vez lo sustituya.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Guardar en `modulos_configuracion` con el usuario 0, el de la
     *   instalación.
     */
    public function test_T2_loGuardadoSeLeeDespuesYSeSustituye(): void
    {
        $configuracion = new \ConfiguracionTareas();
        $configuracion->guardar(['disparo_sesion' => 'No', 'disparo_direccion' => 'Si', 'clave' => 'abc', 'responsable' => '7']);
        $configuracion->guardar(['disparo_sesion' => 'No', 'disparo_direccion' => 'Si', 'clave' => 'def', 'responsable' => '7']);

        self::assertSame(
            ['disparo_sesion' => 'No', 'disparo_direccion' => 'Si', 'clave' => 'def', 'responsable' => '7', 'interprete' => ''],
            (new \ConfiguracionTareas())->leer()
        );
        $filas = (int) $this->db->query("SELECT COUNT(*) FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_tareas_cron'")->fetch_row()[0];
        self::assertSame(1, $filas);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/ConfiguracionTareas.php
     *
     * @group esperado
     * @group configuracion
     * @group alto
     *
     * @que-ocurre-hoy El módulo no tiene configuración.
     * @que-deberia-ocurrir Que una clave nueva sea aleatoria, de 32 caracteres hexadecimales, y
     *   distinta cada vez.
     * @por-que-ocurre No existe.
     * @como-deberia-funcionar Generarla con bytes aleatorios.
     */
    public function test_T3_unaClaveNuevaEsAleatoriaYDistinta(): void
    {
        $configuracion = new \ConfiguracionTareas();

        $primera = $configuracion->nuevaClave();
        $segunda = $configuracion->nuevaClave();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $primera);
        self::assertNotSame($primera, $segunda);
    }
}
