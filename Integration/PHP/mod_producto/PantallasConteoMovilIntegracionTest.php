<?php

/**
 * Las pantallas de contar desde el móvil (`TQB/CC-2026-013`): la hoja ofrece «Contar con tarjetas» solo con el permiso de
 * contar y estando en creación o en conteo, y la página de las tarjetas pide el primer producto; sin el permiso o con la
 * hoja terminada, avisa y no ofrece nada.
 *
 * Cada una se pinta en un PHP aparte, desde la carpeta del módulo, con la sesión del usuario de pruebas y una transacción
 * en su conexión que no se confirma: la hoja que siembra el caso se deshace al terminar el proceso.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class PantallasConteoMovilIntegracionTest extends CasoIntegracion
{
    private const HOJA = 99001;

    private int $idUsuario;

    private int $idTienda;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->idTienda = $siembra->tiendaPorDefecto();
    }

    /** @return list<string> */
    private function hoja(string $estado, bool $puedeContar): array
    {
        return [
            'UPDATE permisos SET permiso = ' . ($puedeContar ? 1 : 0) . " WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'hojaConteo.php' AND accion = 'Contar'",
            "INSERT INTO stocksRegularizaciont (id, Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES (" . self::HOJA . ", '2026-12-04 09:00:00', :tienda, :usuario, 'A mano', '{$estado}')",
        ];
    }

    /** @comportamiento La hoja en creación ofrece «Contar con tarjetas» con el permiso de contar. */
    public function test_laHojaOfreceContarConTarjetasConElPermiso(): void
    {
        $pantalla = $this->pintar('hojaConteo.php', $this->hoja('En creación', true));

        self::assertStringContainsString('hojaConteoMovil.php?id=' . self::HOJA, $pantalla['html'], $pantalla['errores']);
    }

    /** @comportamiento Sin el permiso de contar, o con la hoja terminada, no ofrece las tarjetas. */
    public function test_sinPermisoOTerminadaNoOfreceLasTarjetas(): void
    {
        $sin = $this->pintar('hojaConteo.php', $this->hoja('En creación', false));
        $terminada = $this->pintar('hojaConteo.php', $this->hoja('Contada', true));

        self::assertStringNotContainsString('hojaConteoMovil.php', $sin['html']);
        self::assertStringNotContainsString('hojaConteoMovil.php', $terminada['html']);
    }

    /** @comportamiento La página de las tarjetas pide el primer producto de la hoja. */
    public function test_laPaginaDeLasTarjetasPideElPrimerProducto(): void
    {
        $pantalla = $this->pintar('hojaConteoMovil.php', $this->hoja('En conteo', true));

        self::assertStringContainsString('id="tarjetaMovil"', $pantalla['html'], $pantalla['errores']);
        self::assertStringContainsString('entrarConteoMovil(' . self::HOJA . ')', $pantalla['html']);
    }

    /** @comportamiento La página de las tarjetas lanza la precarga de las imágenes de la hoja al entrar; sin permiso o con la hoja terminada, no (`TQB/CC-2026-034`). */
    public function test_laPaginaDeLasTarjetasLanzaLaPrecargaDeLasImagenes(): void
    {
        $con = $this->pintar('hojaConteoMovil.php', $this->hoja('En conteo', true));
        $sin = $this->pintar('hojaConteoMovil.php', $this->hoja('En conteo', false));

        self::assertStringContainsString('entrarConteoMovil(' . self::HOJA . ')', $con['html'], $con['errores']);
        self::assertStringNotContainsString('entrarConteoMovil(', $sin['html']);
    }

    /**
     * @comportamiento La página de las tarjetas registra el arrastre entero, deja pasar solo el desplazamiento vertical y lleva la etiqueta del gesto (`TQB/CC-2026-035`).
     *   Los oyentes los pone `iniciarGestosConteoMovil()` de `funciones.js`, y el desplazamiento vertical, la hoja de estilos
     *   del módulo (`TQB/CC-2026-059`).
     */
    public function test_laPaginaDeLasTarjetasRegistraElArrastre(): void
    {
        $pantalla = $this->pintar('hojaConteoMovil.php', $this->hoja('En conteo', true));
        $estilos = (string) @file_get_contents(RUTA_TPVFOX . '/modulos/mod_producto/css/mod_producto.css');

        foreach (['iniciarGestosConteoMovil()', 'modulos/mod_producto/css/mod_producto.css', 'id="tarjetaMovil" class="tarjetaMovil', 'id="etiquetaGestoMovil"'] as $esperado) {
            self::assertStringContainsString($esperado, $pantalla['html'], $pantalla['errores']);
        }
        self::assertMatchesRegularExpression('/\.tarjetaMovil\s*\{[^}]*touch-action: pan-y/', $estilos);
    }

    /** @comportamiento La página de las tarjetas no lleva estilos en línea y carga sus scripts con su versión, para que el navegador no use uno viejo. */
    public function test_laPaginaDeLasTarjetasCargaSusScriptsYEstilosConVersion(): void
    {
        $pantalla = $this->pintar('hojaConteoMovil.php', $this->hoja('En conteo', true));
        $pagina = explode('<template', $pantalla['html'])[0];

        foreach (['controllers/global.js', 'plugins/modal/func_modal.js', 'mod_producto/funciones.js', 'css/mod_producto.css'] as $fichero) {
            self::assertMatchesRegularExpression('#' . preg_quote($fichero, '#') . '\?v=\d+#', $pantalla['html'], $fichero);
        }
        self::assertStringNotContainsString('style="', explode('<div class="container">', $pagina)[1] ?? '', $pantalla['errores']);
    }

    /** @comportamiento Sin el permiso de contar, o con la hoja terminada, la página avisa y no pide nada. */
    public function test_sinPermisoOTerminadaLaPaginaAvisa(): void
    {
        $sin = $this->pintar('hojaConteoMovil.php', $this->hoja('En conteo', false));
        $terminada = $this->pintar('hojaConteoMovil.php', $this->hoja('Contada', true));

        foreach ([$sin, $terminada] as $pantalla) {
            self::assertStringContainsString('No se puede contar esta hoja', $pantalla['html'], $pantalla['errores']);
            self::assertStringNotContainsString('siguienteConteoMovil(', $pantalla['html']);
        }
    }

    /**
     * @comportamiento La página de las tarjetas lleva su ventana, el aviso de la pantalla y en la vista la pregunta de
     *   si ya estaba contado; sin poder contar, lo dice con el aviso compuesto.
     */
    public function test_laPaginaDeLasTarjetasLlevaSuVentanaYSusAvisos(): void
    {
        $pantalla = $this->pintar('hojaConteoMovil.php', $this->hoja('En conteo', true));
        $sin = $this->pintar('hojaConteoMovil.php', $this->hoja('En conteo', false));

        foreach (['id="ventanaModal"', 'func_modal.js', 'id="avisoHojaConteo"', '<template id="preguntaYaConstaba">', '<template id="tarjetaConteoMovil">'] as $esperado) {
            self::assertStringContainsString($esperado, $pantalla['html'], $pantalla['errores']);
        }
        self::assertStringContainsString('<strong>warning </strong><br/> No se puede contar esta hoja', $sin['html']);
    }

    /**
     * Pinta una pantalla del módulo en un PHP aparte, con la hoja sembrada.
     *
     * @param list<string> $preparacion
     * @return array{html: string, errores: string}
     */
    private function pintar(string $fichero, array $preparacion): array
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => $this->idTienda, 'razonsocial' => 'Tienda de pruebas'],
        ];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_producto/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_producto', true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ' new ClasePermisos($Usuario, $BDTpv);'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_producto\'");'
            . ' $ids = [":usuario" => "' . $this->idUsuario . '", ":tienda" => "' . $this->idTienda . '"];'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(strtr($sql, $ids)); }'
            . ' $_GET = ["id" => ' . self::HOJA . '];'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include ' . var_export($fichero, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'movil');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        $pintada = ['html' => trim(implode("\n", $salida)), 'errores' => (string) file_get_contents($errores)];
        unlink($errores);

        return $pintada;
    }
}
