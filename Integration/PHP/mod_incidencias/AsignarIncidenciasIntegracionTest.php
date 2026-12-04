<?php

/**
 * Asignar las incidencias: el responsable de una incidencia nueva, las vistas y las columnas del listado, la cabecera de
 * la ficha, el aviso del menú y las sin resolver de la ficha de usuario.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class AsignarIncidenciasIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private int $idOtro;

    private string $marca;

    /** La clave de la siguiente incidencia preparada, `:nN`: cada prueba empieza en 0. */
    private int $siguiente = 0;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->idUsuario = (new Siembra($this->db))->usuarioPorDefecto();
        $this->idOtro = (int) $this->db->query("SELECT MIN(id) FROM usuarios WHERE id <> {$this->idUsuario} AND estado = 'activo'")->fetch_row()[0];
        $this->marca = 'asig' . bin2hex(random_bytes(3));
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
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy Una incidencia nueva sin usuario elegido —la ventana sin selector— queda sin responsable.
     * @que-deberia-ocurrir Que la tenga quien la crea: toda incidencia tiene responsable.
     * @por-que-ocurre El responsable solo sale del usuario elegido.
     * @como-deberia-funcionar Sin usuario elegido, el de la sesión.
     */
    public function test_unaIncidenciaNuevaSinResponsableEsDeQuienLaCrea(): void
    {
        $alta = (new \ClaseIncidencia($this->db))->guardarDesde('mod_compras', ['datos' => '{"vista":"albaran","idReal":"31"}', 'mensaje' => 'Sin elegir', 'estado' => '0'], $this->permisos());
        $numero = (int) $this->db->query('SELECT num_incidencia FROM modulo_incidencia WHERE id = ' . (int) ($alta['id'] ?? 0))->fetch_row()[0];

        self::assertSame((string) $this->idUsuario, $this->db->query("SELECT id_responsable FROM modulo_incidenciat WHERE id = $numero")->fetch_row()[0] ?? null);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/ListadoIncidencias.php
     *
     * @group defecto
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy El listado enseña todas las incidencias, sin responsable: nadie tiene una lista de lo suyo.
     * @que-deberia-ocurrir Las vistas Mis incidencias (las mías y las sin asignar, sin resolver), Sin asignar (sin responsable y sin
     *   resolver) y Creadas por mí, además de Todas.
     * @por-que-ocurre El listado no conoce el responsable.
     * @como-deberia-funcionar Cada vista, por la dirección, sobre la cabecera de cada incidencia.
     */
    public function test_cadaVistaDelListadoEnsenaLasSuyas(): void
    {
        $preparacion = [
            ...$this->incidencia('mia-abierta', 'Abierta', $this->idUsuario, $this->idOtro),
            ...$this->incidencia('mia-resuelta', 'Resuelta', $this->idUsuario, $this->idOtro),
            ...$this->incidencia('sin-asignar', 'Abierta', null, $this->idOtro),
            ...$this->incidencia('de-otro-creada-por-mi', 'En espera', $this->idOtro, $this->idUsuario),
        ];
        $esperado = ['mias' => ['mia-abierta', 'sin-asignar'], 'sinasignar' => ['sin-asignar'], 'creadas' => ['de-otro-creada-por-mi'],
            'todas' => ['mia-abierta', 'mia-resuelta', 'sin-asignar', 'de-otro-creada-por-mi']];

        foreach ($esperado as $vista => $mensajes) {
            $html = $this->pintar('mod_incidencias', 'ListadoIncidencias.php', ['vista' => $vista], $preparacion)['html'];
            foreach (['mia-abierta', 'mia-resuelta', 'sin-asignar', 'de-otro-creada-por-mi'] as $mensaje) {
                self::assertSame(in_array($mensaje, $mensajes, true), str_contains($html, $this->marca . ' ' . $mensaje), "$vista: $mensaje");
            }
        }
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/ListadoIncidencias.php
     *
     * @group defecto
     * @group asignar
     * @group bajo
     *
     * @que-ocurre-hoy El listado enseña la última respuesta y quién la escribió, no de qué va ni quién la tiene.
     * @que-deberia-ocurrir Que enseñe de qué va —el primer mensaje—, el responsable, el estado y los días que lleva;
     *   y que se pueda filtrar por estado.
     * @por-que-ocurre El listado lee la última anotación de cada número.
     * @como-deberia-funcionar Las columnas del diseño, sobre la cabecera.
     */
    public function test_elListadoDiceDeQueVaQuienLaTieneYCuantosDias(): void
    {
        $nombre = (string) $this->db->query("SELECT nombre FROM usuarios WHERE id = {$this->idOtro}")->fetch_row()[0];
        $preparacion = [...$this->incidencia('de-que-va', 'En espera', $this->idOtro, $this->idUsuario, 3), ...$this->incidencia('otra-abierta', 'Abierta', $this->idOtro, $this->idUsuario)];

        $todas = $this->pintar('mod_incidencias', 'ListadoIncidencias.php', [], $preparacion)['html'];
        $enEspera = $this->pintar('mod_incidencias', 'ListadoIncidencias.php', ['filtro' => 'En espera'], $preparacion)['html'];

        self::assertMatchesRegularExpression('#<td>' . $this->marca . ' de-que-va</td>\s*<td>mod_incidencia</td>\s*<td>' . preg_quote(htmlspecialchars($nombre), '#') . '</td>\s*<td>En espera</td>\s*<td>3</td>#', $todas);
        self::assertStringContainsString($this->marca . ' de-que-va', $enEspera);
        self::assertStringNotContainsString($this->marca . ' otra-abierta', $enEspera, 'El filtro por estado');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/incidencia.php
     *
     * @group defecto
     * @group asignar
     * @group bajo
     *
     * @que-ocurre-hoy La ficha enseña las anotaciones sueltas: el estado y el responsable de ahora no se ven juntos.
     * @que-deberia-ocurrir Que arriba enseñe el número, el estado y el responsable de la incidencia, y quién la abrió.
     * @por-que-ocurre La ficha no tiene cabecera.
     * @como-deberia-funcionar La cabecera de la incidencia, arriba.
     */
    public function test_laFichaEnsenaArribaEstadoYResponsable(): void
    {
        $nombre = (string) $this->db->query("SELECT nombre FROM usuarios WHERE id = {$this->idOtro}")->fetch_row()[0];
        $html = $this->pintar('mod_incidencias', 'incidencia.php', ['id' => ':n0'], $this->incidencia('ficha', 'En espera', $this->idOtro, $this->idUsuario))['html'];

        self::assertMatchesRegularExpression('#id="cabeceraIncidencia".*Estado</strong>.*id="estadoIncidencia">En espera<.*Responsable</strong>.*id="responsableIncidencia">' . preg_quote(htmlspecialchars($nombre), '#') . '<#s', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_menu/menu.php
     *
     * @group defecto
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy Nada avisa a nadie de lo que tiene asignado: hay que acordarse de mirar.
     * @que-deberia-ocurrir Que el menú diga, junto a Incidencias, cuántas tengo sin resolver, con el enlace a Mis
     *   incidencias.
     * @por-que-ocurre El menú no conoce las incidencias.
     * @como-deberia-funcionar Un número junto a Incidencias, en todas las pantallas.
     */
    public function test_elMenuAvisaDeLasMiasSinResolver(): void
    {
        $antes = (int) $this->db->query("SELECT COUNT(*) FROM modulo_incidenciat WHERE id_responsable = {$this->idUsuario} AND estado <> 'Resuelta'")->fetch_row()[0];
        $preparacion = [...$this->incidencia('menu-abierta', 'Abierta', $this->idUsuario, $this->idOtro), ...$this->incidencia('menu-en-espera', 'En espera', $this->idUsuario, $this->idOtro), ...$this->incidencia('menu-resuelta', 'Resuelta', $this->idUsuario, $this->idOtro)];

        $html = $this->pintar('mod_incidencias', 'ListadoIncidencias.php', [], $preparacion)['html'];

        self::assertMatchesRegularExpression('#ListadoIncidencias\.php\?vista=mias">Incidencias <span class="badge">' . ($antes + 2) . '</span>#', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php:254-269
     * @codigo-afectado modulos/mod_usuario/usuario.php
     *
     * @group defecto
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy La ficha de usuario enseña sus anotaciones en «sin resolver», y el alta siempre lo está: una
     *   incidencia que creó y después se resolvió le sigue saliendo.
     * @que-deberia-ocurrir Que enseñe sus asignadas sin resolver, por su estado actual.
     * @por-que-ocurre Busca las anotaciones, no las incidencias.
     * @como-deberia-funcionar Buscar en las cabeceras, por responsable y estado.
     */
    public function test_laFichaDeUsuarioEnsenaSusAsignadasSinResolver(): void
    {
        $preparacion = [
            // La ficha de usuario necesita su fila de índices
            "INSERT INTO indices (idTienda, idUsuario, numticket, tempticket) SELECT 1, {$this->idUsuario}, 0, 0 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM indices WHERE idUsuario = {$this->idUsuario})",
            ...$this->incidencia('asignada-abierta', 'Abierta', $this->idUsuario, $this->idOtro),
            ...$this->incidencia('creada-y-resuelta', 'Resuelta', $this->idOtro, $this->idUsuario, 0, 'Abierta'),
        ];

        $html = $this->pintar('mod_usuario', 'usuario.php', ['id' => (string) $this->idUsuario], $preparacion)['html'];

        self::assertStringContainsString($this->marca . ' asignada-abierta', $html);
        self::assertStringNotContainsString($this->marca . ' creada-y-resuelta', $html);
    }

    /**
     * Una incidencia con su cabecera y su primera anotación, con el mensaje marcado; su número queda en `:nN`.
     *
     * @return list<string>
     */
    private function incidencia(string $mensaje, string $estado, ?int $responsable, int $creador, int $dias = 0, ?string $estadoPrimera = null): array
    {
        $clave = ':n' . $this->siguiente++;
        $fecha = "DATE_SUB(NOW(), INTERVAL $dias DAY)";
        $resp = $responsable === null ? 'NULL' : (string) $responsable;

        return [
            "SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1",
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, '$estado', $resp, $creador, $fecha, 'mod_incidencia', $fecha)",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado) VALUES (@num, $fecha, $creador, 'mod_incidencia', '{$this->marca} $mensaje', '{}', '" . ($estadoPrimera ?? $estado) . "', $resp)",
            "SET @$clave = @num",
        ];
    }

    /** Los permisos del usuario de pruebas, con crear y responder. */
    private function permisos(): object
    {
        require_once RUTA_TPVFOX . '/clases/ClasePermisos.php';
        $this->db->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_incidencias'");

        return new \ClasePermisos(['id' => $this->idUsuario, 'group_id' => 1], $this->db);
    }

    /**
     * Pinta una pantalla con la sesión del usuario de pruebas y sus permisos, en una transacción que no se confirma.
     *
     * @param array<string,string> $direccion
     * @param list<string> $preparacion
     * @return array{html:string,errores:string}
     */
    private function pintar(string $modulo, string $pantalla, array $direccion = [], array $preparacion = []): array
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => 1, 'razonsocial' => 'Tienda de pruebas'],
        ];
        $ruta = '/TPVFox/modulos/' . $modulo . '/' . $pantalla;
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export($ruta, true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/' . $modulo, true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo IN (\'mod_incidencias\', \'mod_usuario\')");'
            // El usuario de pruebas, como un encargado: ve todas
            . ' $BDTpv->query("DELETE FROM permisos WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_incidencias\' AND accion = \'VerTodas\'");'
            . ' $BDTpv->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (' . $this->idUsuario . ', \'mod_incidencias\', \'ListadoIncidencias.php\', \'VerTodas\', 1)");'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(preg_replace("/@:n(\\\\d+)/", "@n$1", $sql)); }'
            . ' $_GET = ' . var_export($direccion, true) . ';'
            . ' foreach ($_GET as $k => $v) { if (preg_match("/^:n(\\\\d+)$/", $v, $m)) { $_GET[$k] = (string) $BDTpv->query("SELECT @n" . $m[1])->fetch_row()[0]; } }'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include ' . var_export($pantalla, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'asignar');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        $pintada = ['html' => implode("\n", $salida), 'errores' => (string) file_get_contents($errores)];
        unlink($errores);

        return $pintada;
    }
}
