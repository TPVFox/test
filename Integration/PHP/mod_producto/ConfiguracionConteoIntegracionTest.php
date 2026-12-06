<?php

/**
 * La configuración de la hoja de conteo de cada local (`TQB/CC-2026-013`): la web y el token de las imágenes, los minutos
 * de la reserva y el cliente del consumo interno. Se guarda en la base de datos del local, sobre los valores por defecto
 * del módulo, que no llevan token; el token nunca sale a la pantalla. Un valor no válido no guarda nada.
 *
 * Cada caso corre dentro de una transacción que se deshace al terminar.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class ConfiguracionConteoIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private \ClaseHojasConteo $hojas;
    private int $tienda;
    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseArticulosStocks.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
        // Sin configuración guardada del local, dentro de la transacción del caso
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'");
        $this->hojas = new \ClaseHojasConteo();
    }

    /** Un cliente en ese estado. */
    private function cliente(string $nombre, string $estado): int
    {
        $id = $this->siembra->cliente($nombre);
        $this->db->query("UPDATE clientes SET estado = '{$estado}' WHERE idClientes = {$id}");

        return $id;
    }

    /** @return array<string, mixed> Una configuración válida completa, con lo que cambie el caso. */
    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'imagenes_url' => 'https://web.ejemplo/index.php',
            'imagenes_token' => 'token-de-prueba',
            'reserva_conteo_minutos' => '15',
            'consumo_interno' => '0',
        ];
    }

    /** @comportamiento Sin nada guardado rigen los valores por defecto del módulo, y su fichero no lleva token. */
    public function test_sinNadaGuardadoRigenLosValoresPorDefecto(): void
    {
        self::assertSame(
            ['consumo_interno' => 0, 'reserva_conteo_minutos' => 10, 'imagenes_url' => '', 'imagenes_token' => '', 'max_aplicados_abiertos' => 1, 'que_paso' => [], 'preguntar_ceros_pedido' => 1, 'reconteo_dias' => 7, 'reconteo_productos' => 30],
            $this->hojas->configuracionConteo()
        );
        self::assertStringNotContainsString('token', (string) file_get_contents(RUTA_TPVFOX . '/modulos/mod_producto/parametros.xml'));
    }

    /** @comportamiento Lo guardado se lee después, y guardar otra vez lo sustituye, en una sola fila del local. */
    public function test_loGuardadoSeLeeYSeSustituye(): void
    {
        $cliente = $this->cliente('Consumo interno', 'Activo');
        self::assertTrue($this->hojas->guardarConfiguracionConteo($this->datos())['ok'] ?? false);
        $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos(['reserva_conteo_minutos' => '30', 'consumo_interno' => (string) $cliente]));

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame(
            ['consumo_interno' => $cliente, 'reserva_conteo_minutos' => 30, 'imagenes_url' => 'https://web.ejemplo/index.php', 'imagenes_token' => 'token-de-prueba', 'max_aplicados_abiertos' => 1, 'que_paso' => [], 'preguntar_ceros_pedido' => 1, 'reconteo_dias' => 7, 'reconteo_productos' => 30],
            (new \ClaseHojasConteo())->configuracionConteo()
        );
        $filas = (int) $this->db->query("SELECT COUNT(*) FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'")->fetch_row()[0];
        self::assertSame(1, $filas);
    }

    /** @comportamiento Un token vacío conserva el guardado; «Quitar el token» lo borra. */
    public function test_elTokenVacioConservaElGuardadoYQuitarLoBorra(): void
    {
        $this->hojas->guardarConfiguracionConteo($this->datos());

        $this->hojas->guardarConfiguracionConteo($this->datos(['imagenes_token' => '']));
        self::assertSame('token-de-prueba', $this->hojas->configuracionConteo()['imagenes_token']);

        $this->hojas->guardarConfiguracionConteo($this->datos(['imagenes_token' => '', 'quitar_token' => '1']));
        self::assertSame('', $this->hojas->configuracionConteo()['imagenes_token']);
    }

    /** @comportamiento Una dirección que no es web, unos minutos fuera de 1 a 240 o un cliente que no existe o es Especial no guardan nada. */
    public function test_unValorNoValidoNoGuardaNada(): void
    {
        $this->hojas->guardarConfiguracionConteo($this->datos());
        $antes = $this->hojas->configuracionConteo();
        $especial = $this->cliente('Mermas', 'Especial');
        $malos = [
            ['imagenes_url' => 'ftp://web.ejemplo'],
            ['imagenes_url' => 'javascript:alert(1)'],
            ['reserva_conteo_minutos' => '0'],
            ['reserva_conteo_minutos' => '241'],
            ['reserva_conteo_minutos' => 'diez'],
            ['consumo_interno' => '99999999'],
            ['consumo_interno' => (string) $especial],
        ];
        foreach ($malos as $malo) {
            $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos($malo + ['imagenes_token' => 'otro-token']));

            self::assertFalse($respuesta['ok'] ?? true, json_encode($malo));
            self::assertNotSame('', (string) ($respuesta['error'] ?? ''), json_encode($malo));
            self::assertSame($antes, $this->hojas->configuracionConteo(), json_encode($malo));
        }
    }

    /** @comportamiento El máximo de aplicados abiertos se guarda y se lee; si el formulario no lo trae, conserva lo guardado. */
    public function test_elMaximoSeGuardaYSiFaltaConservaElGuardado(): void
    {
        foreach (['0' => 0, '2' => 2, '50' => 50] as $texto => $valor) {
            $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos(['max_aplicados_abiertos' => (string) $texto]));

            self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
            self::assertSame($valor, $this->hojas->configuracionConteo()['max_aplicados_abiertos']);
        }
        $this->hojas->guardarConfiguracionConteo($this->datos(['max_aplicados_abiertos' => '3']));
        $this->hojas->guardarConfiguracionConteo($this->datos());
        self::assertSame(3, $this->hojas->configuracionConteo()['max_aplicados_abiertos']);
    }

    /**
     * @comportamiento Los días y los productos del reconteo valen 7 y 30 sin nada guardado y en una configuración guardada
     *   antes de los parámetros; se guardan y se leen, y si el formulario no los trae se conserva lo guardado (`TQB/CC-2026-043`).
     */
    public function test_losParametrosDelReconteoSeGuardanYSeLeen(): void
    {
        self::assertSame(7, $this->hojas->configuracionConteo()['reconteo_dias']);
        self::assertSame(30, $this->hojas->configuracionConteo()['reconteo_productos']);

        foreach ([['1', '1'], ['90', '200'], ['14', '50']] as [$dias, $productos]) {
            $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos(['reconteo_dias' => $dias, 'reconteo_productos' => $productos]));

            self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
            self::assertSame((int) $dias, $this->hojas->configuracionConteo()['reconteo_dias']);
            self::assertSame((int) $productos, $this->hojas->configuracionConteo()['reconteo_productos']);
        }
        $this->hojas->guardarConfiguracionConteo($this->datos());
        self::assertSame(14, $this->hojas->configuracionConteo()['reconteo_dias']);
        self::assertSame(50, $this->hojas->configuracionConteo()['reconteo_productos']);
        self::assertSame(14, $this->hojas->configuracionParaPantalla()['reconteo_dias']);
        self::assertSame(50, $this->hojas->configuracionParaPantalla()['reconteo_productos']);
    }

    /** @comportamiento Unos días o unos productos del reconteo fuera de rango no guardan nada (`TQB/CC-2026-043`). */
    public function test_unParametroDelReconteoFueraDeRangoNoGuardaNada(): void
    {
        foreach ([['reconteo_dias' => '0'], ['reconteo_dias' => '91'], ['reconteo_dias' => 'siete'], ['reconteo_productos' => '0'], ['reconteo_productos' => '201']] as $malo) {
            $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos($malo + ['reserva_conteo_minutos' => '99']));

            self::assertFalse($respuesta['ok'] ?? true, json_encode($malo));
            self::assertSame(10, $this->hojas->configuracionConteo()['reserva_conteo_minutos'], json_encode($malo));
        }
    }

    /** @comportamiento La pregunta de los productos de peso a 0 vale «sí» sin nada guardado y en una configuración guardada antes del parámetro (`TQB/CC-2026-038`). */
    public function test_laPreguntaDeLosCerosVaPorDefectoYSeConservaSiFalta(): void
    {
        self::assertSame(1, $this->hojas->configuracionConteo()['preguntar_ceros_pedido']);

        $this->db->query("INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'mod_producto_conteo', '{\"reserva_conteo_minutos\":\"20\"}', NOW())");

        self::assertSame(1, $this->hojas->configuracionConteo()['preguntar_ceros_pedido']);
        self::assertSame(20, $this->hojas->configuracionConteo()['reserva_conteo_minutos']);
    }

    /** @comportamiento La pregunta de los 0 se guarda como 0 o 1 y se lee; si el formulario no la trae, conserva lo guardado. */
    public function test_laPreguntaDeLosCerosSeGuardaYSeLee(): void
    {
        foreach (['0' => 0, '1' => 1, '0 ' => 0] as $texto => $valor) {
            $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos(['preguntar_ceros_pedido' => (string) $texto]));

            self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
            self::assertSame($valor, $this->hojas->configuracionConteo()['preguntar_ceros_pedido']);
        }
        $this->hojas->guardarConfiguracionConteo($this->datos(['preguntar_ceros_pedido' => '0']));
        $this->hojas->guardarConfiguracionConteo($this->datos());
        self::assertSame(0, $this->hojas->configuracionConteo()['preguntar_ceros_pedido'], 'Sin el campo conserva lo guardado');
    }

    /** @comportamiento Un valor de la pregunta de los 0 que no es 0 ni 1 no guarda nada, ni el resto de la configuración. */
    public function test_unValorDeLaPreguntaDeLosCerosQueNoEsCeroNiUnoNoGuardaNada(): void
    {
        $this->hojas->guardarConfiguracionConteo($this->datos(['preguntar_ceros_pedido' => '0']));
        $antes = $this->hojas->configuracionConteo();
        foreach (['2', '-1', 'no', '0.5', ''] as $malo) {
            $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos(['preguntar_ceros_pedido' => $malo, 'reserva_conteo_minutos' => '99']));

            self::assertFalse($respuesta['ok'] ?? true, json_encode($malo));
            self::assertNotSame('', (string) ($respuesta['error'] ?? ''), json_encode($malo));
            self::assertSame($antes, $this->hojas->configuracionConteo(), json_encode($malo));
        }
    }

    /** @comportamiento Un valor guardado ilegible de la pregunta de los 0 no se interpreta: rige «sí». */
    public function test_unValorIlegibleDeLaPreguntaDeLosCerosVale1(): void
    {
        foreach (['x', '7', '-1'] as $ilegible) {
            $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'");
            $this->db->query("INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'mod_producto_conteo', '{\"preguntar_ceros_pedido\":\"{$ilegible}\"}', NOW())");

            self::assertSame(1, $this->hojas->configuracionConteo()['preguntar_ceros_pedido'], $ilegible);
        }
    }

    /** @comportamiento Un máximo que no es un entero de 0 a 50 no guarda nada, ni el resto de la configuración. */
    public function test_unMaximoNoValidoNoGuardaNada(): void
    {
        $this->hojas->guardarConfiguracionConteo($this->datos(['max_aplicados_abiertos' => '2']));
        $antes = $this->hojas->configuracionConteo();
        foreach (['-1', '51', 'dos', '1.5', ''] as $malo) {
            $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos(['max_aplicados_abiertos' => $malo, 'reserva_conteo_minutos' => '99']));

            self::assertFalse($respuesta['ok'] ?? true, json_encode($malo));
            self::assertNotSame('', (string) ($respuesta['error'] ?? ''), json_encode($malo));
            self::assertSame($antes, $this->hojas->configuracionConteo(), json_encode($malo));
        }
    }

    /** Un proveedor en ese estado, con su causa en el formato de la configuración. */
    private function causaProveedor(string $nombre, string $estado = 'Especial'): string
    {
        $id = $this->siembra->proveedor($nombre);
        $this->db->query("UPDATE proveedores SET estado = '{$estado}' WHERE idProveedor = {$id}");

        return 'proveedor:' . $id;
    }

    /** @comportamiento Los «qué pasó» predefinidos se guardan y se leen con su texto, su causa y su identificador; una fila vacía no se guarda; el campo ausente conserva la lista. */
    public function test_losQuePasoPredefinidosSeGuardanYSeLeen(): void
    {
        $causa = $this->causaProveedor('Diferencias de peso');
        $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos(['que_paso' => [
            ['id' => '', 'texto' => 'Diferencia de peso, sin causa conocida', 'causa' => $causa],
            ['id' => '', 'texto' => '', 'causa' => ''],
            ['id' => '', 'texto' => 'Rotura en cámara', 'causa' => ''],
        ]]));

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $lista = $this->hojas->configuracionConteo()['que_paso'];
        self::assertCount(2, $lista);
        self::assertSame(['Diferencia de peso, sin causa conocida', $causa], [$lista[0]['texto'], $lista[0]['causa']]);
        self::assertSame(['Rotura en cámara', ''], [$lista[1]['texto'], $lista[1]['causa']]);
        self::assertNotSame($lista[0]['id'], $lista[1]['id']);

        // Guardar otra vez, con el identificador de cada una: no cambia; con el campo ausente, la lista se conserva
        $this->hojas->guardarConfiguracionConteo($this->datos(['que_paso' => [
            ['id' => (string) $lista[1]['id'], 'texto' => 'Rotura en cámara frigorífica', 'causa' => ''],
        ]]));
        $despues = $this->hojas->configuracionConteo()['que_paso'];
        self::assertCount(1, $despues);
        self::assertSame($lista[1]['id'], $despues[0]['id']);
        $this->hojas->guardarConfiguracionConteo($this->datos());
        self::assertSame($despues, $this->hojas->configuracionConteo()['que_paso']);
    }

    /** @comportamiento Una opción sin texto, desmedida, con una causa que no existe, no es Especial o no tiene el formato, o más de 20 opciones, no guardan nada. */
    public function test_unQuePasoNoValidoNoGuardaNada(): void
    {
        $buena = $this->causaProveedor('Diferencias de peso');
        $this->hojas->guardarConfiguracionConteo($this->datos(['que_paso' => [['id' => '', 'texto' => 'Rotura', 'causa' => $buena]]]));
        $antes = $this->hojas->configuracionConteo();
        $activo = $this->causaProveedor('Un proveedor normal', 'Activo');
        $malos = [
            'sin texto' => [['id' => '', 'texto' => '', 'causa' => $buena]],
            'texto desmedido' => [['id' => '', 'texto' => str_repeat('a', 101), 'causa' => '']],
            'causa que no existe' => [['id' => '', 'texto' => 'Rotura', 'causa' => 'proveedor:99999999']],
            'causa que no es Especial' => [['id' => '', 'texto' => 'Rotura', 'causa' => $activo]],
            'causa sin formato' => [['id' => '', 'texto' => 'Rotura', 'causa' => 'cualquiera']],
            'consumo interno sin definir' => [['id' => '', 'texto' => 'Rotura', 'causa' => 'consumo:0']],
            'más de 20' => array_fill(0, 21, ['id' => '', 'texto' => 'Rotura', 'causa' => '']),
        ];
        foreach ($malos as $caso => $lista) {
            $respuesta = $this->hojas->guardarConfiguracionConteo($this->datos(['que_paso' => $lista, 'reserva_conteo_minutos' => '99']));

            self::assertFalse($respuesta['ok'] ?? true, $caso);
            self::assertNotSame('', (string) ($respuesta['error'] ?? ''), $caso);
            self::assertSame($antes, $this->hojas->configuracionConteo(), $caso);
        }
    }

    /** @comportamiento Los datos de la pantalla marcan la opción cuya causa ya no vale, y dan el nombre de la que sí. */
    public function test_laPantallaMarcaLaOpcionConCausaQueNoVale(): void
    {
        $causa = $this->causaProveedor('Diferencias de peso');
        $this->hojas->guardarConfiguracionConteo($this->datos(['que_paso' => [
            ['id' => '', 'texto' => 'Con causa', 'causa' => $causa],
            ['id' => '', 'texto' => 'Sin causa', 'causa' => ''],
        ]]));
        $antes = $this->hojas->configuracionParaPantalla()['que_paso'];
        self::assertSame([true, true], [$antes[0]['causa_valida'], $antes[1]['causa_valida']]);

        $this->db->query('UPDATE proveedores SET estado = \'Activo\' WHERE idProveedor = ' . (int) substr($causa, 10));
        $despues = $this->hojas->configuracionParaPantalla()['que_paso'];
        self::assertSame([false, true], [$despues[0]['causa_valida'], $despues[1]['causa_valida']]);
    }

    /** @comportamiento La reserva, la imagen y el consumo interno leen la configuración del local. */
    public function test_laReservaLaImagenYElConsumoInternoLeenLaConfiguracion(): void
    {
        $cliente = $this->cliente('Consumo interno', 'Activo');
        $this->hojas->guardarConfiguracionConteo($this->datos(['reserva_conteo_minutos' => '30', 'consumo_interno' => (string) $cliente]));

        self::assertSame($cliente, $this->hojas->consumoInterno());

        $a = $this->siembra->articulo('Limón');
        $this->siembra->existenciaRegistrada($a, 1.0);
        $this->db->query("INSERT INTO articulosCodigoBarras (idArticulo, codBarras) VALUES ({$a}, '8410000000031')");
        $creada = $this->hojas->crear($this->tienda, $this->usuario, [$a]);
        $hoja = (int) $creada['id'];
        $this->hojas->siguienteParaContar($hoja, $this->usuario + 1000);
        $this->db->query("UPDATE stocksRegularizacion SET cuentaDesde = DATE_SUB(NOW(), INTERVAL 20 MINUTE) WHERE idstocksRegularizaciont = {$hoja}");
        self::assertNull($this->hojas->siguienteParaContar($hoja, $this->usuario)['linea'], 'Con 30 minutos, a los 20 sigue reservado');

        $pedida = [];
        $this->hojas->respuestaWeb = function ($url) use (&$pedida) {
            $pedida[] = $url;

            return json_encode(['products' => [['image' => 'https://web.ejemplo/limon.jpg']]]);
        };
        self::assertSame('https://web.ejemplo/limon.jpg', $this->hojas->imagenDelProducto($a));
        self::assertStringStartsWith('https://web.ejemplo/index.php/results,1-4?', $pedida[0]);
        self::assertStringContainsString('=token-de-prueba&', $pedida[0]);
    }

    /** @comportamiento Los datos de la pantalla dicen si hay token, nunca su valor. */
    public function test_laPantallaNoLlevaElToken(): void
    {
        self::assertFalse($this->hojas->configuracionParaPantalla()['hay_token']);

        $this->hojas->guardarConfiguracionConteo($this->datos());
        $pantalla = $this->hojas->configuracionParaPantalla();

        self::assertTrue($pantalla['hay_token']);
        self::assertSame('https://web.ejemplo/index.php', $pantalla['imagenes_url']);
        self::assertStringNotContainsString('token-de-prueba', json_encode($pantalla));
    }
}
