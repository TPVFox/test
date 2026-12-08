<?php

/**
 * Lo que pintan las funciones de `modulos/mod_tareas_cron/funciones.php` para la ficha de una tarea,
 * sin consultar la base: el nombre de cada tarea, el selector y los campos de la tarea.
 *
 * Otros módulos declaran funciones con el mismo nombre: cada caso corre en su propio proceso.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModTareasCron;

use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class FuncionesTareasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once RUTA_TPVFOX . '/app/helpers.php';
        require_once RUTA_TPVFOX . '/modulos/mod_tareas_cron/funciones.php';
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/funciones.php
     *
     * @group esperado
     * @group selector
     * @group bajo
     *
     * @que-ocurre-hoy El selector enseña el nombre de la clase, todo junto: «AvisosPorFechaTarea».
     * @que-deberia-ocurrir Que enseñe el nombre partido por mayúsculas, sin «Tarea» al final y en
     *   minúsculas desde la segunda palabra.
     * @por-que-ocurre El selector escribe la clase tal cual.
     * @como-deberia-funcionar Componer el nombre de la tarea a partir de su clase.
     */
    public function test_T1_elNombreDeLaTareaPartidoPorMayusculas(): void
    {
        self::assertSame('Avisos por fecha', \nombreDeLaTarea('AvisosPorFechaTarea'));
        self::assertSame('Acumulado compras', \nombreDeLaTarea('AcumuladoComprasTarea'));
        self::assertSame('Ultimo precio compra', \nombreDeLaTarea('UltimoPrecioCompraTarea'));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/funciones.php
     *
     * @group esperado
     * @group selector
     * @group bajo
     *
     * @que-ocurre-hoy El selector enseña el nombre de la clase.
     * @que-deberia-ocurrir Que cada opción enseñe el nombre de la tarea y guarde su clase.
     * @por-que-ocurre El selector escribe la clase como texto de la opción.
     * @como-deberia-funcionar El nombre de la tarea como texto; la clase, como valor.
     */
    public function test_T2_elSelectorEnsenaElNombreYGuardaLaClase(): void
    {
        $html = \htmlTareaDeLaFicha(['AvisosPorFechaTarea' => ['descripcion' => 'Avisa', 'campos' => []]], 'AvisosPorFechaTarea', [], []);

        self::assertMatchesRegularExpression('/<option value="AvisosPorFechaTarea"[^>]*>Avisos por fecha<\/option>/', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/funciones.php
     *
     * @group esperado
     * @group ficha
     * @group medio
     *
     * @que-ocurre-hoy Los campos de la tarea salen estrechos: el texto de un aviso no se lee entero.
     * @que-deberia-ocurrir Que ocupen el ancho de su columna, como los demás campos de la ficha.
     * @por-que-ocurre Se pintan sin la clase `form-control`.
     * @como-deberia-funcionar Darles la clase `form-control`.
     */
    public function test_T3_losCamposDeLaTareaOcupanSuColumna(): void
    {
        $usuarios = [['id' => 1, 'nombre' => 'Admin']];
        foreach ([
            ['nombre' => 'texto', 'etiqueta' => 'Texto', 'tipo' => 'texto'],
            ['nombre' => 'dias', 'etiqueta' => 'Días', 'tipo' => 'numero'],
            ['nombre' => 'documento', 'etiqueta' => 'Documento', 'tipo' => 'lista', 'opciones' => ['A', 'B']],
            ['nombre' => 'responsable', 'etiqueta' => 'Responsable', 'tipo' => 'usuario'],
            ['nombre' => 'dia', 'etiqueta' => 'Día', 'tipo' => 'fecha'],
        ] as $campo) {
            $html = \htmlCampoTarea('Tarea', $campo, '', $usuarios);
            self::assertMatchesRegularExpression('/<(input|select)[^>]*class="form-control"/', $html, 'Campo de tipo ' . $campo['tipo']);
        }
    }

    /**
     * TQB/CC-2026-045: el texto de «Caducar aplicados» no cabe en una línea.
     *
     * @como-deberia-funcionar Un campo `textolargo` se pinta como un cuadro de varias líneas, con su valor dentro.
     */
    public function test_T4_unTextoLargoSePintaEnVariasLineas(): void
    {
        $campo = ['nombre' => 'texto', 'etiqueta' => 'Texto', 'tipo' => 'textolargo'];
        $html = \htmlCampoTarea('Tarea', $campo, 'Caducó a los {días} días & <más>', []);
        self::assertMatchesRegularExpression('/<textarea[^>]*class="form-control"[^>]*name="parametros\[Tarea\]\[texto\]"[^>]*rows="[0-9]+"[^>]*>Caducó a los \{días\} días &amp; &lt;más&gt;<\/textarea>/u', $html);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_tareas_cron/funciones.php
     *
     * @group defecto
     * @group ficha
     * @group medio
     *
     * @que-ocurre-hoy El responsable de una tarea solo puede ser un usuario.
     * @que-deberia-ocurrir Que se pueda dejar «Sin asignar», como el de la configuración de tareas.
     * @por-que-ocurre El desplegable solo pinta los usuarios activos.
     * @como-deberia-funcionar Una primera opción «Sin asignar: la ven todos», con valor 0.
     */
    public function test_T5_elResponsableSePuedeDejarSinAsignar(): void
    {
        $campo = ['nombre' => 'responsable', 'etiqueta' => 'Responsable', 'tipo' => 'usuario'];
        $usuarios = [['id' => 1, 'nombre' => 'Admin']];

        $html = \htmlCampoTarea('Tarea', $campo, '0', $usuarios);

        self::assertMatchesRegularExpression('/<select[^>]*>\s*<option value="0" selected>Sin asignar: la ven todos<\/option><option value="1" >Admin<\/option>/u', $html);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_tareas_cron/funciones.php
     *
     * @group defecto
     * @group ficha
     * @group bajo
     *
     * @que-ocurre-hoy «Ver» enseña el responsable «Sin asignar» como un 0.
     * @que-deberia-ocurrir Que diga «Sin asignar».
     * @por-que-ocurre Busca el 0 entre los usuarios y no lo encuentra.
     * @como-deberia-funcionar Nombrar el 0 «Sin asignar».
     */
    public function test_T6_verNombraElResponsableSinAsignar(): void
    {
        $campo = ['nombre' => 'responsable', 'etiqueta' => 'Responsable', 'tipo' => 'usuario'];
        $usuarios = [['id' => 1, 'nombre' => 'Admin']];

        self::assertSame('Sin asignar', \textoValorCampo($campo, 0, $usuarios));
        self::assertSame('Admin', \textoValorCampo($campo, 1, $usuarios));
    }
}
