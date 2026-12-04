<?php

/**
 * La ficha de una incidencia, presentada para leerla: la cabecera en un panel con el estado de color, cada paso en su
 * tarjeta con el mensaje en un bloque de lectura, y los botones con su jerarquía.
 *
 * La ficha se pinta en un PHP aparte, desde la carpeta del módulo, con la sesión del usuario de pruebas; la incidencia
 * se da de alta en esa conexión, dentro de una transacción que no se confirma.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class PresentacionFichaIncidenciasIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private string $username;

    private string $nombre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->idUsuario = (new Siembra($this->db))->usuarioPorDefecto();
        $fila = $this->db->query("SELECT username, nombre FROM usuarios WHERE id = {$this->idUsuario}")->fetch_row();
        $this->username = (string) $fila[0];
        $this->nombre = (string) $fila[1];
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/template/view_incidencia.php
     * @codigo-afectado modulos/mod_incidencias/incidencia.php
     *
     * @group defecto
     * @group presentacion
     * @group bajo
     *
     * @que-ocurre-hoy La cabecera enseña el estado, el responsable y la fecha en cajas de formulario: el estado no
     *   destaca y parece que se puede escribir.
     * @que-deberia-ocurrir Un panel con el estado como etiqueta de su color y lo demás como texto.
     * @por-que-ocurre La cabecera se pinta con cajas de solo lectura.
     * @como-deberia-funcionar Abierta amarillo, En espera azul claro, Resuelta verde; uno de antes, gris. La fecha con
     *   el formato del programa.
     */
    public function test_laCabeceraEsUnPanelConElEstadoDeSuColor(): void
    {
        $colores = ['Abierta' => 'label-warning', 'En espera' => 'label-info', 'Resuelta' => 'label-success', 'No resuelto' => 'label-default'];
        foreach ($colores as $estado => $clase) {
            $html = $this->pintar([
                $this->cabecera($estado),
                $this->anotacion('De qué va', $estado, '2026-01-02 10:03:04'),
            ]);

            self::assertStringContainsString('<div class="panel panel-default" id="cabeceraIncidencia">', $html, $estado);
            self::assertStringContainsString('<span class="label ' . $clase . '" id="estadoIncidencia">' . $estado . '</span>', $html, $estado);
        }
        self::assertStringContainsString('<p id="responsableIncidencia">' . htmlspecialchars($this->nombre, ENT_QUOTES) . '</p>', $html);
        self::assertStringContainsString('<p id="fechaIncidencia">02-01-2026 10:03:04</p>', $html);
        self::assertStringNotContainsString('<input type="text" id="estadoIncidencia"', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/template/view_incidencia.php
     *
     * @group defecto
     * @group presentacion
     * @group bajo
     *
     * @que-ocurre-hoy Cada paso es un bloque de cajas igual a los demás, con el mismo `id` en cada uno.
     * @que-deberia-ocurrir Una tarjeta por paso: «Paso N», quién lo dio y su estado de color; la fecha, a quién la pasa y
     *   los días; de dónde. Sin cajas ni `id` repetidos.
     * @por-que-ocurre Los pasos se pintan como un formulario de solo lectura.
     * @como-deberia-funcionar Una lista con una tarjeta por paso, y clases en lugar de `id`.
     */
    public function test_cadaPasoEsUnaTarjeta(): void
    {
        $html = $this->pintar([
            $this->cabecera('Resuelta'),
            $this->anotacion('Primero', 'Abierta', '2026-01-02 10:03:04', $this->idUsuario),
            $this->anotacion('Segundo', 'Resuelta', '2026-01-05 10:03:04'),
        ]);
        $usuario = htmlspecialchars($this->username, ENT_QUOTES);

        self::assertSame(2, substr_count($html, '<li class="paso-incidencia">'));
        self::assertStringContainsString('<ol class="historial-incidencia" aria-label="Historial de la incidencia">', $html);
        self::assertStringContainsString('<h4>Paso 1: <span class="pasoUsuario">' . $usuario . '</span> <span class="label label-warning pasoEstado">Abierta</span></h4>', $html);
        self::assertStringContainsString('<p class="paso-cuando">02-01-2026 10:03:04 · la pasa a <span class="pasoAsignado">' . $usuario . '</span> · la tuvo 3 días</p>', $html);
        self::assertStringContainsString('<h4>Paso 2: <span class="pasoUsuario">' . $usuario . '</span> <span class="label label-success pasoEstado">Resuelta</span></h4>', $html);
        self::assertMatchesRegularExpression('#<p class="paso-cuando">05-01-2026 10:03:04 · la tuvo \d+ días</p>#', $html);
        self::assertStringContainsString('<strong>Desde:</strong> mod_incidencia</div>', $html);
        self::assertStringNotContainsString('<textarea', $html);
        self::assertStringNotContainsString('<input type="text"', $html);
        self::assertStringNotContainsString('id="Estado"', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/template/view_incidencia.php
     *
     * @group defecto
     * @group presentacion
     * @group bajo
     *
     * @que-ocurre-hoy El mensaje sale en un área de texto de tamaño fijo, que parece editable.
     * @que-deberia-ocurrir Un bloque de lectura, con el texto escapado y sus saltos de línea.
     * @por-que-ocurre Se usa un `textarea` de solo lectura.
     * @como-deberia-funcionar Un `div` con su clase; los saltos los respeta la hoja de estilos.
     */
    public function test_elMensajeVaEnUnBloqueDeLectura(): void
    {
        $html = $this->pintar([
            $this->cabecera('Abierta'),
            $this->anotacion("Línea uno\n<b>dos</b>", 'Abierta', '2026-01-02 10:03:04'),
        ]);

        self::assertStringContainsString("<div class=\"mensaje-incidencia\">Línea uno\n&lt;b&gt;dos&lt;/b&gt;</div>", $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/template/view_incidencia.php
     *
     * @group defecto
     * @group presentacion
     * @group bajo
     *
     * @que-ocurre-hoy «Volver Atrás» y «Responder incidencia» son dos enlaces iguales.
     * @que-deberia-ocurrir «Volver atrás», botón secundario; «Responder incidencia», principal, con su llamada. Sin
     *   permiso de responder, solo el primero.
     * @por-que-ocurre Son enlaces sin clase.
     * @como-deberia-funcionar Los botones de Bootstrap, uno encima de otro.
     */
    public function test_losBotonesTienenSuJerarquia(): void
    {
        $preparacion = [$this->cabecera('Abierta'), $this->anotacion('Con botones', 'Abierta', '2026-01-02 10:03:04')];
        $conPermiso = $this->pintar($preparacion);
        $sinPermiso = $this->pintar(array_merge($preparacion, ["UPDATE permisos SET permiso = 0 WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_incidencias' AND vista = 'incidencia.php' AND accion = 'responder'"]));

        self::assertStringContainsString('<a href="./ListadoIncidencias.php" class="btn btn-default btn-block">Volver atrás</a>', $conPermiso);
        self::assertMatchesRegularExpression("#<a class=\"btn btn-primary btn-block\" role=\"button\" onclick=\"abrirModalIndicencia\('incidencia' , configuracion, \d+\);\">Responder incidencia</a>#", $conPermiso);
        self::assertStringContainsString('<a href="./ListadoIncidencias.php" class="btn btn-default btn-block">Volver atrás</a>', $sinPermiso);
        self::assertStringNotContainsString('Responder incidencia', $sinPermiso);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/template/view_incidencia.php
     * @codigo-afectado modulos/mod_incidencias/css/mod_incidencias.css
     *
     * @group defecto
     * @group presentacion
     * @group bajo
     *
     * @que-ocurre-hoy El módulo no tiene hoja de estilos.
     * @que-deberia-ocurrir La suya, en `css/`, enlazada con su marca de versión, con las clases de la ficha.
     * @por-que-ocurre La ficha solo usa Bootstrap.
     * @como-deberia-funcionar `css/mod_incidencias.css`, con `?v=` y `filemtime()`.
     */
    public function test_laFichaEnlazaSuHojaDeEstilos(): void
    {
        $html = $this->pintar([$this->cabecera('Abierta'), $this->anotacion('Con estilos', 'Abierta', '2026-01-02 10:03:04')]);
        $hoja = RUTA_TPVFOX . '/modulos/mod_incidencias/css/mod_incidencias.css';

        self::assertMatchesRegularExpression('#<link rel="stylesheet" href="[^"]*/modulos/mod_incidencias/css/mod_incidencias\.css\?v=\d+">#', $html);
        self::assertStringContainsString('<div class="container vista-incidencia">', $html);
        self::assertFileExists($hoja);
        $css = (string) file_get_contents($hoja);
        foreach (['.vista-incidencia', '.paso-incidencia', '.mensaje-incidencia', 'white-space: pre-wrap', '@media (max-width: 767px)'] as $regla) {
            self::assertStringContainsString($regla, $css);
        }
    }

    /** La cabecera de la incidencia nueva, con el usuario de pruebas como responsable y creador. */
    private function cabecera(string $estado): string
    {
        return "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, '$estado', {$this->idUsuario}, {$this->idUsuario}, '2026-01-02 10:03:04', 'mod_incidencia', NOW())";
    }

    /** Una anotación de la incidencia nueva, del usuario de pruebas. */
    private function anotacion(string $mensaje, string $estado, string $fecha, ?int $asignado = null): string
    {
        return sprintf(
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado) VALUES (@num, '%s', %d, 'mod_incidencia', '%s', '{}', '%s', %s)",
            $fecha,
            $this->idUsuario,
            $this->db->real_escape_string($mensaje),
            $estado,
            $asignado === null ? 'NULL' : (string) $asignado
        );
    }

    /**
     * Pinta la ficha de la incidencia nueva con la sesión del usuario de pruebas y sus permisos, en una transacción que
     * no se confirma.
     *
     * @param list<string> $preparacion
     */
    private function pintar(array $preparacion): string
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => 1, 'razonsocial' => 'Tienda de pruebas'],
        ];
        $ruta = '/TPVFox/modulos/mod_incidencias/incidencia.php';
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export($ruta, true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_incidencias', true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_incidencias\'");'
            . ' $BDTpv->query("SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1");'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $_GET = array("id" => (string) $BDTpv->query("SELECT @num")->fetch_row()[0]);'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include "incidencia.php";';

        $errores = (string) tempnam(sys_get_temp_dir(), 'ficha');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        unlink($errores);

        return implode("\n", $salida);
    }
}
