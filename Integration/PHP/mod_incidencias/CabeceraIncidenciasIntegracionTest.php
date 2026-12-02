<?php

/**
 * La cabecera de cada incidencia —su número, su estado, su responsable, quién la abrió y cuándo, su origen y su última
 * actividad— y las columnas de cada anotación: el documento que lleva y el responsable que fija. Y el parche que las
 * construye desde las incidencias de hoy.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class CabeceraIncidenciasIntegracionTest extends CasoIntegracion
{
    private const PARCHE = '/BD/Update/install_update_v0.4.4.178.sql';

    private int $idUsuario;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->idUsuario = (new Siembra($this->db))->usuarioPorDefecto();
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
     * @group guardado
     * @group alto
     *
     * @que-ocurre-hoy La incidencia no tiene cabecera: su número, su estado y su asignado se deducen de sus filas, y el
     *   documento y el asignado van dentro del texto de los datos.
     * @que-deberia-ocurrir Que el alta cree la cabecera, con el número que da la base, y guarde el documento y el
     *   responsable de la anotación en sus columnas.
     * @por-que-ocurre La tabla de incidencias es solo de anotaciones.
     * @como-deberia-funcionar Una cabecera por incidencia, que cada anotación actualiza en la misma transacción.
     */
    public function test_unaIncidenciaNuevaNaceConSuCabecera(): void
    {
        $alta = (new \ClaseIncidencia($this->db))->addIncidencia('mod_compras', '{"vista":"albaran","idReal":"31","usuarioSelec":"' . $this->idUsuario . '"}', 'Falta una caja', '0', 0);

        $anotacion = $this->anotacion((int) ($alta['id'] ?? 0));
        self::assertSame([(string) $this->idUsuario, 'albaran', '31'], [$anotacion['id_asignado'] ?? null, $anotacion['vista'] ?? null, $anotacion['id_documento'] ?? null], 'Las columnas de la anotación');
        $cabecera = $this->cabecera((int) $anotacion['num_incidencia']);
        self::assertSame(['Abierta', (string) $this->idUsuario, (string) $this->idUsuario, 'mod_compras'], [$cabecera['estado'] ?? null, $cabecera['id_responsable'] ?? null, $cabecera['id_usuario'] ?? null, $cabecera['origen'] ?? null], 'La cabecera');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group guardado
     * @group alto
     *
     * @que-ocurre-hoy Una respuesta solo añade su fila: no hay cabecera que diga el estado ni el responsable de ahora.
     * @que-deberia-ocurrir Que la respuesta lleve a la cabecera su estado y, si lo fija, su responsable; si no lo fija,
     *   que se conserve el que había.
     * @por-que-ocurre La tabla de incidencias es solo de anotaciones.
     * @como-deberia-funcionar La anotación y la cabecera, en la misma transacción.
     */
    public function test_unaRespuestaActualizaLaCabecera(): void
    {
        $incidencias = new \ClaseIncidencia($this->db);
        $otro = (int) $this->db->query("SELECT MIN(id) FROM usuarios WHERE id <> {$this->idUsuario}")->fetch_row()[0];
        $alta = $incidencias->addIncidencia('mod_compras', '{"vista":"albaran","idReal":"31","usuarioSelec":"' . $this->idUsuario . '"}', 'Falta una caja', '0', 0);
        $numero = (int) $this->anotacion((int) $alta['id'])['num_incidencia'];

        $incidencias->addIncidencia('mod_incidencia', '{"vista":"incidencia"}', 'Llamo al proveedor', '2', $numero);
        $enEspera = $this->cabecera($numero);
        $incidencias->addIncidencia('mod_incidencia', '{"vista":"incidencia","usuarioSelec":"' . $otro . '"}', 'Lo lleva compras', '0', $numero);
        $reasignada = $this->cabecera($numero);

        self::assertSame(['En espera', (string) $this->idUsuario], [$enEspera['estado'] ?? null, $enEspera['id_responsable'] ?? null], 'Sin responsable en la respuesta, se conserva');
        self::assertSame(['Abierta', (string) $otro], [$reasignada['estado'] ?? null, $reasignada['id_responsable'] ?? null], 'Con responsable, se reasigna');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group guardado
     * @group medio
     *
     * @que-ocurre-hoy El documento de una anotación solo está en el texto de los datos.
     * @que-deberia-ocurrir Que vaya a sus columnas cuando es un documento: un identificador mayor que cero, en número o
     *   en texto; si no lo es, que las columnas queden vacías y los datos como llegan.
     * @por-que-ocurre La tabla no tiene columnas para el documento.
     * @como-deberia-funcionar Leer el documento de los datos al guardar.
     */
    public function test_elDocumentoVaASusColumnasSoloSiLoEs(): void
    {
        $incidencias = new \ClaseIncidencia($this->db);
        $numero = $incidencias->addIncidencia('mod_ventas', '{"vista":"albaran","idReal":31}', 'Como número', '0', 0);
        $texto = $incidencias->addIncidencia('mod_ventas', '{"vista":"albaran","idReal":"abc"}', 'No es un documento', '0', 0);
        $cero = $incidencias->addIncidencia('mod_ventas', '{"vista":"albaran","idReal":"0"}', 'Sin documento', '0', 0);

        self::assertSame(['albaran', '31'], [$this->anotacion((int) $numero['id'])['vista'] ?? null, $this->anotacion((int) $numero['id'])['id_documento'] ?? null]);
        foreach ([$texto, $cero] as $alta) {
            $anotacion = $this->anotacion((int) $alta['id']);
            self::assertSame([true, null, true, null], [array_key_exists('vista', $anotacion), $anotacion['vista'] ?? null, array_key_exists('id_documento', $anotacion), $anotacion['id_documento'] ?? null]);
        }
    }

    /**
     * @estado verde
     * @codigo-afectado BD/Update/install_update_v0.4.4.178.sql
     *
     * @group defecto
     * @group guardado
     * @group alto
     *
     * @que-ocurre-hoy Las incidencias de hoy no tienen cabecera ni columnas.
     * @que-deberia-ocurrir Que el parche cree la cabecera de cada número, con su estado y fecha de la última anotación,
     *   el responsable del último asignado y el autor, la fecha y el origen de la primera; que pase a las columnas lo
     *   válido de los datos; y que aplicarlo otra vez no cambie nada.
     * @por-que-ocurre La estructura nueva no existe.
     * @como-deberia-funcionar Un parche que se puede aplicar más de una vez.
     */
    public function test_elParcheConvierteLasDeHoyYSePuedeAplicarDosVeces(): void
    {
        $base = 900000 + (int) $this->db->query('SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia')->fetch_row()[0];
        $uno = $base + 1;
        $dos = $base + 2;
        $u = $this->idUsuario;
        foreach ([
            [$uno, '2026-01-01 10:00:00', 'mod_compras', '{"vista":"albaran","idReal":"31"}', 'No resuelto'],
            [$uno, '2026-01-02 10:00:00', 'incidencia', '{"vista":"incidencia","usuarioSelec":"' . $u . '"}', 'Pendiente'],
            [$uno, '2026-01-03 10:00:00', 'incidencia', '{"vista":"incidencia"}', 'Pendiente'],
            [$dos, '2026-02-01 10:00:00', 'mod_ventas', '{"vista":"pedido","idReal":7,"usuarioSelec":"no"}', 'Resuelto'],
        ] as [$numero, $fecha, $dedonde, $datos, $estado]) {
            $this->db->query("INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado) VALUES ($numero, '$fecha', $u, '$dedonde', 'De antes', '$datos', '$estado')");
        }

        $this->aplicarParche();
        $primera = [$this->cabecera($uno), $this->cabecera($dos), $this->columnas($uno), $this->columnas($dos)];
        $this->aplicarParche();
        $segunda = [$this->cabecera($uno), $this->cabecera($dos), $this->columnas($uno), $this->columnas($dos)];

        self::assertSame(['En espera', (string) $u, (string) $u, '2026-01-01 10:00:00', 'mod_compras', '2026-01-03 10:00:00'], array_values(array_intersect_key($primera[0] ?? [], array_flip(['estado', 'id_responsable', 'id_usuario', 'fecha_creacion', 'origen', 'fecha_actividad']))), 'La cabecera de la de tres anotaciones');
        self::assertSame(['Resuelta', true, null, 'mod_ventas'], [$primera[1]['estado'] ?? null, array_key_exists('id_responsable', $primera[1]), $primera[1]['id_responsable'] ?? null, $primera[1]['origen'] ?? null], 'La de una anotación, con un asignado que no es un número');
        self::assertSame([['albaran', '31', null], [null, null, (string) $u], [null, null, null]], $primera[2], 'Las columnas de la primera');
        self::assertSame([['pedido', '7', null]], $primera[3], 'El identificador como número');
        self::assertSame($primera, $segunda, 'Aplicarlo otra vez no cambia nada');
    }

    /**
     * Las sentencias del parche que cambian datos, en orden. Las de estructura ya las aplicó la preparación de las
     * bases, y aquí confirmarían la transacción de la prueba.
     */
    private function aplicarParche(): void
    {
        $fichero = RUTA_TPVFOX . self::PARCHE;
        self::assertFileExists($fichero, 'El parche de las incidencias');
        foreach (preg_split('/;\s*\n/', (string) file_get_contents($fichero)) as $sentencia) {
            $sentencia = trim((string) preg_replace('/^--.*$/m', '', $sentencia));
            if (preg_match('/^(UPDATE|INSERT)\b/i', $sentencia) === 1) {
                $this->db->query($sentencia);
            }
        }
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group esperado
     * @group guardado
     * @group medio
     *
     * @que-ocurre-hoy El alta toma siempre el autor de la sesión: sin sesión, como cuando la crea una tarea
     *   programada, no se puede firmar.
     * @que-deberia-ocurrir Que quien la crea sin sesión diga quién firma, y la cabecera y el paso queden con ese
     *   autor.
     * @por-que-ocurre `addIncidencia()` lee el usuario de la sesión, sin otra forma de indicarlo.
     * @como-deberia-funcionar Un último parámetro opcional con el autor; sin él, el de la sesión.
     */
    public function test_conAutorSinSesionFirmaEseAutor(): void
    {
        unset($_SESSION['usuarioTpv']);

        $alta = (new \ClaseIncidencia($this->db))->addIncidencia('mod_tareas_cron', '{"usuarioSelec":"' . $this->idUsuario . '"}', 'La tarea ha fallado', '0', 0, false, $this->idUsuario);

        $anotacion = $this->anotacion((int) ($alta['id'] ?? 0));
        self::assertSame((string) $this->idUsuario, $anotacion['id_usuario'] ?? null, 'El paso, firmado por el autor');
        $cabecera = $this->cabecera((int) $anotacion['num_incidencia']);
        self::assertSame([(string) $this->idUsuario, 'mod_tareas_cron'], [$cabecera['id_usuario'] ?? null, $cabecera['origen'] ?? null], 'La cabecera, firmada por el autor');
    }

    /** @return array<string,?string> */
    private function anotacion(int $id): array
    {
        return $this->db->query("SELECT * FROM modulo_incidencia WHERE id = $id")->fetch_assoc() ?? [];
    }

    /** @return array<string,?string> */
    private function cabecera(int $numero): array
    {
        $existe = $this->db->query("SHOW TABLES LIKE 'modulo_incidenciat'")->num_rows > 0;

        return $existe ? ($this->db->query("SELECT * FROM modulo_incidenciat WHERE id = $numero")->fetch_assoc() ?? []) : [];
    }

    /** @return list<list<?string>> */
    private function columnas(int $numero): array
    {
        $existe = $this->db->query("SHOW COLUMNS FROM modulo_incidencia LIKE 'id_documento'")->num_rows > 0;

        return $existe ? $this->db->query("SELECT vista, id_documento, id_asignado FROM modulo_incidencia WHERE num_incidencia = $numero ORDER BY id")->fetch_all() : [];
    }
}
