<?php

/**
 * El ticket cobrado en PDF, con la forma del ticket de papel: la orden que lo escribe y los botones de la lista de
 * tickets y del ticket cobrado que lo piden. Y la orden que lo reimprime, con el mismo permiso.
 *
 * La orden y las pantallas se ejecutan en un PHP aparte, con la sesión del usuario de pruebas y en una transacción
 * que no se confirma; antes de leer los permisos se quitan los que el caso diga. El PDF se escribe en la carpeta de
 * temporales de la instalación y se borra al terminar; su forma la lee `pdfinfo` y su texto `pdftotext`.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTpv;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class PdfTicketIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private int $idTienda;

    /** @var list<string> */
    private array $escritos = [];

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->idTienda = $siembra->tiendaPorDefecto();
        $siembra->clientePorDefecto();
    }

    protected function tearDown(): void
    {
        foreach ($this->escritos as $fichero) {
            if (is_file($fichero)) {
                unlink($fichero);
            }
        }
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tpv/tareas.php
     * @codigo-afectado modulos/mod_tpv/funciones.php
     *
     * @group defecto
     * @group impreso
     * @group medio
     *
     * @que-ocurre-hoy El ticket cobrado solo sale por la impresora: no hay orden que lo dé en PDF.
     * @que-deberia-ocurrir Un PDF de una sola pagina de 80 mm, mas alta que ancha, con el texto del ticket de papel,
     *   en un fichero con el numero interno del ticket.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar La orden prepara el ticket como para la impresora y lo escribe con la forma del rollo.
     */
    public function test_elPdfDeUnTicketTieneLaFormaYElTextoDelTicket(): void
    {
        [$id, $numero, $detalle] = $this->ticketCerrado();

        $respuesta = $this->pedirPdf($id, 'ListaTickets.php');

        self::assertArrayNotHasKey('error', $respuesta, 'La orden no da error');
        self::assertStringEndsWith('/ticket' . $id . '.pdf', (string) ($respuesta['ruta'] ?? ''), 'El fichero lleva el numero del ticket');
        $fichero = $this->ficheroDe($id);
        self::assertFileExists($fichero);

        exec('pdfinfo ' . escapeshellarg($fichero), $info);
        $info = implode("\n", $info);
        self::assertMatchesRegularExpression('#Pages:\s+1\n#', $info, 'Una sola pagina');
        self::assertMatchesRegularExpression('#Page size:\s+226\.77[0-9]* x [0-9.]+ pts#', $info, '80 mm de ancho');
        preg_match('#Page size:\s+226\.77[0-9]* x ([0-9.]+) pts#', $info, $alto);
        self::assertGreaterThan(226.77, (float) ($alto[1] ?? 0), 'Mas alta que ancha, como un rollo');

        exec('pdftotext -layout ' . escapeshellarg($fichero) . ' -', $texto);
        // La letra estirada de la cabecera la lee pdftotext con espacios de mas: se comparan normalizados
        $texto = (string) preg_replace('/\s+/', ' ', implode("\n", $texto));
        foreach (['FACTURA SIMPLIFICADA', 'Numero:' . $numero, substr($detalle, 0, 20), 'Total:', 'Forma pago:'] as $esperado) {
            self::assertStringContainsString($esperado, $texto);
        }
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tpv/tareas.php
     *
     * @group defecto
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy No hay orden.
     * @que-deberia-ocurrir Sin el permiso de imprimir de la pantalla, o desde una pantalla que no es la lista ni el
     *   ticket cobrado, la orden responde el error y no escribe nada.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Consultar el permiso de imprimir de la pantalla que pide el PDF.
     */
    public function test_sinElPermisoDeImprimirElPdfSeRechaza(): void
    {
        [$id] = $this->ticketCerrado();

        $sinPermiso = $this->pedirPdf($id, 'ticketCobrado.php', ['imprimir']);
        $otraPantalla = $this->pedirPdf($id, 'tpv.php');

        self::assertStringContainsString('No tiene permiso para imprimir tickets.', (string) ($sinPermiso['error'] ?? ''));
        self::assertStringContainsString('No tiene permiso para imprimir tickets.', (string) ($otraPantalla['error'] ?? ''));
        self::assertFileDoesNotExist($this->ficheroDe($id));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tpv/tareas.php
     *
     * @group defecto
     * @group impreso
     * @group bajo
     *
     * @que-ocurre-hoy No hay orden.
     * @que-deberia-ocurrir Un ticket que no es de la tienda de la sesion, o que no existe, no da PDF.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Leer el ticket en la tienda de la sesion y responder el error si no esta.
     */
    public function test_unTicketQueNoEstaNoDaPdf(): void
    {
        $respuesta = $this->pedirPdf(999999999, 'ListaTickets.php');

        self::assertStringContainsString('No se encuentra el ticket.', (string) ($respuesta['error'] ?? ''));
        self::assertFileDoesNotExist($this->ficheroDe(999999999));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tpv/ListaTickets.php
     * @codigo-afectado modulos/mod_tpv/ticketCobrado.php
     *
     * @group defecto
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy Las pantallas no ofrecen el ticket en PDF.
     * @que-deberia-ocurrir La lista, para el marcado, y el ticket cobrado ofrecen «PDF» solo con el permiso de
     *   imprimir.
     * @por-que-ocurre No existe el boton.
     * @como-deberia-funcionar Pintar el boton si la pantalla da el permiso de imprimir.
     */
    public function test_lasPantallasOfrecenElPdfSoloConElPermisoDeImprimir(): void
    {
        [$id] = $this->ticketCerrado();

        $lista = $this->pantalla('ListaTickets.php', ['estado' => 'Cerrado']);
        $listaSin = $this->pantalla('ListaTickets.php', ['estado' => 'Cerrado'], ['imprimir']);
        $ticket = $this->pantalla('ticketCobrado.php', ['id' => (string) $id]);
        $ticketSin = $this->pantalla('ticketCobrado.php', ['id' => (string) $id], ['imprimir']);

        self::assertStringContainsString("metodoClick('pdfTicket')", $lista);
        self::assertStringNotContainsString("metodoClick('pdfTicket')", $listaSin);
        self::assertStringContainsString("pdfTicketCerrado(" . $id . ", 'ticketCobrado.php')", $ticket);
        self::assertStringNotContainsString('pdfTicketCerrado(', $ticketSin);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tpv/tareas.php
     *
     * @group defecto
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy La orden que reimprime un ticket lo manda a la impresora sin consultar el permiso de imprimir.
     * @que-deberia-ocurrir Sin el permiso de imprimir de la lista ni del ticket cobrado, la orden responde el error y
     *   no imprime.
     * @por-que-ocurre La orden no consulta permisos (DEV-20).
     * @como-deberia-funcionar Consultar el permiso de imprimir de las dos pantallas que la piden.
     */
    public function test_sinElPermisoDeImprimirNoSeReimprime(): void
    {
        [$id] = $this->ticketCerrado();

        $salida = $this->ejecutar('tareas.php', [], ['pulsado' => 'ImprimirTicketCerrados', 'idTicketst' => (string) $id], ['imprimir']);
        $respuesta = json_decode(trim($salida), true) ?? [];

        self::assertStringContainsString('No tiene permiso para imprimir tickets.', (string) ($respuesta['error'] ?? ''));
        self::assertArrayNotHasKey('datosImpresion', $respuesta, 'No se prepara para imprimir');
    }

    /** @return array{0: int, 1: string, 2: string} Un ticket cerrado de la tienda, con lineas y desglose: su numero interno, su numero y el detalle de su primera linea. */
    private function ticketCerrado(): array
    {
        $fila = $this->db->query('SELECT t.id, t.Numticket, (SELECT l.cdetalle FROM ticketslinea l WHERE l.idticketst = t.id AND l.estadoLinea = \'Activo\' ORDER BY l.id LIMIT 1) AS detalle FROM ticketst t'
            . ' WHERE t.idTienda = ' . $this->idTienda . " AND t.estado = 'Cerrado' AND EXISTS (SELECT 1 FROM ticketslinea l WHERE l.idticketst = t.id AND l.estadoLinea = 'Activo')"
            . ' AND EXISTS (SELECT 1 FROM ticketstIva i WHERE i.idticketst = t.id) ORDER BY t.id LIMIT 1')->fetch_assoc();
        self::assertNotNull($fila, 'La base de pruebas no tiene un ticket cerrado con lineas y desglose');

        return [(int) $fila['id'], (string) $fila['Numticket'], (string) $fila['detalle']];
    }

    private function ficheroDe(int $id): string
    {
        $fichero = dirname(RUTA_TPVFOX) . '/datos/tmp/ticket' . $id . '.pdf';
        $this->escritos[] = $fichero;

        return $fichero;
    }

    /**
     * @param list<string> $sinPermiso
     * @return array<string, mixed>
     */
    private function pedirPdf(int $id, string $vista, array $sinPermiso = []): array
    {
        $this->ficheroDe($id);
        $salida = $this->ejecutar('tareas.php', [], ['pulsado' => 'pdfTicketCerrado', 'idTicketst' => (string) $id, 'vista' => $vista], $sinPermiso);

        return json_decode(trim($salida), true) ?? ['salida' => $salida];
    }

    /**
     * @param array<string, string> $consulta
     * @param list<string> $sinPermiso
     */
    private function pantalla(string $fichero, array $consulta, array $sinPermiso = []): string
    {
        return $this->ejecutar($fichero, $consulta, [], $sinPermiso);
    }

    /**
     * Ejecuta una pantalla o la orden en un PHP aparte, con la sesion del usuario de pruebas, los permisos del TPV
     * a 1 salvo los que se quitan, y en una transaccion que no se confirma.
     *
     * @param array<string, string> $consulta
     * @param array<string, string> $formulario
     * @param list<string> $sinPermiso
     */
    private function ejecutar(string $fichero, array $consulta, array $formulario, array $sinPermiso): string
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => $this->idTienda, 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas', 'nif' => 'B00000000', 'direccion' => 'Calle de pruebas 1', 'telefono' => '986000000', 'ano' => date('Y')],
        ];
        $quitar = $sinPermiso === [] ? 'FALSE' : 'accion IN (' . implode(', ', array_map(static fn (string $a): string => "'{$a}'", $sinPermiso)) . ')';
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = ' . var_export($formulario === [] ? 'GET' : 'POST', true) . '; $_SERVER["DOCUMENT_ROOT"] = "";'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_tpv/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_tpv', true) . ');'
            . ' $_POST = ["pulsado" => ""]; require ' . var_export(RUTA_TPVFOX . '/inicial.php', true) . ';'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ' new ClasePermisos($Usuario, $BDTpv);'
            . ' $BDTpv->query("UPDATE permisos SET permiso = IF(' . $quitar . ', 0, 1) WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_tpv\'");'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $_GET = ' . var_export($consulta, true) . ';'
            . ' $_POST = ' . var_export($formulario, true) . ';'
            . ' include ' . var_export($fichero, true) . ';';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);

        return implode("\n", $salida);
    }
}
