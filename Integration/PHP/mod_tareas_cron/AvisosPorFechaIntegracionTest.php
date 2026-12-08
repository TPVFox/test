<?php
/**
 * Los avisos por fecha: una tarea que, por cada documento cuyo momento —su fecha más los días del
 * aviso— llega entre su última ejecución y ahora, crea una incidencia adjunta al documento.
 *
 * La tarea se lanza como la lanza el planificador, que guarda su última ejecución al terminar.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\PrecargaInicial;
use TPVFox\Test\Siembra\EscenarioTareasCron;
use TPVFox\Test\Siembra\Siembra;

final class AvisosPorFechaIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $ventas;

    private EscenarioTareasCron $tareas;

    private int $responsable;

    private int $activador;

    protected function setUp(): void
    {
        parent::setUp();
        PrecargaInicial::hacer();
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/TareasCron.php');
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/CTareasCron.php');
        $this->ventas = new Siembra($this->db);
        $this->tareas = new EscenarioTareasCron($this->db);
        $this->responsable = $this->tareas->usuario('Responsable del aviso');
        $this->activador = $this->tareas->usuario('Activador del aviso');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group alto
     *
     * @que-ocurre-hoy Nadie avisa de que hay que expedir un pedido de cliente o pedir al proveedor lo
     *   que lleva.
     * @que-deberia-ocurrir Que, cuando llega su momento, se cree una incidencia adjunta al pedido, con
     *   el texto del aviso relleno, para su responsable y firmada por quien activó la tarea.
     * @por-que-ocurre No hay tarea de avisos.
     * @como-deberia-funcionar Una tarea que busca los documentos cuyo momento cae en su ventana y crea
     *   su incidencia.
     */
    public function test_T1_creaLaIncidenciaAdjuntaAlPedidoConSuTextoYSuResponsable(): void
    {
        $pedido = $this->pedido($this->dia('+2 days'), $this->momento('-5 days'));
        $id = $this->aviso(-2, ['ultima' => $this->momento('-1 day')]);

        $this->ejecutar($id);

        $incidencias = $this->incidenciasDe($pedido);
        self::assertCount(1, $incidencias, 'Una incidencia adjunta al pedido');
        self::assertSame('mod_tareas_cron', $incidencias[0]['origen']);
        self::assertSame([$this->responsable, $this->activador], [(int) $incidencias[0]['id_responsable'], (int) $incidencias[0]['id_usuario']]);
        $esperado = 'Expedir el pedido ' . $this->numeroDe($pedido) . ' de Cliente de pruebas, para el ' . date('d-m-Y', strtotime('+2 days'));
        self::assertSame($esperado, $incidencias[0]['primer_mensaje']);
        $datos = json_decode($incidencias[0]['datos'], true);
        self::assertSame([(string) $id, $this->dia('+2 days')], [(string) $datos['tarea'], $datos['fechaDocumento']]);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group medio
     *
     * @que-ocurre-hoy No hay tarea de avisos.
     * @que-deberia-ocurrir Que no se avise de un pedido creado cuando su momento ya había llegado:
     *   quien lo crea ya lo sabe.
     * @por-que-ocurre No hay tarea de avisos.
     * @como-deberia-funcionar Solo los documentos creados antes de su momento.
     */
    public function test_T2_noAvisaDeUnPedidoCreadoDespuesDeSuMomento(): void
    {
        $pedido = $this->pedido($this->dia('-1 day'), $this->dia('-1 day') . ' 10:00:00');
        $id = $this->aviso(0, ['ultima' => $this->momento('-2 days')]);

        $this->ejecutar($id);

        self::assertCount(0, $this->incidenciasDe($pedido));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group medio
     *
     * @que-ocurre-hoy No hay tarea de avisos.
     * @que-deberia-ocurrir Que no se avise de un pedido en un estado que el aviso no marca: uno
     *   procesado ya tiene albarán.
     * @por-que-ocurre No hay tarea de avisos.
     * @como-deberia-funcionar Solo los documentos en uno de los estados marcados.
     */
    public function test_T3_noAvisaDeUnPedidoEnUnEstadoSinMarcar(): void
    {
        $pedido = $this->pedido($this->dia('+2 days'), $this->momento('-5 days'), 'Procesado');
        $id = $this->aviso(-2, ['ultima' => $this->momento('-1 day')]);

        $this->ejecutar($id);

        self::assertCount(0, $this->incidenciasDe($pedido));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group alto
     *
     * @que-ocurre-hoy No hay tarea de avisos.
     * @que-deberia-ocurrir Que, la primera vez, no salgan de golpe los avisos de los pedidos cuyo
     *   momento llegó antes de activar el aviso, y sí los de después.
     * @por-que-ocurre No hay tarea de avisos.
     * @como-deberia-funcionar La primera ventana empieza al activar la tarea.
     */
    public function test_T4_laPrimeraVezSoloAvisaDesdeLaActivacion(): void
    {
        $antes = $this->pedido($this->dia('-3 days'), $this->momento('-10 days'));
        $despues = $this->pedido($this->dia('-1 day'), $this->momento('-10 days'));
        $id = $this->aviso(0, ['activacion' => $this->dia('-2 days') . ' 12:00:00']);

        $this->ejecutar($id);

        self::assertCount(0, $this->incidenciasDe($antes), 'Su momento llegó antes de activar el aviso');
        self::assertCount(1, $this->incidenciasDe($despues), 'Su momento llegó después');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group alto
     *
     * @que-ocurre-hoy No hay tarea de avisos.
     * @que-deberia-ocurrir Que, si la tarea no corrió a tiempo, el aviso salga en cuanto corre, aunque
     *   su momento ya haya pasado.
     * @por-que-ocurre No hay tarea de avisos.
     * @como-deberia-funcionar La ventana empieza en la última ejecución, por lejana que sea.
     */
    public function test_T5_elAvisoAtrasadoSaleEnCuantoCorre(): void
    {
        $pedido = $this->pedido($this->dia('-5 days'), $this->momento('-15 days'));
        $id = $this->aviso(0, ['ultima' => $this->momento('-10 days'), 'activacion' => $this->momento('-20 days')]);

        $this->ejecutar($id);

        self::assertCount(1, $this->incidenciasDe($pedido));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group alto
     *
     * @que-ocurre-hoy No hay tarea de avisos.
     * @que-deberia-ocurrir Que una segunda ejecución no repita el aviso.
     * @por-que-ocurre No hay tarea de avisos.
     * @como-deberia-funcionar La ventana siguiente empieza donde acabó la anterior, y la tarea no crea
     *   otra incidencia en un documento que ya tiene la suya.
     */
    public function test_T6_unaSegundaEjecucionNoRepiteElAviso(): void
    {
        $pedido = $this->pedido($this->dia('+2 days'), $this->momento('-5 days'));
        $id = $this->aviso(-2, ['ultima' => $this->momento('-1 day')]);

        $this->ejecutar($id);
        // El planificador guarda como última ejecución la hora que tocaba, que puede ser anterior
        $this->db->query("UPDATE tareas_cron SET ultima_ejecucion = '" . $this->momento('-1 day') . "' WHERE id = " . $id);
        $this->ejecutar($id);

        self::assertCount(1, $this->incidenciasDe($pedido));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group medio
     *
     * @que-ocurre-hoy No hay tarea de avisos.
     * @que-deberia-ocurrir Que, con el responsable del aviso de baja, la incidencia vaya al
     *   responsable de las tareas y el texto lo diga.
     * @por-que-ocurre No hay tarea de avisos.
     * @como-deberia-funcionar Comprobar que el responsable sigue activo antes de asignarle la incidencia.
     */
    public function test_T7_conElResponsableDeBajaVaAlDeLasTareas(): void
    {
        $deBaja = $this->tareas->usuario('Responsable de baja', 'inactivo');
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/ConfiguracionTareas.php');
        (new \ConfiguracionTareas())->guardar(['responsable' => (string) $this->activador]);
        $pedido = $this->pedido($this->dia('+2 days'), $this->momento('-5 days'));
        $id = $this->aviso(-2, ['ultima' => $this->momento('-1 day')], $deBaja);

        $this->ejecutar($id);

        $incidencias = $this->incidenciasDe($pedido);
        self::assertCount(1, $incidencias);
        self::assertSame($this->activador, (int) $incidencias[0]['id_responsable']);
        self::assertStringContainsString('está de baja', $incidencias[0]['primer_mensaje']);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group medio
     *
     * @que-ocurre-hoy No hay tarea de avisos.
     * @que-deberia-ocurrir Que la ficha de tareas la ofrezca con sus cinco campos.
     * @por-que-ocurre No hay tarea de avisos.
     * @como-deberia-funcionar Declarar su descripción y sus campos en la clase.
     */
    public function test_T8_elSelectorOfreceLaTareaConSusCampos(): void
    {
        $disponibles = (new \CTareasCron())->tareasDisponibles();

        self::assertArrayHasKey('AvisosPorFechaTarea', $disponibles);
        self::assertSame(
            ['documento', 'dias', 'estados', 'responsable', 'texto'],
            array_column($disponibles['AvisosPorFechaTarea']['campos'], 'nombre')
        );
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group alto
     *
     * @que-ocurre-hoy Si a un pedido ya avisado le cambian la fecha, la incidencia no lo dice.
     * @que-deberia-ocurrir Que, cuando llega el nuevo momento, la misma incidencia reciba un paso con la
     *   fecha de antes y la nueva, sin crear otra ni cambiar su responsable.
     * @por-que-ocurre La tarea salta el documento que ya tiene una incidencia suya.
     * @como-deberia-funcionar Comparar la fecha avisada con la de ahora y, si cambió, añadir el paso.
     */
    public function test_T9_laFechaQueCambiaDespuesDeAvisarSeAnotaEnLaMismaIncidencia(): void
    {
        [$pedido, $id] = $this->avisadoYCambiado();

        $this->ejecutar($id);

        $incidencias = $this->incidenciasDe($pedido);
        self::assertCount(2, $incidencias, 'El paso que crea y el que anota el cambio, adjuntos al pedido');
        self::assertSame($incidencias[0]['id'], $incidencias[1]['id'], 'En la misma incidencia');
        self::assertSame($this->responsable, (int) $incidencias[1]['id_responsable']);
        $ultimo = $this->ultimoPaso((int) $incidencias[1]['id']);
        $esperado = 'La fecha del pedido ha cambiado del ' . date('d-m-Y', strtotime('-5 days')) . ' al ' . date('d-m-Y', strtotime('-2 days'));
        self::assertSame($esperado, $ultimo['mensaje']);
        self::assertSame($this->dia('-2 days'), json_decode($ultimo['datos'], true)['fechaDocumento']);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group medio
     *
     * @que-ocurre-hoy Si a un pedido ya avisado le cambian la fecha, la incidencia no lo dice.
     * @que-deberia-ocurrir Que una incidencia resuelta reciba el paso del cambio y siga resuelta.
     * @por-que-ocurre La tarea salta el documento que ya tiene una incidencia suya.
     * @como-deberia-funcionar Añadir el paso con el estado que tiene la incidencia.
     */
    public function test_T10_unaIncidenciaResueltaRecibeElCambioYSigueResuelta(): void
    {
        [$pedido, $id] = $this->avisadoYCambiado();
        $num = (int) $this->incidenciasDe($pedido)[0]['id'];
        $this->db->query("UPDATE modulo_incidenciat SET estado = 'Resuelta' WHERE id = " . $num);

        $this->ejecutar($id);

        self::assertCount(2, $this->incidenciasDe($pedido));
        $estado = $this->db->query('SELECT estado FROM modulo_incidenciat WHERE id = ' . $num)->fetch_row()[0];
        self::assertSame('Resuelta', $estado);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group incidencias
     * @group medio
     *
     * @que-ocurre-hoy Con el responsable del aviso de baja, la incidencia va al de las tareas o, si tampoco está, al usuario 1.
     * @que-deberia-ocurrir Que, con las tareas sin asignar, la incidencia quede sin responsable.
     * @por-que-ocurre El responsable de repuesto es el usuario 1.
     * @como-deberia-funcionar Sin responsable activo, sin asignar.
     */
    public function test_T11_conElResponsableDeBajaYLasTareasSinAsignarQuedaSinResponsable(): void
    {
        $deBaja = $this->tareas->usuario('Responsable de baja', 'inactivo');
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/ConfiguracionTareas.php');
        (new \ConfiguracionTareas())->guardar(['responsable' => '0']);
        $pedido = $this->pedido($this->dia('+2 days'), $this->momento('-5 days'));
        $id = $this->aviso(-2, ['ultima' => $this->momento('-1 day')], $deBaja);

        $this->ejecutar($id);

        $incidencias = $this->incidenciasDe($pedido);
        self::assertCount(1, $incidencias);
        self::assertNull($incidencias[0]['id_responsable']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group defecto
     * @group avisos
     * @group medio
     *
     * @que-ocurre-hoy Con el responsable «Sin asignar» (0), la incidencia va al responsable de las tareas y el texto
     *   dice que el responsable del aviso está de baja.
     * @que-deberia-ocurrir Que quede sin responsable, para que la vean todos, y sin la nota.
     * @por-que-ocurre El 0 se trata como un responsable que no está activo.
     * @como-deberia-funcionar Distinguir el 0 elegido del responsable de baja.
     */
    public function test_T12_conElResponsableSinAsignarQuedaSinResponsableYSinLaNota(): void
    {
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/ConfiguracionTareas.php');
        (new \ConfiguracionTareas())->guardar(['responsable' => (string) $this->activador]);
        $pedido = $this->pedido($this->dia('+2 days'), $this->momento('-5 days'));
        $id = $this->aviso(-2, ['ultima' => $this->momento('-1 day')], 0);

        $this->ejecutar($id);

        $incidencias = $this->incidenciasDe($pedido);
        self::assertCount(1, $incidencias);
        self::assertNull($incidencias[0]['id_responsable']);
        self::assertStringNotContainsString('está de baja', $incidencias[0]['primer_mensaje']);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php
     *
     * @group esperado
     * @group avisos
     * @group medio
     *
     * @que-ocurre-hoy Una tarea guardada sin responsable avisa al responsable de las tareas, con la nota.
     * @que-deberia-ocurrir Lo mismo: no elegir responsable no es elegir «Sin asignar».
     * @por-que-ocurre Sin responsable guardado no hay a quién avisar.
     * @como-deberia-funcionar Sin el campo, como un responsable de baja.
     */
    public function test_T13_sinResponsableGuardadoVaAlDeLasTareas(): void
    {
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/ConfiguracionTareas.php');
        (new \ConfiguracionTareas())->guardar(['responsable' => (string) $this->activador]);
        $pedido = $this->pedido($this->dia('+2 days'), $this->momento('-5 days'));
        $id = $this->tareas->avisoPorFecha('Expedir pedidos', [
            'documento' => 'Pedido de cliente',
            'dias' => -2,
            'estados' => ['Sin guardar', 'Guardado'],
            'texto' => 'Expedir el pedido {número} de {cliente}, para el {fecha}',
        ], ['ultima' => $this->momento('-1 day'), 'activador' => $this->activador, 'activacion' => $this->momento('-30 days')]);

        $this->ejecutar($id);

        $incidencias = $this->incidenciasDe($pedido);
        self::assertCount(1, $incidencias);
        self::assertSame($this->activador, (int) $incidencias[0]['id_responsable']);
        self::assertStringContainsString('está de baja', $incidencias[0]['primer_mensaje']);
    }

    /**
     * Un pedido avisado hace días, al que después se le cambia la fecha a una cuyo momento cae en la
     * ventana siguiente.
     *
     * @return array{0:int,1:int} El pedido y la tarea.
     */
    private function avisadoYCambiado(): array
    {
        $pedido = $this->pedido($this->dia('-5 days'), $this->momento('-15 days'));
        $id = $this->aviso(0, ['ultima' => $this->momento('-10 days')]);
        $this->ejecutar($id);
        self::assertCount(1, $this->incidenciasDe($pedido), 'Precondición: el pedido está avisado');
        $this->db->query("UPDATE pedclit SET Fecha = '" . $this->dia('-2 days') . "' WHERE id = " . $pedido);
        $this->db->query("UPDATE tareas_cron SET ultima_ejecucion = '" . $this->momento('-3 days') . "' WHERE id = " . $id);

        return [$pedido, $id];
    }

    /** El último paso de una incidencia. */
    private function ultimoPaso(int $num): array
    {
        return $this->db->query('SELECT mensaje, datos FROM modulo_incidencia WHERE num_incidencia = ' . $num . ' ORDER BY id DESC LIMIT 1')->fetch_assoc();
    }

    /** Un pedido de cliente con su fecha y cuándo se creó. */
    private function pedido(string $fecha, string $creado, string $estado = 'Guardado'): int
    {
        $articulo = $this->ventas->articulo('Artículo del pedido');
        $pedido = $this->ventas->pedidoVentaCliente($articulo, 1, $fecha, ['estado' => $estado]);
        $this->tareas->creadoEl('pedclit', $pedido, $creado);

        return $pedido;
    }

    /** Un aviso de pedidos de cliente en Sin guardar y Guardado, activado por el activador del caso. */
    private function aviso(int $dias, array $opciones, ?int $responsable = null): int
    {
        return $this->tareas->avisoPorFecha('Expedir pedidos', [
            'documento' => 'Pedido de cliente',
            'dias' => $dias,
            'estados' => ['Sin guardar', 'Guardado'],
            'responsable' => $responsable ?? $this->responsable,
            'texto' => 'Expedir el pedido {número} de {cliente}, para el {fecha}',
        ], $opciones + ['activador' => $this->activador, 'activacion' => $this->momento('-30 days')]);
    }

    /** Lanza la tarea como el planificador: guarda su última ejecución al terminar. */
    private function ejecutar(int $id): void
    {
        $tareaCron = new \MTareasCron();
        $tarea = $tareaCron->leer($id);
        $resultado = (new \TareasCron(RUTA_TPVFOX))->lanzar(
            $tareaCron,
            $tarea,
            RUTA_TPVFOX . '/modulos/mod_tareas_cron/tareas/AvisosPorFechaTarea.php',
            \MTareasCron::ESTADO_ACTIVO,
            date('Y-m-d H:i:s')
        );
        self::assertSame('ok', $resultado['resultado'], 'La tarea termina bien: ' . $resultado['mensaje']);
    }

    private function incidenciasDe(int $pedido): array
    {
        return $this->tareas->incidenciasAdjuntasA('mod_ventas', 'pedido', $pedido);
    }

    private function numeroDe(int $pedido): string
    {
        return (string) $this->db->query('SELECT Numpedcli FROM pedclit WHERE id = ' . $pedido)->fetch_row()[0];
    }

    /** Un día relativo a hoy, como Y-m-d. */
    private function dia(string $relativo): string
    {
        return date('Y-m-d', strtotime($relativo));
    }

    /** Un momento relativo a ahora, como Y-m-d H:i:s. */
    private function momento(string $relativo): string
    {
        return date('Y-m-d H:i:s', strtotime($relativo));
    }
}
