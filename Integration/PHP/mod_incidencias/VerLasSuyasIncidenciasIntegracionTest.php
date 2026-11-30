<?php

/**
 * Cada uno ve y escribe en las suyas: las que tiene, las que creó y aquellas en las que dio un paso. Todas, Sin asignar
 * y cualquier ficha, con la acción VerTodas. Escriben su responsable, quien la creó y quien tiene VerTodas.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class VerLasSuyasIncidenciasIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;

    private int $idUsuario;

    private int $idOtro;

    private string $marca;

    private int $siguiente = 0;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->siembra = new Siembra($this->db);
        $this->idUsuario = $this->siembra->usuarioPorDefecto();
        $this->idOtro = (int) $this->db->query("SELECT MIN(id) FROM usuarios WHERE id <> {$this->idUsuario} AND estado = 'activo'")->fetch_row()[0];
        $this->marca = 'suy' . bin2hex(random_bytes(3));
        $this->sesionOriginal = $_SESSION ?? null;
        $_SESSION = ['usuarioTpv' => ['id' => $this->idUsuario, 'nombre' => 'Persona de pruebas']];
    }

    protected function tearDown(): void
    {
        if ($this->sesionOriginal === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sesionOriginal;
        }
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/acces.xml
     *
     * @group defecto
     * @group permisos
     * @group alto
     *
     * @que-ocurre-hoy No hay forma de separar a quien ve todas las incidencias del resto: quien abre el listado las ve
     *   todas.
     * @que-deberia-ocurrir Una acción VerTodas, negada por defecto; el administrador la tiene siempre.
     * @por-que-ocurre `acces.xml` no la declara.
     * @como-deberia-funcionar La acción en la vista del listado, a 0.
     */
    public function test_verTodasEstaNegadaPorDefecto(): void
    {
        $acces = (string) file_get_contents(RUTA_TPVFOX . '/modulos/mod_incidencias/acces.xml');

        self::assertStringContainsString('<accion nombre="VerTodas" descripcion="Ver todas" permiso="0"></accion>', $acces);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     * @codigo-afectado modulos/mod_incidencias/ListadoIncidencias.php
     *
     * @group defecto
     * @group permisos
     * @group alto
     *
     * @que-ocurre-hoy Cualquiera que abre el listado ve las incidencias de todos.
     * @que-deberia-ocurrir Sin VerTodas, «Todas las mías»: las que tiene, las que creó, aquellas en las que escribió o
     *   que le pasaron en algún paso, también resueltas; ninguna ajena.
     * @por-que-ocurre El listado no filtra por quien lo mira.
     * @como-deberia-funcionar La vista `suyas`, con esa condición.
     */
    public function test_lasSuyasSonLasDeSuResponsableSuCreadorYSusPasos(): void
    {
        $preparacion = $this->casos();

        $html = $this->pintar('ListadoIncidencias.php', ['vista' => 'suyas', 'buscar' => $this->marca], $preparacion);

        foreach (['responsable', 'creada', 'escribio', 'pasada', 'resuelta'] as $suya) {
            self::assertStringContainsString($this->marca . ' ' . $suya . '<', $html, "La $suya es suya");
        }
        self::assertStringNotContainsString($this->marca . ' ajena<', $html, 'La ajena, no');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/ListadoIncidencias.php
     *
     * @group defecto
     * @group permisos
     * @group alto
     *
     * @que-ocurre-hoy El listado se abre en Todas, y Todas y Sin asignar están para cualquiera.
     * @que-deberia-ocurrir Sin VerTodas, se abre en Mis incidencias; Todas y Sin asignar no se ofrecen, y pedirlas por
     *   la dirección da Mis incidencias.
     * @por-que-ocurre Las vistas no miran el permiso.
     * @como-deberia-funcionar Las vistas, según VerTodas.
     */
    public function test_sinVerTodasElListadoSeAbreEnLasMiasSinTodasNiSinAsignar(): void
    {
        $preparacion = $this->casos();

        $porDefecto = $this->pintar('ListadoIncidencias.php', ['buscar' => $this->marca], $preparacion);
        $todas = $this->pintar('ListadoIncidencias.php', ['vista' => 'todas', 'buscar' => $this->marca], $preparacion);

        self::assertStringContainsString('<a class="btn btn-primary" href="./ListadoIncidencias.php?vista=mias">', $porDefecto, 'Se abre en Mis incidencias');
        self::assertStringNotContainsString('vista=todas"', $porDefecto, 'Sin Todas');
        self::assertStringNotContainsString('vista=sinasignar"', $porDefecto, 'Sin Sin asignar');
        self::assertStringNotContainsString($this->marca . ' ajena<', $todas, 'Pedir Todas no enseña las ajenas');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/ListadoIncidencias.php
     *
     * @group defecto
     * @group permisos
     * @group alto
     *
     * @que-ocurre-hoy Quien abre el listado ve todas: no cambia para quien tiene VerTodas.
     * @que-deberia-ocurrir Con VerTodas, se abre en Todas, con las ajenas, y ofrece Sin asignar.
     * @por-que-ocurre —
     * @como-deberia-funcionar Las vistas, según VerTodas.
     */
    public function test_conVerTodasElListadoSeAbreEnTodas(): void
    {
        $preparacion = [...$this->casos(), ...$this->conVerTodas()];

        $html = $this->pintar('ListadoIncidencias.php', ['buscar' => $this->marca], $preparacion);

        self::assertStringContainsString($this->marca . ' ajena<', $html);
        self::assertStringContainsString('vista=sinasignar"', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/incidencia.php
     *
     * @group defecto
     * @group permisos
     * @group alto
     *
     * @que-ocurre-hoy Cualquiera abre la ficha de cualquier incidencia por su número.
     * @que-deberia-ocurrir Sin VerTodas, la ficha de una ajena avisa y no la enseña; la de una suya, sí; con VerTodas,
     *   todas.
     * @por-que-ocurre La ficha no mira de quién es.
     * @como-deberia-funcionar Las suyas o VerTodas.
     */
    public function test_laFichaDeUnaAjenaSoloConVerTodas(): void
    {
        $preparacion = $this->casos();

        $ajena = $this->pintar('incidencia.php', ['id' => ':n5'], $preparacion);
        $suya = $this->pintar('incidencia.php', ['id' => ':n2'], $preparacion);
        $conVerTodas = $this->pintar('incidencia.php', ['id' => ':n5'], [...$preparacion, ...$this->conVerTodas()]);

        self::assertStringContainsString('No puede ver esta incidencia.', $ajena);
        self::assertStringNotContainsString($this->marca . ' ajena', $ajena);
        self::assertStringContainsString($this->marca . ' escribio', $suya, 'En la que escribió un paso, sí');
        self::assertStringContainsString($this->marca . ' ajena', $conVerTodas);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/incidencia.php
     *
     * @group defecto
     * @group permisos
     * @group alto
     *
     * @que-ocurre-hoy Cualquiera con el permiso de responder responde cualquier incidencia.
     * @que-deberia-ocurrir «Responder» solo a su responsable, a quien la creó y a quien tiene VerTodas; quien solo dio
     *   un paso la ve, pero no escribe.
     * @por-que-ocurre La ficha solo mira el permiso de responder.
     * @como-deberia-funcionar El permiso y, además, ser uno de los tres.
     */
    public function test_responderSoloSuResponsableQuienLaCreoYVerTodas(): void
    {
        $preparacion = $this->casos();

        $responsable = $this->pintar('incidencia.php', ['id' => ':n0'], $preparacion);
        $creada = $this->pintar('incidencia.php', ['id' => ':n1'], $preparacion);
        $soloUnPaso = $this->pintar('incidencia.php', ['id' => ':n2'], $preparacion);
        $conVerTodas = $this->pintar('incidencia.php', ['id' => ':n2'], [...$preparacion, ...$this->conVerTodas()]);

        self::assertStringContainsString('Responder incidencia</a>', $responsable);
        self::assertStringContainsString('Responder incidencia</a>', $creada);
        self::assertStringNotContainsString('Responder incidencia</a>', $soloUnPaso);
        self::assertStringContainsString('Responder incidencia</a>', $conVerTodas);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group permisos
     * @group alto
     *
     * @que-ocurre-hoy La orden de guardar acepta la respuesta de cualquiera con el permiso de responder.
     * @que-deberia-ocurrir Rechazar a quien no es su responsable, ni la creó, ni tiene VerTodas, con su mensaje.
     * @por-que-ocurre La orden solo mira el permiso de responder.
     * @como-deberia-funcionar Lo mismo que la ficha, en la orden.
     */
    public function test_guardarRechazaAQuienNoPuedeEscribir(): void
    {
        $this->ejecutar($this->casos());
        $soloUnPaso = $this->numero(2);
        $responsable = $this->numero(0);
        $incidencias = new \ClaseIncidencia($this->db);
        $respuesta = fn (int $numero): array => ['numIncidencia' => (string) $numero, 'dedonde' => 'incidencia', 'datos' => '{"vista":"incidencia"}', 'estado' => '0', 'mensaje' => $this->marca . ' respuesta'];

        $rechazada = $incidencias->guardarDesde('mod_incidencia', $respuesta($soloUnPaso), $this->permisos(false));
        $aceptada = $incidencias->guardarDesde('mod_incidencia', $respuesta($responsable), $this->permisos(false));
        $conVerTodas = $incidencias->guardarDesde('mod_incidencia', $respuesta($soloUnPaso), $this->permisos(true));

        self::assertSame('Solo su responsable, quien la creó o quien puede ver todas escribe en esta incidencia.', $rechazada['error'] ?? null);
        self::assertGreaterThan(0, (int) ($aceptada['id'] ?? 0));
        self::assertGreaterThan(0, (int) ($conVerTodas['id'] ?? 0));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy «Añadir a» ofrece las abiertas de todos.
     * @que-deberia-ocurrir Sin VerTodas, solo aquellas en las que puede escribir.
     * @por-que-ocurre La lista no mira quién la pide.
     * @como-deberia-funcionar Las abiertas de las que es responsable o que creó.
     */
    public function test_anadirASoloOfreceAquellasEnLasQuePuedeEscribir(): void
    {
        $this->ejecutar($this->casos());
        $incidencias = new \ClaseIncidencia($this->db);

        $html = (string) ($incidencias->abrirDesde('mod_compras', ['dedonde' => 'albaran', 'idReal' => '31'], $this->permisos(false))['html'] ?? '');

        self::assertStringContainsString('value="' . $this->numero(0) . '"', $html, 'De la que es responsable');
        self::assertStringContainsString('value="' . $this->numero(1) . '"', $html, 'La que creó');
        self::assertStringNotContainsString('value="' . $this->numero(2) . '"', $html, 'En la que solo dio un paso, no');
        self::assertStringNotContainsString('value="' . $this->numero(5) . '"', $html, 'La ajena, no');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy Un documento enseña todas sus incidencias: no cambia.
     * @que-deberia-ocurrir Que siga enseñándolas, también las ajenas: avisan sobre él.
     * @por-que-ocurre —
     * @como-deberia-funcionar Las adjuntas no filtran por quien mira.
     */
    public function test_unDocumentoEnsenaSusIncidenciasAunqueSeanAjenas(): void
    {
        $this->ejecutar($this->casos());

        $adjuntas = (new \ClaseIncidencia($this->db))->incidenciasAdjuntas(31, 'mod_compras', 'albaran');

        self::assertContains($this->marca . ' ajena', array_column($adjuntas, 'mensaje'));
    }

    /**
     * Seis incidencias, sus números en `@n0` a `@n5`: n0, de la que soy responsable; n1, la que creé y pasé; n2, de
     * otro, en la que escribí un paso; n3, de otro, que me pasaron y pasé; n4, la que creé, resuelta; n5, ajena, del
     * albarán 31.
     *
     * @return list<string>
     */
    private function casos(): array
    {
        $yo = $this->idUsuario;
        $otro = $this->idOtro;

        return [
            ...$this->incidencia('responsable', 'Abierta', $otro, $yo),
            ...$this->incidencia('creada', 'Abierta', $yo, $otro),
            ...$this->incidencia('escribio', 'Abierta', $otro, $otro),
            $this->anotacion(2, $yo, null),
            ...$this->incidencia('pasada', 'Abierta', $otro, $otro),
            $this->anotacion(3, $otro, $yo),
            $this->anotacion(3, $yo, $otro),
            ...$this->incidencia('resuelta', 'Resuelta', $yo, $yo),
            ...$this->incidencia('ajena', 'Abierta', $otro, $otro, 'albaran', 31),
        ];
    }

    /**
     * Una incidencia con su cabecera y su primera anotación; su número queda en `@nN`.
     *
     * @return list<string>
     */
    private function incidencia(string $mensaje, string $estado, int $creador, int $responsable, ?string $vista = null, ?int $documento = null): array
    {
        $clave = '@n' . $this->siguiente++;
        $origen = $vista === null ? 'mod_incidencia' : 'mod_compras';
        $vistaSql = $vista === null ? 'NULL' : "'$vista'";
        $documentoSql = $documento === null ? 'NULL' : (string) $documento;
        $datos = $documento === null ? '{}' : '{"vista":"' . $vista . '","idReal":"' . $documento . '"}';

        return [
            'SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1',
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, '$estado', $responsable, $creador, NOW(), '$origen', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado, vista, id_documento) VALUES (@num, NOW(), $creador, '$origen', '{$this->marca} $mensaje', '$datos', '$estado', $responsable, $vistaSql, $documentoSql)",
            "SET $clave = @num",
        ];
    }

    /** Un paso más en la incidencia `@nN`, de `$autor`, que fija `$asignado` (o no fija ninguno). */
    private function anotacion(int $n, int $autor, ?int $asignado): string
    {
        $asignadoSql = $asignado === null ? 'NULL' : (string) $asignado;

        return "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado) VALUES (@n$n, NOW(), $autor, 'incidencia', '{$this->marca} paso', '{}', 'Abierta', $asignadoSql)";
    }

    /**
     * La acción VerTodas, concedida al usuario de pruebas.
     *
     * @return list<string>
     */
    private function conVerTodas(): array
    {
        return [
            "DELETE FROM permisos WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_incidencias' AND accion = 'VerTodas'",
            "INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES ({$this->idUsuario}, 'mod_incidencias', 'ListadoIncidencias.php', 'VerTodas', 1)",
        ];
    }

    /** @param list<string> $sentencias */
    private function ejecutar(array $sentencias): void
    {
        foreach ($sentencias as $sql) {
            $this->db->query($sql);
        }
    }

    private function numero(int $n): int
    {
        return (int) $this->db->query("SELECT @n$n")->fetch_row()[0];
    }

    /** Un permiso que concede responder y crear, y VerTodas según se pida. */
    private function permisos(bool $verTodas): object
    {
        return new class ($verTodas) {
            public function __construct(private bool $verTodas)
            {
            }

            public function getAccion($accion, $vista = []): int
            {
                return $accion === 'VerTodas' ? (int) $this->verTodas : 1;
            }
        };
    }

    /**
     * Pinta una pantalla del módulo con la sesión del usuario de pruebas —del grupo 1, no administrador—, en una
     * transacción que no se confirma. Un valor `:nN` de la dirección se sustituye por el número de `@nN`.
     *
     * @param array<string,string> $direccion
     * @param list<string> $preparacion
     */
    private function pintar(string $pantalla, array $direccion, array $preparacion): string
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => 1, 'razonsocial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $ruta = '/TPVFox/modulos/mod_incidencias/' . $pantalla;
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export($ruta, true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_incidencias', true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_incidencias\' AND (accion IS NULL OR accion <> \'VerTodas\')");'
            . ' $BDTpv->query("DELETE FROM permisos WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_incidencias\' AND accion = \'VerTodas\'");'
            . ' $BDTpv->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (' . $this->idUsuario . ', \'mod_incidencias\', \'ListadoIncidencias.php\', \'VerTodas\', 0)");'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $_GET = ' . var_export($direccion, true) . ';'
            . ' foreach ($_GET as $k => $v) { if (preg_match("/^:n(\\\\d+)$/", $v, $m)) { $_GET[$k] = (string) $BDTpv->query("SELECT @n" . $m[1])->fetch_row()[0]; } }'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include ' . var_export($pantalla, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'suyas');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        unlink($errores);

        return implode("\n", $salida);
    }
}
