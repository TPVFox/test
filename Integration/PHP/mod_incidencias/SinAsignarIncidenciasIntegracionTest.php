<?php

/**
 * Las incidencias sin asignar: las que no tienen responsable, o lo tienen dado de baja, las ven y las responden todos
 * los que pueden ver incidencias, hasta que alguien se las asigna; la ventana ofrece «Sin asignar», y el menú las
 * cuenta aparte.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class SinAsignarIncidenciasIntegracionTest extends CasoIntegracion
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
        $this->marca = 'sinasig' . bin2hex(random_bytes(3));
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
     * @group esperado
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy Una incidencia sin responsable, o con el responsable de baja, solo la ve quien puede ver todas.
     * @que-deberia-ocurrir Que salga, sin resolver, en «Mis incidencias» de todos los que pueden ver incidencias.
     * @por-que-ocurre «Mis incidencias» son solo las del responsable.
     * @como-deberia-funcionar Contar como mías las que no tienen responsable activo.
     */
    public function test_unaSinAsignarSaleEnLasMiasDeTodos(): void
    {
        $this->db->query("INSERT INTO usuarios (username, password, fecha, group_id, estado, nombre) VALUES ('sinasig_baja', 'sin-uso', '2020-01-01', 1, 'inactivo', 'De baja')");
        $deBaja = (int) $this->db->insert_id;
        foreach ([...$this->incidencia('sin-nadie', 'Abierta', null, $this->idOtro), ...$this->incidencia('de-uno-de-baja', 'En espera', $deBaja, $this->idOtro), ...$this->incidencia('resuelta-sin-nadie', 'Resuelta', null, $this->idOtro), ...$this->incidencia('del-otro', 'Abierta', $this->idOtro, $this->idOtro)] as $sql) {
            $this->db->query(preg_replace('/@:n(\d+)/', '@n$1', $sql));
        }
        $incidencias = new \ClaseIncidencia($this->db);

        foreach ([$this->idUsuario, $this->idOtro] as $usuario) {
            $mias = $this->asuntos($incidencias->listado('mias', $usuario, '', [])['NItems']);
            self::assertContains('sin-nadie', $mias, "usuario $usuario");
            self::assertContains('de-uno-de-baja', $mias, "usuario $usuario");
            self::assertNotContains('resuelta-sin-nadie', $mias, "usuario $usuario");
        }
        self::assertNotContains('del-otro', $this->asuntos($incidencias->listado('mias', $this->idUsuario, '', [])['NItems']));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group esperado
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy Sin ver todas, nadie puede abrir ni responder una incidencia sin responsable.
     * @que-deberia-ocurrir Que cualquiera que pueda ver incidencias la responda, y al asignársela deje de salirle a los demás.
     * @por-que-ocurre Ver y escribir piden ser su responsable o quien la creó.
     * @como-deberia-funcionar Admitir también las que no tienen responsable activo.
     */
    public function test_quienLaRespondeAsignandoseLaDejaDeSalirleAlOtro(): void
    {
        foreach ($this->incidencia('para-coger', 'Abierta', null, $this->idOtro) as $sql) {
            $this->db->query(preg_replace('/@:n(\d+)/', '@n$1', $sql));
        }
        $numero = (int) $this->db->query('SELECT @n0')->fetch_row()[0];
        $incidencias = new \ClaseIncidencia($this->db);
        $permisos = $this->permisos($this->idUsuario);

        self::assertTrue($incidencias->sinAsignar($numero), 'Sin responsable, sin asignar');
        self::assertStringContainsString('<option value=0 selected>Sin asignar</option>', $incidencias->htmlModalIncidencia('{}', 'mod_incidencia', [], 'Abierta', $numero), 'Al responder, propone «Sin asignar»');
        self::assertTrue($incidencias->puedeEscribir($numero, $this->idUsuario, $permisos), 'Puede responderla');
        $respuesta = $incidencias->guardarDesde('mod_incidencia', ['numIncidencia' => (string) $numero, 'mensaje' => 'La cojo', 'datos' => '{}', 'estado' => '0', 'usuarioSelec' => (string) $this->idUsuario, 'dedonde' => 'mod_incidencia'], $permisos);

        self::assertArrayNotHasKey('error', $respuesta);
        self::assertSame((string) $this->idUsuario, $this->db->query("SELECT id_responsable FROM modulo_incidenciat WHERE id = $numero")->fetch_row()[0]);
        self::assertNotContains('para-coger', $this->asuntos($incidencias->listado('mias', $this->idOtro, '', [])['NItems']));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group esperado
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy La ventana no ofrece «Sin asignar»: toda incidencia nueva tiene responsable.
     * @que-deberia-ocurrir Que se pueda elegir «Sin asignar» y la incidencia se guarde sin responsable.
     * @por-que-ocurre El desplegable solo lista usuarios, y sin uno elegido la tiene quien la crea.
     * @como-deberia-funcionar Una opción «Sin asignar», con el valor 0, que el alta guarda sin responsable.
     */
    public function test_elegirSinAsignarLaGuardaSinResponsable(): void
    {
        $incidencias = new \ClaseIncidencia($this->db);
        $html = $incidencias->htmlModalIncidencia('{"vista":"albaran","idReal":"31"}', 'albaran', [], 'Abierta', 0);
        $alta = $incidencias->guardarDesde('mod_compras', ['datos' => '{"vista":"albaran","idReal":"31"}', 'mensaje' => 'De nadie', 'estado' => '0', 'usuarioSelec' => '0'], $this->permisos($this->idUsuario));
        $numero = (int) $this->db->query('SELECT num_incidencia FROM modulo_incidencia WHERE id = ' . (int) ($alta['id'] ?? 0))->fetch_row()[0];

        self::assertStringContainsString('<option value=0>Sin asignar</option>', $html);
        self::assertNull($this->db->query("SELECT id_responsable FROM modulo_incidenciat WHERE id = $numero")->fetch_row()[0]);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_menu/menu.php
     *
     * @group esperado
     * @group asignar
     * @group bajo
     *
     * @que-ocurre-hoy El aviso del menú enseña dos números: las mías y, aparte, «N sin asignar».
     * @que-deberia-ocurrir Un solo número: las mías y las sin asignar, sin resolver, lo mismo que enseña «Mis
     *   incidencias» (`TQE/CC-2026-025`). Ni las resueltas ni las de otro cuentan.
     * @por-que-ocurre `TQE/CC-2026-022` las contó aparte.
     * @como-deberia-funcionar Sumar las sin asignar al número de las mías.
     */
    public function test_elMenuCuentaEnUnSoloNumeroLasMiasYLasSinAsignar(): void
    {
        $antes = (int) $this->db->query("SELECT COUNT(*) FROM modulo_incidenciat c LEFT JOIN usuarios r ON r.id = c.id_responsable WHERE (c.id_responsable IS NULL OR r.estado <> 'activo' OR c.id_responsable = {$this->idUsuario}) AND c.estado <> 'Resuelta'")->fetch_row()[0];
        $preparacion = [
            ...$this->incidencia('menu-mia', 'Abierta', $this->idUsuario, $this->idOtro),
            ...$this->incidencia('menu-sin-nadie', 'Abierta', null, $this->idOtro),
            ...$this->incidencia('menu-sin-nadie-2', 'En espera', null, $this->idOtro),
            ...$this->incidencia('menu-sin-nadie-resuelta', 'Resuelta', null, $this->idOtro),
            ...$this->incidencia('menu-de-otro', 'Abierta', $this->idOtro, $this->idOtro),
        ];

        $html = $this->pintar('mod_incidencias', 'ListadoIncidencias.php', [], $preparacion)['html'];

        self::assertStringContainsString('<span class="badge">' . ($antes + 3) . '</span>', $html);
        self::assertStringNotContainsString('sin asignar</span>', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group esperado
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy El alta acepta como responsable a cualquier usuario que traiga la petición, aunque esté de baja.
     * @que-deberia-ocurrir Que rechace, con un aviso y sin guardar nada, un responsable que no exista o no esté activo.
     * @por-que-ocurre Solo se comprueba que el responsable sea un número.
     * @como-deberia-funcionar Comprobar que el usuario existe y está activo antes de guardar.
     */
    public function test_unResponsableDeBajaNoSeGuarda(): void
    {
        $this->db->query("INSERT INTO usuarios (username, password, fecha, group_id, estado, nombre) VALUES ('sinasig_baja2', 'sin-uso', '2020-01-01', 1, 'inactivo', 'De baja')");
        $deBaja = (int) $this->db->insert_id;
        $antes = (int) $this->db->query('SELECT COUNT(*) FROM modulo_incidencia')->fetch_row()[0];
        $incidencias = new \ClaseIncidencia($this->db);

        $desdeLaVentana = $incidencias->guardarDesde('mod_compras', ['datos' => '{"vista":"albaran","idReal":"31"}', 'mensaje' => 'A uno de baja', 'estado' => '0', 'usuarioSelec' => (string) $deBaja], $this->permisos($this->idUsuario));
        $directa = $incidencias->addIncidencia('mod_tareas_cron', json_encode(['usuarioSelec' => (string) 999999]), 'A uno que no existe', '0', 0, false, $this->idUsuario);

        self::assertStringContainsString('no está activo', (string) json_encode($desdeLaVentana['error'] ?? null, JSON_UNESCAPED_UNICODE));
        self::assertArrayHasKey('error', $directa);
        self::assertSame($antes, (int) $this->db->query('SELECT COUNT(*) FROM modulo_incidencia')->fetch_row()[0]);
    }

    /**
     * Los asuntos de las filas del listado, sin la marca de la prueba.
     *
     * @param list<array<string,mixed>> $filas
     * @return list<string>
     */
    private function asuntos(array $filas): array
    {
        $asuntos = [];
        foreach ($filas as $fila) {
            if (str_starts_with((string) $fila['asunto'], $this->marca . ' ')) {
                $asuntos[] = substr((string) $fila['asunto'], strlen($this->marca) + 1);
            }
        }

        return $asuntos;
    }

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

    /** Los permisos de un usuario, con crear y responder y sin ver todas. */
    private function permisos(int $idUsuario): object
    {
        require_once RUTA_TPVFOX . '/clases/ClasePermisos.php';
        $permisos = new \ClasePermisos(['id' => $idUsuario, 'group_id' => 1], $this->db);
        $this->db->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = {$idUsuario} AND modulo = 'mod_incidencias'");
        $this->db->query("UPDATE permisos SET permiso = 0 WHERE idUsuario = {$idUsuario} AND modulo = 'mod_incidencias' AND accion = 'VerTodas'");

        return new \ClasePermisos(['id' => $idUsuario, 'group_id' => 1], $this->db);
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
            // El usuario de pruebas, sin ver todas
            . ' $BDTpv->query("DELETE FROM permisos WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_incidencias\' AND accion = \'VerTodas\'");'
            . ' $BDTpv->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (' . $this->idUsuario . ', \'mod_incidencias\', \'ListadoIncidencias.php\', \'VerTodas\', 0)");'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(preg_replace("/@:n(\\\\d+)/", "@n$1", $sql)); }'
            . ' $_GET = ' . var_export($direccion, true) . ';'
            . ' foreach ($_GET as $k => $v) { if (preg_match("/^:n(\\\\d+)$/", $v, $m)) { $_GET[$k] = (string) $BDTpv->query("SELECT @n" . $m[1])->fetch_row()[0]; } }'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include ' . var_export($pantalla, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'sinasignar');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        $pintada = ['html' => implode("\n", $salida), 'errores' => (string) file_get_contents($errores)];
        unlink($errores);

        return $pintada;
    }
}
