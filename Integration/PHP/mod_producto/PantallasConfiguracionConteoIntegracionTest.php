<?php

/**
 * La pantalla de la configuración de la hoja de conteo del local (`TQB/CC-2026-013`): la lista de hojas la ofrece solo con
 * el permiso de configurar; la pantalla, sin el permiso, no se pinta, y con él no enseña el token guardado; guardar pide
 * el testigo de la pantalla.
 *
 * Cada una se pinta en un PHP aparte, desde la carpeta del módulo, con la sesión del usuario de pruebas y una transacción
 * en su conexión que no se confirma.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class PantallasConfiguracionConteoIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private int $idTienda;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->idTienda = $siembra->tiendaPorDefecto();
    }

    /** @return list<string> El permiso de configurar y una configuración guardada con token. */
    private function preparacion(bool $puedeConfigurar, array $quePaso = []): array
    {
        $json = json_encode(['imagenes_url' => 'https://web.ejemplo/index.php', 'imagenes_token' => 'secreto-de-prueba', 'reserva_conteo_minutos' => '10', 'consumo_interno' => '0', 'que_paso' => $quePaso], JSON_UNESCAPED_UNICODE);
        return [
            // La acción Configurar es nueva: la base la tiene tras «Reorganizar permisos»; aquí se da en la transacción.
            "DELETE FROM permisos WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'ListaArticulosRegularizacion.php' AND accion = 'Configurar'",
            "INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (:usuario, 'mod_producto', 'ListaArticulosRegularizacion.php', 'Configurar', " . ($puedeConfigurar ? 1 : 0) . ')',
            "DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'",
            "INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'mod_producto_conteo', '" . str_replace("'", "''", $json) . "', NOW())",
        ];
    }

    /** @comportamiento La lista de hojas ofrece «Configuración» solo con el permiso de configurar. */
    public function test_laListaOfreceConfiguracionSoloConElPermiso(): void
    {
        $con = $this->pintar('ListaArticulosRegularizacion.php', $this->preparacion(true));
        $sin = $this->pintar('ListaArticulosRegularizacion.php', $this->preparacion(false));

        self::assertStringContainsString('ConfiguracionConteo.php', $con['html'], $con['errores']);
        self::assertStringNotContainsString('ConfiguracionConteo.php', $sin['html'], $sin['errores']);
    }

    /** @comportamiento Sin el permiso la pantalla no se pinta; con él, dice que hay token sin enseñarlo. */
    public function test_laPantallaPideElPermisoYNoEnsenaElToken(): void
    {
        $sin = $this->pintar('ConfiguracionConteo.php', $this->preparacion(false));
        $con = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true));

        self::assertStringNotContainsString('formConfiguracionConteo', $sin['html']);
        self::assertStringContainsString('formConfiguracionConteo', $con['html'], $con['errores']);
        self::assertStringContainsString('https://web.ejemplo/index.php', $con['html']);
        self::assertStringContainsString('Hay un token guardado', $con['html']);
        self::assertStringNotContainsString('secreto-de-prueba', $con['html'] . $con['errores']);
    }

    /** @comportamiento Guardar desde la pantalla, con su testigo, guarda; sin el testigo, no guarda nada. */
    public function test_guardarPideElTestigo(): void
    {
        $formulario = ['accion' => 'guardar', 'imagenes_url' => 'https://otra.ejemplo/index.php', 'imagenes_token' => '', 'reserva_conteo_minutos' => '20', 'consumo_interno' => '0'];

        $sinTestigo = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true), $formulario + ['testigo' => 'inventado']);
        $conTestigo = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true), $formulario, true);

        self::assertSame('https://web.ejemplo/index.php', $sinTestigo['guardada']['imagenes_url'] ?? null, $sinTestigo['errores']);
        self::assertSame('https://otra.ejemplo/index.php', $conTestigo['guardada']['imagenes_url'] ?? null, $conTestigo['errores']);
        self::assertSame('20', (string) ($conTestigo['guardada']['reserva_conteo_minutos'] ?? ''));
        self::assertSame('secreto-de-prueba', $conTestigo['guardada']['imagenes_token'] ?? null, 'El token vacío conserva el guardado');
        self::assertStringNotContainsString('secreto-de-prueba', $conTestigo['html']);
    }

    /** @comportamiento La pantalla enseña los «qué pasó» predefinidos guardados en filas, con filas en blanco para añadir, marca la que tiene una causa que ya no vale y guarda las que se envían. */
    public function test_laPantallaEnsenaYGuardaLosQuePasoPredefinidos(): void
    {
        $guardadas = [['id' => 4, 'texto' => 'Rotura en cámara', 'causa' => ''], ['id' => 5, 'texto' => 'Diferencia de peso', 'causa' => 'proveedor:99999999']];
        $con = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true, $guardadas));

        self::assertStringContainsString('name="que_paso[0][texto]"', $con['html'], $con['errores']);
        self::assertStringContainsString('value="Rotura en cámara"', $con['html']);
        self::assertStringContainsString('value="Diferencia de peso"', $con['html']);
        self::assertStringContainsString('name="que_paso[2][texto]"', $con['html'], 'Hay filas en blanco para añadir');
        self::assertStringContainsString('ya no vale', $con['html'], 'La causa que ya no existe se marca');

        $formulario = ['accion' => 'guardar', 'imagenes_url' => 'https://web.ejemplo/index.php', 'imagenes_token' => '', 'reserva_conteo_minutos' => '10', 'consumo_interno' => '0', 'max_aplicados_abiertos' => '1',
            'que_paso' => [['id' => '4', 'texto' => 'Rotura en cámara frigorífica', 'causa' => ''], ['id' => '', 'texto' => 'Merma', 'causa' => ''], ['id' => '', 'texto' => '', 'causa' => '']]];
        $guardado = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true, $guardadas), $formulario, true);
        $sinPermiso = $this->pintar('ConfiguracionConteo.php', $this->preparacion(false, $guardadas), $formulario, true);

        $lista = $guardado['guardada']['que_paso'] ?? [];
        self::assertSame(['Rotura en cámara frigorífica', 'Merma'], array_column($lista, 'texto'), $guardado['errores']);
        self::assertSame(4, (int) $lista[0]['id']);
        self::assertCount(2, $sinPermiso['guardada']['que_paso'] ?? [], 'Sin el permiso no se guarda');
        self::assertSame('Rotura en cámara', $sinPermiso['guardada']['que_paso'][0]['texto']);
    }

    /** @comportamiento La pantalla enseña la pregunta de los productos de peso a 0 —«sí» sin nada guardado—, avisa de la hoja a mano, y guardarla, con el testigo, la cambia (`TQB/CC-2026-038`). */
    public function test_laPantallaEnseñaLaPreguntaDeLosCeros(): void
    {
        $con = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true));

        self::assertStringContainsString('name="preguntar_ceros_pedido"', $con['html'], $con['errores']);
        self::assertMatchesRegularExpression('/<option value="1" selected[^>]*>/', $con['html'], 'Sin nada guardado, «sí»');
        self::assertStringContainsString('a mano', $con['html'], 'Avisa de que con «no» la hoja se crea a mano');

        $formulario = ['accion' => 'guardar', 'imagenes_url' => 'https://web.ejemplo/index.php', 'imagenes_token' => '', 'reserva_conteo_minutos' => '10', 'consumo_interno' => '0', 'preguntar_ceros_pedido' => '0'];
        $guardado = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true), $formulario, true);
        $sinPermiso = $this->pintar('ConfiguracionConteo.php', $this->preparacion(false), $formulario, true);

        self::assertSame('0', (string) ($guardado['guardada']['preguntar_ceros_pedido'] ?? ''), $guardado['errores']);
        self::assertArrayNotHasKey('preguntar_ceros_pedido', $sinPermiso['guardada'] ?? [], 'Sin el permiso no se guarda');
    }

    /** @comportamiento La pantalla enseña el máximo de aplicados abiertos con su valor guardado y lo explica; guardarlo, con el testigo, lo cambia. */
    public function test_laPantallaEnseñaElMaximo(): void
    {
        $con = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true));

        self::assertStringContainsString('Máximo de aplicados abiertos por producto', $con['html'], $con['errores']);
        self::assertStringContainsString('name="max_aplicados_abiertos"', $con['html']);
        self::assertMatchesRegularExpression('/name="max_aplicados_abiertos"[^>]*value="1"/', $con['html'], 'Sin nada guardado enseña el 1');

        $formulario = ['accion' => 'guardar', 'imagenes_url' => 'https://web.ejemplo/index.php', 'imagenes_token' => '', 'reserva_conteo_minutos' => '10', 'consumo_interno' => '0', 'max_aplicados_abiertos' => '3'];
        $guardado = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true), $formulario, true);
        $sinPermiso = $this->pintar('ConfiguracionConteo.php', $this->preparacion(false), $formulario, true);

        self::assertSame('3', (string) ($guardado['guardada']['max_aplicados_abiertos'] ?? ''), $guardado['errores']);
        self::assertArrayNotHasKey('max_aplicados_abiertos', $sinPermiso['guardada'] ?? [], 'Sin el permiso no se guarda');
    }

    /** @comportamiento La pantalla enseña los días y los productos del reconteo con sus valores; guardarlos, con el testigo, los cambia (`TQB/CC-2026-043`). */
    public function test_laPantallaEnseñaLosParametrosDelReconteo(): void
    {
        $con = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true));

        self::assertMatchesRegularExpression('/name="reconteo_dias"[^>]*min="1" max="90"[^>]*value="7"/', $con['html'], $con['errores']);
        self::assertMatchesRegularExpression('/name="reconteo_productos"[^>]*min="1" max="200"[^>]*value="30"/', $con['html']);

        $formulario = ['accion' => 'guardar', 'imagenes_url' => 'https://web.ejemplo/index.php', 'imagenes_token' => '', 'reserva_conteo_minutos' => '10', 'consumo_interno' => '0',
            'reconteo_dias' => '14', 'reconteo_productos' => '50'];
        $guardado = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true), $formulario, true);

        self::assertSame('14', (string) ($guardado['guardada']['reconteo_dias'] ?? ''), $guardado['errores']);
        self::assertSame('50', (string) ($guardado['guardada']['reconteo_productos'] ?? ''));
    }

    /** @comportamiento La pantalla de la configuración no lleva estilos en línea: carga la hoja de estilos del módulo con su versión. */
    public function test_laPantallaCargaLosEstilosDelModulo(): void
    {
        $con = $this->pintar('ConfiguracionConteo.php', $this->preparacion(true));

        self::assertMatchesRegularExpression('#modulos/mod_producto/css/mod_producto\.css\?v=\d+#', $con['html'], $con['errores']);
        self::assertStringNotContainsString('style="', explode('<div class="container">', $con['html'])[1] ?? '');
    }

    /**
     * Pinta una pantalla del módulo en un PHP aparte, con lo preparado; con formulario, lo envía, con el testigo de la
     * pantalla si se pide. Devuelve también la configuración guardada al terminar.
     *
     * @param list<string> $preparacion
     * @param array<string, string> $formulario
     * @return array{html: string, errores: string, guardada: array<string, mixed>|null}
     */
    private function pintar(string $fichero, array $preparacion, array $formulario = [], bool $conTestigo = false): array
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
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $_POST = ' . var_export($formulario, true) . ';'
            . ($conTestigo ? ' include_once $URLCom . "/clases/ClaseTestigo.php"; $_POST["testigo"] = (new ClaseTestigo())->crear("conteo_configuracion");' : '')
            . ' register_shutdown_function(function () use ($BDTpv) { $fila = $BDTpv->query("SELECT configuracion FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = \'mod_producto_conteo\'")->fetch_row();'
            . ' echo "\n@@GUARDADA@@" . ($fila ? $fila[0] : "null"); });'
            . ' include ' . var_export($fichero, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'confconteo');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        [$html, $guardada] = array_pad(explode('@@GUARDADA@@', implode("\n", $salida), 2), 2, 'null');
        $pintada = ['html' => trim($html), 'errores' => (string) file_get_contents($errores), 'guardada' => json_decode(trim($guardada), true)];
        unlink($errores);

        return $pintada;
    }
}
