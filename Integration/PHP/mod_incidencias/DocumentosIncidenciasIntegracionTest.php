<?php

/**
 * Varios documentos en una incidencia: añadir un documento a una incidencia abierta desde su ventana, las adjuntas del
 * documento con la incidencia entera y los documentos de la incidencia en su ficha.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CargaAislada;
use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class DocumentosIncidenciasIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private string $marca;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        CargaAislada::requerir(RUTA_TPVFOX . '/modulos/mod_venta/funciones.php');
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->idUsuario = (new Siembra($this->db))->usuarioPorDefecto();
        $this->marca = 'doc' . bin2hex(random_bytes(3));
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
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy Desde un documento solo se crea una incidencia nueva: no se puede añadir a una que ya existe.
     * @que-deberia-ocurrir Que la ventana ofrezca añadirlo a una de las abiertas o en espera.
     * @por-que-ocurre La ventana de un documento siempre crea.
     * @como-deberia-funcionar Un desplegable con «Una nueva» y las abiertas.
     */
    public function test_laVentanaDeUnDocumentoOfreceAnadirAUnaAbierta(): void
    {
        $abierta = $this->incidencia('abierta', '0');
        $enEspera = $this->incidencia('en-espera', '2');
        $resuelta = $this->incidencia('resuelta', '1');
        $incidencias = new \ClaseIncidencia($this->db);

        $desdeDocumento = (string) ($incidencias->abrirDesde('mod_compras', ['dedonde' => 'albaran', 'idReal' => '31'], $this->permisos())['html'] ?? '');
        $sinDocumento = (string) ($incidencias->abrirDesde('mod_compras', ['dedonde' => 'albaran', 'idReal' => '0'], $this->permisos())['html'] ?? '');

        self::assertStringContainsString('id="anadirAIncidencia"', $desdeDocumento);
        self::assertMatchesRegularExpression('#<option value="' . $abierta . '" data-estado="0">nº ' . $abierta . ' — ' . $this->marca . ' abierta</option>#', $desdeDocumento);
        self::assertMatchesRegularExpression('#<option value="' . $enEspera . '" data-estado="2">#', $desdeDocumento);
        self::assertStringNotContainsString('value="' . $resuelta . '"', $desdeDocumento, 'Las resueltas no se ofrecen');
        self::assertStringNotContainsString('id="anadirAIncidencia"', $sinDocumento);
    }

    /**
     * @estado verde
     *
     * @comportamiento Añadir un documento a una incidencia es responder a ella con el documento: la anotación queda en
     *   esa incidencia, con su documento en sus columnas, y la incidencia conserva su estado.
     */
    public function test_anadirUnDocumentoLoDejaEnLaIncidenciaYConservaSuEstado(): void
    {
        $numero = $this->incidencia('esperando', '2');

        $alta = (new \ClaseIncidencia($this->db))->guardarDesde('mod_ventas', ['datos' => '{"vista":"albaran","idReal":"7"}', 'mensaje' => 'El abono', 'estado' => '2', 'numIncidencia' => (string) $numero], $this->permisos());
        $anotacion = $this->db->query('SELECT num_incidencia, dedonde, vista, id_documento FROM modulo_incidencia WHERE id = ' . (int) ($alta['id'] ?? 0))->fetch_row();

        self::assertSame([(string) $numero, 'mod_ventas', 'albaran', '7'], $anotacion);
        self::assertSame('En espera', $this->db->query("SELECT estado FROM modulo_incidenciat WHERE id = $numero")->fetch_row()[0]);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group bajo
     *
     * @que-ocurre-hoy Las adjuntas de un documento enseñan sus anotaciones sueltas, sin el número de la incidencia ni
     *   su estado de ahora ni su responsable.
     * @que-deberia-ocurrir Que enseñen, de cada una, el número con el enlace a su ficha, su estado y su responsable.
     * @por-que-ocurre Las adjuntas leen solo las anotaciones.
     * @como-deberia-funcionar Las anotaciones, con la cabecera de su incidencia.
     */
    public function test_lasAdjuntasEnsenanLaIncidenciaEntera(): void
    {
        $numero = $this->incidencia('adjunta', '2', '{"vista":"albaran","idReal":"45"}', 'mod_ventas');
        $nombre = (string) $this->db->query("SELECT nombre FROM usuarios WHERE id = {$this->idUsuario}")->fetch_row()[0];

        $adjuntas = CargaAislada::llamar(fn () => \incidenciasAdjuntas(45, 'mod_ventas', $this->db, 'albaran'));
        $html = (string) CargaAislada::llamar(fn () => \modalIncidenciasAdjuntas($adjuntas['datos'] ?? []));

        self::assertStringContainsString('incidencia.php?id=' . $numero . '"', $html);
        self::assertStringContainsString('En espera', $html);
        self::assertStringContainsString(htmlspecialchars($nombre), $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group bajo
     *
     * @que-ocurre-hoy La ficha de una incidencia no dice qué documentos tiene: solo el texto de los datos de cada
     *   anotación.
     * @que-deberia-ocurrir Que diga sus documentos, cada uno con su nombre y su enlace; uno que no se conoce, con su
     *   vista y su número.
     * @por-que-ocurre Nada lee el documento de cada anotación.
     * @como-deberia-funcionar Los documentos distintos de sus anotaciones, con su nombre y su enlace.
     */
    public function test_losDocumentosDeUnaIncidenciaConSuNombreYSuEnlace(): void
    {
        $numero = $this->incidencia('con-documentos', '0', '{"vista":"albaran","idReal":"31"}', 'mod_compras');
        $incidencias = new \ClaseIncidencia($this->db);
        $incidencias->addIncidencia('mod_ventas', '{"vista":"factura","idReal":"8"}', 'Y su factura', '0', $numero);
        $incidencias->addIncidencia('mod_raro', '{"vista":"cosa","idReal":"3"}', 'Uno que no se conoce', '0', $numero);

        $documentos = $incidencias->documentosDe($numero);

        self::assertSame([
            // Dos documentos que no están en la base: se dice, sin enlace
            ['nombre' => 'Albarán de proveedor que ya no está (id 31)', 'enlace' => null],
            ['nombre' => 'Factura de cliente que ya no está (id 8)', 'enlace' => null],
            ['nombre' => 'cosa nº 3', 'enlace' => null],
        ], $documentos);
    }

    /** Una incidencia nueva con su mensaje marcado, en el estado que se diga; devuelve su número. */
    private function incidencia(string $mensaje, string $estado, string $datos = '{}', string $origen = 'mod_incidencia'): int
    {
        $alta = (new \ClaseIncidencia($this->db))->addIncidencia($origen, $datos, $this->marca . ' ' . $mensaje, $estado, 0, true);

        return (int) $this->db->query('SELECT num_incidencia FROM modulo_incidencia WHERE id = ' . (int) $alta['id'])->fetch_row()[0];
    }

    /** Los permisos del usuario de pruebas, con crear y responder. */
    private function permisos(): object
    {
        require_once RUTA_TPVFOX . '/clases/ClasePermisos.php';
        $this->db->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_incidencias'");

        return new \ClasePermisos(['id' => $this->idUsuario, 'group_id' => 1], $this->db);
    }
}
