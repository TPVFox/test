<?php
/**
 * Las tareas que ofrece la ficha: las clases de la carpeta de tareas que declaran su descripción,
 * con los campos que piden; y los valores de esos campos, que se guardan con la tarea.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\RegistroDeTareas;
use TPVFox\Test\Siembra\EscenarioTareasCron;

final class TareasDisponiblesIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private EscenarioTareasCron $siembra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/CTareasCron.php');
        $this->siembra = new EscenarioTareasCron($this->db);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/CTareasCron.php
     *
     * @group esperado
     * @group selector
     * @group medio
     *
     * @que-ocurre-hoy La clase de una tarea se escribe a mano.
     * @que-deberia-ocurrir Que la ficha ofrezca las clases de la carpeta de tareas que declaran su
     *   descripción, con sus campos, y no las que no la declaran ni los ficheros sin clase.
     * @por-que-ocurre No hay selector.
     * @como-deberia-funcionar Leer la carpeta de tareas y quedarse con las clases que declaran su
     *   descripción.
     */
    public function test_T1_seOfrecenSoloLasClasesConDescripcion(): void
    {
        $disponibles = $this->control()->tareasDisponibles();

        self::assertArrayHasKey('TareaConCampos', $disponibles);
        self::assertSame('Tarea de prueba con campos', $disponibles['TareaConCampos']['descripcion']);
        self::assertSame(['dias', 'estados', 'texto'], array_column($disponibles['TareaConCampos']['campos'], 'nombre'));
        self::assertArrayNotHasKey('TareaQueAnota', $disponibles);
        self::assertArrayNotHasKey('FicheroSinClase', $disponibles);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/CTareasCron.php
     *
     * @group esperado
     * @group selector
     * @group medio
     *
     * @que-ocurre-hoy Una tarea no guarda datos propios.
     * @que-deberia-ocurrir Que los valores de sus campos se guarden con la tarea y se lean después.
     * @por-que-ocurre No hay dónde guardarlos.
     * @como-deberia-funcionar Guardarlos en JSON en la columna de la tarea.
     */
    public function test_T2_losValoresDeLosCamposSeGuardanConLaTarea(): void
    {
        [$id, $errores] = $this->control()->guardar($this->formulario([
            'parametros' => ['TareaConCampos' => ['dias' => '3', 'estados' => ['Guardado', 'Sin guardar'], 'texto' => 'Expedir']],
        ]));

        self::assertSame([], $errores);
        self::assertSame(
            ['dias' => 3, 'estados' => ['Guardado', 'Sin guardar'], 'texto' => 'Expedir'],
            json_decode((string) $this->siembra->filaDeTarea((int) $id)['parametros'], true)
        );
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/CTareasCron.php
     *
     * @group esperado
     * @group selector
     * @group medio
     *
     * @que-ocurre-hoy Una tarea no guarda datos propios.
     * @que-deberia-ocurrir Que un valor que no es del tipo del campo se rechace con su aviso, sin
     *   guardar nada: un número que no lo es, o un estado que no está entre las opciones.
     * @por-que-ocurre No hay validación de los campos.
     * @como-deberia-funcionar Validar cada campo según su tipo.
     */
    public function test_T3_unValorQueNoEsDeSuTipoSeRechaza(): void
    {
        foreach ([['dias' => 'tres'], ['estados' => ['Perdido']]] as $valores) {
            [$id, $errores] = $this->control()->guardar($this->formulario([
                'nombre' => 'Con un valor malo',
                'parametros' => ['TareaConCampos' => $valores],
            ]));

            self::assertNotSame([], $errores, json_encode($valores));
            self::assertSame(0, $this->siembra->cuantasSeLlaman('Con un valor malo'));
        }
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/CTareasCron.php
     *
     * @group esperado
     * @group selector
     * @group bajo
     *
     * @que-ocurre-hoy Una tarea no guarda datos propios.
     * @que-deberia-ocurrir Que solo se guarden los campos de la tarea elegida: los de otra que lleguen
     *   en el formulario se descartan.
     * @por-que-ocurre No hay campos.
     * @como-deberia-funcionar Tomar del formulario solo los de la clase elegida.
     */
    public function test_T4_soloSeGuardanLosCamposDeLaTareaElegida(): void
    {
        [$id] = $this->control()->guardar($this->formulario([
            'parametros' => ['TareaConCampos' => ['dias' => '1'], 'OtraTarea' => ['algo' => 'x']],
        ]));

        $guardados = json_decode((string) $this->siembra->filaDeTarea((int) $id)['parametros'], true);
        self::assertSame(['dias', 'estados', 'texto'], array_keys($guardados));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AcumuladoComprasTarea.php
     * @codigo-afectado modulos/mod_tareas_cron/tareas/UltimoPrecioCompraTarea.php
     *
     * @group esperado
     * @group selector
     * @group medio
     *
     * @que-ocurre-hoy Las tareas no dicen qué hacen.
     * @que-deberia-ocurrir Que las dos tareas de coste del programa se ofrezcan con su descripción y
     *   sin campos.
     * @por-que-ocurre No declaran su descripción.
     * @como-deberia-funcionar Declarar en cada una su descripción y sus campos.
     */
    public function test_T5_lasTareasDeCosteSeOfrecenConSuDescripcion(): void
    {
        $disponibles = (new \CTareasCron())->tareasDisponibles();

        foreach (['AcumuladoComprasTarea', 'UltimoPrecioCompraTarea'] as $clase) {
            self::assertArrayHasKey($clase, $disponibles);
            self::assertNotSame('', $disponibles[$clase]['descripcion']);
            self::assertSame([], $disponibles[$clase]['campos']);
        }
    }

    /** El control de las tareas sobre la carpeta de tareas de la raíz de pruebas. */
    private function control(): \CTareasCron
    {
        $control = new \CTareasCron();
        $control->setCarpetaTareas(RegistroDeTareas::raiz() . '/modulos/mod_tareas_cron/tareas');

        return $control;
    }

    /** Lo que envía la ficha al dar de alta una tarea de prueba con campos, con los cambios del caso. */
    private function formulario(array $campos): array
    {
        return $campos + [
            'id' => '',
            'nombre' => 'Tarea con campos',
            'cantidad_periodo' => '60',
            'tipo_periodo' => '1',
            'inicio_ejecucion' => '2030-01-15T00:00',
            'nombre_clase' => 'TareaConCampos',
            'estado' => '0',
        ];
    }
}
