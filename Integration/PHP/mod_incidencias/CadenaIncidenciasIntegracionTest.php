<?php

/**
 * La incidencia como cadena de pasos: cada anotación es un paso, y quien la tiene da el siguiente. Al responder se
 * propone el responsable de ahora; la ficha enseña los pasos; el listado, los días con su responsable y los documentos;
 * las adjuntas, una fila por incidencia, también en las fichas de cliente y proveedor; los permisos por defecto y el
 * reinicio del año.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class CadenaIncidenciasIntegracionTest extends CasoIntegracion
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
        $this->marca = 'cad' . bin2hex(random_bytes(3));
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
     * @group alto
     *
     * @que-ocurre-hoy Al responder, «Responsable» marca el usuario de la configuración y el estado propone «Abierta»:
     *   quien responde sin fijarse se la pasa a ese usuario y la reabre.
     * @que-deberia-ocurrir Que marque el responsable y el estado que tiene la incidencia ahora.
     * @por-que-ocurre La ventana solo conoce la configuración.
     * @como-deberia-funcionar Con número, leer la cabecera.
     */
    public function test_alResponderSeProponenElResponsableYElEstadoDeAhora(): void
    {
        $incidencias = new \ClaseIncidencia($this->db);
        $alta = $incidencias->addIncidencia('mod_incidencia', '{"usuarioSelec":"' . $this->idOtro . '"}', $this->marca . ' en espera', '2', 0);
        $numero = $this->numeroDe((int) $alta['id']);

        $html = (string) ($incidencias->abrirDesde('mod_incidencia', ['dedonde' => 'incidencia', 'numIncidencia' => (string) $numero,
            'configuracion' => [['descripcion' => 'mostrar_Select', 'valor' => 'Si'], ['descripcion' => 'usuario_Defecto', 'valor' => (string) $this->idUsuario]]], $this->permisos())['html'] ?? '');

        self::assertMatchesRegularExpression('#<option value=' . $this->idOtro . ' selected>#', $html, 'El responsable de ahora');
        self::assertStringNotContainsString('<option value=' . $this->idUsuario . ' selected>', $html, 'No el de la configuración');
        self::assertStringContainsString('<option value=2 selected>En espera</option>', $html, 'El estado de ahora');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/incidencia.php
     *
     * @group defecto
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy La ficha enseña las anotaciones sueltas, cada una con el texto de sus datos.
     * @que-deberia-ocurrir Que enseñe la cadena: cada paso con quién lo dio, a quién la pasó, cuándo y cuántos días la
     *   tuvo, y su documento con su enlace; sin el recuadro de los datos.
     * @por-que-ocurre La ficha pinta cada fila como estaba guardada.
     * @como-deberia-funcionar Cada anotación, un paso.
     */
    public function test_laFichaEsUnaCadenaDePasos(): void
    {
        $preparacion = $this->incidencia('pasos', 'En espera', $this->idOtro, 4, '{"vista":"albaran","idReal":"31"}', 'mod_compras', 'albaran', 31);
        $preparacion[] = "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado) VALUES (@n0, DATE_SUB(NOW(), INTERVAL 1 DAY), {$this->idOtro}, 'incidencia', '{$this->marca} segundo', '{}', 'En espera', NULL)";

        $html = $this->pintar('mod_incidencias', 'incidencia.php', ['id' => ':n0'], $preparacion)['html'];

        self::assertStringContainsString('Paso 1', $html);
        self::assertStringContainsString('Paso 2', $html);
        self::assertMatchesRegularExpression('#Paso 1.*la tuvo 3 días#s', $html, 'Los días hasta el paso siguiente');
        // El albarán 31 no está en la base: se dice, sin enlace
        self::assertStringContainsString('Albarán de proveedor que ya no está (id 31)', $html);
        self::assertStringNotContainsString('<strong>Datos:</strong>', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group bajo
     *
     * @que-ocurre-hoy La ventana enseña los datos en crudo, en un recuadro.
     * @que-deberia-ocurrir Que diga de qué documento sale, por su nombre; los datos, ocultos.
     * @por-que-ocurre La ventana pinta los datos tal como los recibe.
     * @como-deberia-funcionar El nombre del documento, de la lista de documentos.
     */
    public function test_laVentanaEnsenaElDocumentoComoTexto(): void
    {
        $html = (string) ((new \ClaseIncidencia($this->db))->abrirDesde('mod_compras', ['dedonde' => 'albaran', 'idReal' => '31'], $this->permisos())['html'] ?? '');

        self::assertStringContainsString('Albarán de proveedor que ya no está (id 31)', $html);
        self::assertStringContainsString('<input type="hidden" name="inci_datos" id="inci_datos"', $html);
        self::assertStringNotContainsString('<textarea  rows="4" cols="60" name="inci_datos"', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/ListadoIncidencias.php
     *
     * @group defecto
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy El listado dice cuántos días tiene la incidencia, no cuántos la tiene su responsable, ni sus
     *   documentos; y buscar en una vista vuelve a Todas.
     * @que-deberia-ocurrir Los días con su responsable y los documentos enlazados; buscar y filtrar, en la vista.
     * @por-que-ocurre El listado lee la primera anotación, y el plugin pierde la vista al enviar.
     * @como-deberia-funcionar Desde la última anotación que fijó el responsable; la vista, en un campo oculto.
     */
    public function test_elListadoDiceLosDiasConSuResponsableYSusDocumentos(): void
    {
        $preparacion = $this->incidencia('dias', 'Abierta', $this->idUsuario, 5, '{"vista":"albaran","idReal":"31"}', 'mod_compras', 'albaran', 31);
        $preparacion[] = "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado) VALUES (@n0, DATE_SUB(NOW(), INTERVAL 2 DAY), {$this->idOtro}, 'incidencia', '{$this->marca} pasada', '{}', 'Abierta', {$this->idUsuario})";

        $html = $this->pintar('mod_incidencias', 'ListadoIncidencias.php', ['vista' => 'mias'], $preparacion)['html'];

        self::assertMatchesRegularExpression('#' . $this->marca . ' dias</td>.*?<td>5</td>\s*<td>2</td>#s', $html, 'Los días y los días con su responsable');
        // El albarán 31 no está en la base: se dice, sin enlace
        self::assertStringContainsString('Albarán de proveedor que ya no está (id 31)', $html);
        self::assertStringContainsString('<input type="hidden" name="vista" value="mias">', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy Las adjuntas de un documento pintan un bloque por anotación: dos incidencias de tres anotaciones
     *   son seis bloques.
     * @que-deberia-ocurrir Una fila por incidencia, con su número enlazado, de qué va, su estado y su responsable.
     * @por-que-ocurre Las adjuntas pintan las filas como llegan.
     * @como-deberia-funcionar Agrupadas por número.
     */
    public function test_lasAdjuntasSonUnaFilaPorIncidencia(): void
    {
        $filas = [
            ['num_incidencia' => '7', 'mensaje' => 'Primera', 'estadoActual' => 'Abierta', 'responsable' => 'Ana'],
            ['num_incidencia' => '7', 'mensaje' => 'Su respuesta', 'estadoActual' => 'Abierta', 'responsable' => 'Ana'],
            ['num_incidencia' => '9', 'mensaje' => 'Otra <b>', 'estadoActual' => 'En espera', 'responsable' => 'Luis'],
        ];

        $html = (new \ClaseIncidencia($this->db))->htmlAdjuntas($filas);

        self::assertSame(2, substr_count($html, '<tr class="incidenciaAdjunta">'));
        self::assertStringContainsString('incidencia.php?id=7">nº 7</a>', $html);
        self::assertStringContainsString('<td>Primera</td>', $html);
        self::assertStringNotContainsString('Su respuesta', $html, 'De qué va, la primera anotación');
        self::assertStringContainsString('Otra &lt;b&gt;', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_cliente/cliente.php
     * @codigo-afectado modulos/mod_proveedor/proveedor.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy Las fichas de cliente y de proveedor ofrecen añadir una incidencia, pero no enseñan las que tienen.
     * @que-deberia-ocurrir Que enseñen sus incidencias, una fila por incidencia.
     * @por-que-ocurre Solo los documentos de compras y ventas tienen adjuntas.
     * @como-deberia-funcionar Las adjuntas de la ficha, con la misma función.
     */
    public function test_lasFichasDeClienteYProveedorEnsenanSusIncidencias(): void
    {
        $idCliente = $this->siembra->clientePorDefecto();
        // Uno que ya está en la base: la pantalla se pinta en otro proceso, que no ve lo sembrado en esta transacción
        $idProveedor = (int) $this->db->query('SELECT MIN(idProveedor) FROM proveedores')->fetch_row()[0];
        self::assertGreaterThan(0, $idProveedor, 'Hace falta un proveedor en la base');
        $preparacion = [
            ...$this->incidencia('del-cliente', 'Abierta', $this->idUsuario, 0, '{"vista":"cliente","idReal":"' . $idCliente . '"}', 'mod_clientes', 'cliente', $idCliente),
            ...$this->incidencia('del-proveedor', 'Abierta', $this->idUsuario, 0, '{"vista":"proveedor","idReal":"' . $idProveedor . '"}', 'mod_proveedores', 'proveedor', $idProveedor),
        ];

        $cliente = $this->pintar('mod_cliente', 'cliente.php', ['id' => (string) $idCliente], $preparacion)['html'];
        $proveedor = $this->pintar('mod_proveedor', 'proveedor.php', ['id' => (string) $idProveedor], $preparacion)['html'];

        // Sus incidencias, en la ventana del botón de incidencias adjuntas, como en los documentos
        self::assertStringContainsString('onclick="abrirIncidenciasAdjuntas(' . $idCliente . " ,'mod_clientes', 'cliente')\" value=\"Incidencias Adjuntas \"", $cliente);
        self::assertStringContainsString('onclick="abrirIncidenciasAdjuntas(' . $idProveedor . " ,'mod_proveedores', 'proveedor')\" value=\"Incidencias Adjuntas \"", $proveedor);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group asignar
     * @group medio
     *
     * @que-ocurre-hoy Una incidencia de alguien dado de baja no sale en Sin asignar: nadie la ve.
     * @que-deberia-ocurrir Que salga, para que la reasignen.
     * @por-que-ocurre Sin asignar mira solo las que no tienen responsable.
     * @como-deberia-funcionar También las de un responsable que no está activo.
     */
    public function test_sinAsignarIncluyeLasDeUnResponsableDeBaja(): void
    {
        $preparacion = [
            "INSERT INTO usuarios (username, password, fecha, group_id, estado, nombre) VALUES ('{$this->marca}', 'sin-uso', CURDATE(), 1, 'inactivo', 'De baja')",
            'SET @baja = LAST_INSERT_ID()',
            ...$this->incidencia('de-baja', 'Abierta', null, 0),
            'UPDATE modulo_incidenciat SET id_responsable = @baja WHERE id = @n0',
        ];

        $html = $this->pintar('mod_incidencias', 'ListadoIncidencias.php', ['vista' => 'sinasignar'], $preparacion)['html'];

        self::assertStringContainsString($this->marca . ' de-baja', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_menu/menu.php
     *
     * @group defecto
     * @group permisos
     * @group bajo
     *
     * @que-ocurre-hoy El menú cuenta las asignadas aunque quien entra no pueda abrir el listado.
     * @que-deberia-ocurrir El aviso, solo a quien puede abrirlo.
     * @por-que-ocurre El aviso no mira el permiso.
     * @como-deberia-funcionar Solo si el menú enlaza el listado.
     */
    public function test_elAvisoSoloAQuienPuedeVerElListado(): void
    {
        $preparacion = [
            ...$this->incidencia('aviso', 'Abierta', $this->idUsuario, 0),
            "UPDATE permisos SET permiso = 0 WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_incidencias' AND vista = 'ListadoIncidencias.php' AND accion IS NULL",
        ];

        $html = $this->pintar('mod_incidencias', 'incidencia.php', ['id' => ':n0'], $preparacion)['html'];

        self::assertStringNotContainsString('<span class="badge">', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/acces.xml
     * @codigo-afectado BD/BDtpv/reiniciar_BD.sql
     *
     * @group defecto
     * @group permisos
     * @group alto
     *
     * @que-ocurre-hoy A un usuario nuevo se le puede asignar una incidencia que no puede ver ni responder: las vistas y
     *   responder valen 0 por defecto. Y el reinicio del año vacía las anotaciones, no las cabeceras.
     * @que-deberia-ocurrir Ver y responder, concedidos por defecto; el reinicio, también de las cabeceras.
     * @por-que-ocurre Los permisos por defecto son de antes de asignar; la tabla de cabeceras es nueva.
     * @como-deberia-funcionar Los valores por defecto de `acces.xml` y el `TRUNCATE` de la tabla nueva.
     */
    public function test_losPermisosPorDefectoYElReinicioDelAno(): void
    {
        $acces = (string) file_get_contents(RUTA_TPVFOX . '/modulos/mod_incidencias/acces.xml');
        $reinicio = (string) file_get_contents(RUTA_TPVFOX . '/BD/BDtpv/reiniciar_BD.sql');

        foreach (['<modulo nombre="mod_incidencias" descripcion="Incidencias" permiso="1">', 'nombre="ListadoIncidencias.php" descripcion="Listado incidencias" permiso="1"',
            'nombre="modificar" descripcion="Modificar" permiso="1"', 'nombre="incidencia.php" descripcion="incidencia" permiso="1"', 'nombre="responder" descripcion="responder" permiso="1"'] as $permiso) {
            self::assertStringContainsString($permiso, $acces);
        }
        self::assertStringContainsString('TRUNCATE modulo_incidenciat;', $reinicio);
    }

    /**
     * Una incidencia con su cabecera y su primera anotación, hace `$dias` días; su número queda en `@nN`.
     *
     * @return list<string>
     */
    private function incidencia(string $mensaje, string $estado, ?int $responsable, int $dias, string $datos = '{}', string $origen = 'mod_incidencia', ?string $vista = null, ?int $documento = null): array
    {
        $clave = '@n' . $this->siguiente++;
        $fecha = "DATE_SUB(NOW(), INTERVAL $dias DAY)";
        $resp = $responsable === null ? 'NULL' : (string) $responsable;
        $vistaSql = $vista === null ? 'NULL' : "'$vista'";
        $documentoSql = $documento === null ? 'NULL' : (string) $documento;

        return [
            'SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1',
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, '$estado', $resp, {$this->idUsuario}, $fecha, '$origen', $fecha)",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado, vista, id_documento) VALUES (@num, $fecha, {$this->idUsuario}, '$origen', '{$this->marca} $mensaje', '$datos', '$estado', $resp, $vistaSql, $documentoSql)",
            "SET $clave = @num",
        ];
    }

    private function numeroDe(int $idAnotacion): int
    {
        return (int) $this->db->query("SELECT num_incidencia FROM modulo_incidencia WHERE id = $idAnotacion")->fetch_row()[0];
    }

    /** Un permiso que concede las acciones que la ventana consulta. */
    private function permisos(): object
    {
        return new class {
            public function getAccion($accion, $vista = []): int
            {
                return 1;
            }
        };
    }

    /**
     * Pinta una pantalla con la sesión del usuario de pruebas y sus permisos, en una transacción que no se confirma.
     * Un valor `:nN` de la dirección se sustituye por el número de la incidencia preparada `@nN`.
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
            'tiendaTpv' => ['idTienda' => 1, 'razonsocial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $ruta = '/TPVFox/modulos/' . $modulo . '/' . $pantalla;
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export($ruta, true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/' . $modulo, true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo IN (\'mod_incidencias\', \'mod_cliente\', \'mod_proveedor\')");'
            // El usuario de pruebas, como un encargado: ve todas
            . ' $BDTpv->query("DELETE FROM permisos WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_incidencias\' AND accion = \'VerTodas\'");'
            . ' $BDTpv->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (' . $this->idUsuario . ', \'mod_incidencias\', \'ListadoIncidencias.php\', \'VerTodas\', 1)");'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $_GET = ' . var_export($direccion, true) . ';'
            . ' foreach ($_GET as $k => $v) { if (preg_match("/^:n(\\\\d+)$/", $v, $m)) { $_GET[$k] = (string) $BDTpv->query("SELECT @n" . $m[1])->fetch_row()[0]; } }'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include ' . var_export($pantalla, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'cadena');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        $pintada = ['html' => implode("\n", $salida), 'errores' => (string) file_get_contents($errores)];
        unlink($errores);

        return $pintada;
    }
}
