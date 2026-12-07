<?php

/**
 * Contar desde el móvil, producto a producto (`TQB/CC-2026-013`): cada conteo se guarda al anotarlo, con su hora y
 * con el stock que lee el servidor en ese momento; el producto que alguien está contando no se ofrece a nadie más;
 * un producto que ya constaba no se pisa; sin cantidad anotada no se guarda nada; la imagen del producto, que pide el
 * servidor a la web de la tienda, es una ayuda que puede faltar. Contar no cambia el stock.
 *
 * Cada caso corre dentro de una transacción que se deshace al terminar.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class HojaConteoMovilIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private \ClaseHojasConteo $hojas;
    private int $tienda;
    private int $usuario;
    private int $otro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseArticulosStocks.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
        $this->otro = $this->usuario + 1000;
        // Sin configuración guardada del local, dentro de la transacción del caso
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'");
        $this->hojas = new \ClaseHojasConteo();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    /** Un producto con su stock en la tienda. */
    private function producto(string $nombre, float $stock, int $familia = 0): int
    {
        $id = $this->siembra->articulo($nombre, $familia > 0 ? ['familia' => $familia] : []);
        $this->siembra->existenciaRegistrada($id, $stock);

        return $id;
    }

    /** Una hoja en creación con esos productos; devuelve su número y el de cada línea por producto. */
    private function hoja(array $productos): array
    {
        $respuesta = $this->hojas->crear($this->tienda, $this->usuario, $productos);
        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $lineas = [];
        foreach ($this->hojas->productos((int) $respuesta['id']) as $linea) {
            $lineas[(int) $linea['idArticulo']] = (int) $linea['id'];
        }

        return [(int) $respuesta['id'], $lineas];
    }

    private function linea(int $idLinea): array
    {
        return $this->db->query("SELECT * FROM stocksRegularizacion WHERE id = {$idLinea}")->fetch_assoc();
    }

    private function hojaFila(int $idHoja): array
    {
        return $this->db->query("SELECT * FROM stocksRegularizaciont WHERE id = {$idHoja}")->fetch_assoc();
    }

    private function stock(int $idArticulo): float
    {
        return (float) $this->db->query("SELECT stockOn FROM articulosStocks WHERE idArticulo = {$idArticulo} AND idTienda = {$this->tienda}")->fetch_row()[0];
    }

    /** @comportamiento Guardar una tarjeta guarda lo contado, el stock que lee el servidor y la hora de ese conteo. */
    public function test_guardarUnaTarjetaGuardaCantidadStockYHora(): void
    {
        $a = $this->producto('Tomate', 10.0);
        [$hoja, $lineas] = $this->hoja([$a]);

        $respuesta = $this->hojas->guardarConteo($hoja, $lineas[$a], '8', $this->usuario, $this->tienda, false);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $fila = $this->linea($lineas[$a]);
        self::assertEquals(8.0, (float) $fila['stockFinal']);
        self::assertEquals(10.0, (float) $fila['stockActual']);
        self::assertNotNull($fila['fechaConteo']);
    }

    /**
     * TQB/CC-2026-046.
     *
     * @comportamiento Guardar una tarjeta deja la hora en que se abrió (`cuentaDesde`), para saber el rato en que se contó;
     *   lo contado sigue libre: otra persona lo puede quitar de su lista o cambiar en pantalla.
     */
    public function test_guardarUnaTarjetaDejaLaHoraEnQueSeAbrio(): void
    {
        $a = $this->producto('Tomate', 10.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        $this->hojas->siguienteParaContar($hoja, $this->usuario);
        $abierta = $this->linea($lineas[$a])['cuentaDesde'];

        $this->hojas->guardarConteo($hoja, $lineas[$a], '8', $this->usuario, $this->tienda, false);

        self::assertNotNull($abierta, 'La tarjeta se reservó');
        self::assertSame($abierta, $this->linea($lineas[$a])['cuentaDesde']);
        $otro = $this->usuario + 1000;
        $guardado = $this->hojas->guardar($hoja, '', [$lineas[$a] => '6'], $otro);
        self::assertTrue($guardado['ok'] ?? false, json_encode($guardado));
        self::assertEquals(6.0, (float) $this->linea($lineas[$a])['stockFinal'], 'Lo contado no queda reservado');
    }

    /**
     * TQB/CC-2026-046.
     *
     * @comportamiento Cambiar en pantalla lo contado con tarjeta lo deja como conteo de pantalla (sin `fechaConteo`); guardar
     *   la pantalla con el mismo valor no lo toca.
     */
    public function test_cambiarEnPantallaLoContadoConTarjetaDejaDeSerDeTarjeta(): void
    {
        $a = $this->producto('Tomate', 10.0);
        $b = $this->producto('Pepino', 4.0);
        [$hoja, $lineas] = $this->hoja([$a, $b]);
        $this->hojas->guardarConteo($hoja, $lineas[$a], '8', $this->usuario, $this->tienda, false);
        $this->hojas->guardarConteo($hoja, $lineas[$b], '3', $this->usuario, $this->tienda, false);

        $guardado = $this->hojas->guardar($hoja, '', [$lineas[$a] => '7', $lineas[$b] => '3'], $this->usuario);

        self::assertTrue($guardado['ok'] ?? false, json_encode($guardado));
        self::assertNull($this->linea($lineas[$a])['fechaConteo'], 'Cambiado en pantalla');
        self::assertNotNull($this->linea($lineas[$b])['fechaConteo'], 'Mismo valor: sigue siendo de tarjeta');
    }

    /**
     * TQB/CC-2026-049.
     *
     * @comportamiento El primer guardado con tarjetas, que empieza el conteo, deja en la incidencia de la hoja «Conteo
     *   empezado con tarjetas.», firmado por quien cuenta y sin cambiar su estado; los siguientes no dejan nada.
     */
    public function test_elPrimerGuardadoConTarjetasLoAnotaEnLaIncidenciaDeLaHoja(): void
    {
        $a = $this->producto('Tomate', 10.0);
        $b = $this->producto('Pepino', 4.0);
        [$hoja, $lineas] = $this->hoja([$a, $b]);
        $incidencia = (int) $this->hojaFila($hoja)['idIncidencia'];
        $estadoAntes = $this->db->query("SELECT estado FROM modulo_incidenciat WHERE id = {$incidencia}")->fetch_row()[0];

        $this->hojas->guardarConteo($hoja, $lineas[$a], '8', $this->usuario, $this->tienda, false);
        $this->hojas->guardarConteo($hoja, $lineas[$b], '3', $this->usuario, $this->tienda, false);

        self::assertGreaterThan(0, $incidencia, 'La hoja nace con su incidencia');
        $pasos = $this->db->query("SELECT id_usuario FROM modulo_incidencia WHERE num_incidencia = {$incidencia} AND mensaje = 'Conteo empezado con tarjetas.'")->fetch_all();
        self::assertSame([[(string) $this->usuario]], $pasos);
        self::assertSame($estadoAntes, $this->db->query("SELECT estado FROM modulo_incidenciat WHERE id = {$incidencia}")->fetch_row()[0]);
    }

    /** @comportamiento El stock es el del momento de guardar, no el de abrir la tarjeta: las ventas de en medio no cuentan. */
    public function test_elStockEsElDelMomentoDeGuardarNoElDeAbrir(): void
    {
        $a = $this->producto('Lechuga', 10.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        $this->hojas->siguienteParaContar($hoja, $this->usuario);
        $this->db->query("UPDATE articulosStocks SET stockOn = 7 WHERE idArticulo = {$a} AND idTienda = {$this->tienda}");

        $this->hojas->guardarConteo($hoja, $lineas[$a], '7', $this->usuario, $this->tienda, false);

        $fila = $this->linea($lineas[$a]);
        self::assertEquals(7.0, (float) $fila['stockActual']);
    }

    /** @comportamiento El primer conteo pasa la hoja a «En conteo» con su fecha de inicio. */
    public function test_elPrimerConteoPasaLaHojaAEnConteo(): void
    {
        $a = $this->producto('Pimiento', 4.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        self::assertSame('En creación', $this->hojaFila($hoja)['estado']);

        $this->hojas->guardarConteo($hoja, $lineas[$a], '4', $this->usuario, $this->tienda, false);

        $fila = $this->hojaFila($hoja);
        self::assertSame('En conteo', $fila['estado']);
        self::assertNotNull($fila['fechaInicio']);
        self::assertNotNull($fila['fechaFinal']);
    }

    /** @comportamiento Sin una cantidad anotada —vacía, texto o negativa— no se guarda nada. */
    public function test_sinCantidadNoSeGuardaNada(): void
    {
        $a = $this->producto('Cebolla', 3.0);
        [$hoja, $lineas] = $this->hoja([$a]);

        foreach (['', '  ', 'mucho', '-1'] as $valor) {
            $respuesta = $this->hojas->guardarConteo($hoja, $lineas[$a], $valor, $this->usuario, $this->tienda, false);
            self::assertFalse($respuesta['ok'] ?? true, 'Se guardó «' . $valor . '»');
        }
        $fila = $this->linea($lineas[$a]);
        self::assertNull($fila['stockFinal']);
        self::assertSame('En creación', $this->hojaFila($hoja)['estado']);
    }

    /** @comportamiento El 0 digitado es un conteo y se guarda. */
    public function test_elCeroDigitadoSeGuarda(): void
    {
        $a = $this->producto('Ajo', 3.0);
        [$hoja, $lineas] = $this->hoja([$a]);

        $respuesta = $this->hojas->guardarConteo($hoja, $lineas[$a], '0', $this->usuario, $this->tienda, false);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertEquals(0.0, (float) $this->linea($lineas[$a])['stockFinal']);
        self::assertNotNull($this->linea($lineas[$a])['stockFinal']);
    }

    /** @comportamiento Siguiente da el primer producto sin contar en el orden de la hoja impresa: por familia, y por nombre dentro de ella. */
    public function test_siguienteDaElPrimeroSinContarEnElOrdenDeLaHoja(): void
    {
        $verdura = $this->siembra->familia('Verdura');
        $fruta = $this->siembra->familia('Fruta');
        $v = $this->producto('Acelga', 1.0, $verdura);
        $f2 = $this->producto('Pera', 1.0, $fruta);
        $f1 = $this->producto('Manzana', 1.0, $fruta);
        [$hoja, $lineas] = $this->hoja([$v, $f2, $f1]);

        $orden = [];
        for ($i = 0; $i < 3; $i++) {
            $siguiente = $this->hojas->siguienteParaContar($hoja, $this->usuario);
            $orden[] = (int) $siguiente['linea']['idArticulo'];
            $this->hojas->guardarConteo($hoja, (int) $siguiente['linea']['id'], '1', $this->usuario, $this->tienda, false);
        }

        self::assertSame([$f1, $f2, $v], $orden);
        self::assertNull($this->hojas->siguienteParaContar($hoja, $this->usuario)['linea']);
    }

    /** @comportamiento Siguiente salta los productos que otra persona está contando. */
    public function test_siguienteSaltaLosReservadosPorOtros(): void
    {
        $a = $this->producto('Naranja', 1.0);
        $b = $this->producto('Uva', 1.0);
        [$hoja, $lineas] = $this->hoja([$a, $b]);
        $primero = $this->hojas->siguienteParaContar($hoja, $this->otro);

        $segundo = $this->hojas->siguienteParaContar($hoja, $this->usuario);

        self::assertNotSame((int) $primero['linea']['id'], (int) $segundo['linea']['id']);
        self::assertSame($this->usuario, (int) $this->linea((int) $segundo['linea']['id'])['idUsuarioCuenta']);
    }

    /** @comportamiento Las reservas caducadas, pasados los minutos de los parámetros, vuelven a estar libres. */
    public function test_lasReservasCaducadasVuelvenAEstarLibres(): void
    {
        $a = $this->producto('Limón', 1.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        $this->hojas->siguienteParaContar($hoja, $this->otro);
        self::assertNull($this->hojas->siguienteParaContar($hoja, $this->usuario)['linea'], 'Reservado: no hay otro');

        $this->db->query("UPDATE stocksRegularizacion SET cuentaDesde = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE id = {$lineas[$a]}");
        $libre = $this->hojas->siguienteParaContar($hoja, $this->usuario);

        self::assertSame($lineas[$a], (int) $libre['linea']['id']);
    }

    /** @comportamiento Saltar libera la reserva y deja el producto sin contar. */
    public function test_saltarLiberaLaReservaYDejaSinContar(): void
    {
        $a = $this->producto('Kiwi', 1.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        $this->hojas->siguienteParaContar($hoja, $this->usuario);

        $respuesta = $this->hojas->saltarConteo($hoja, $lineas[$a], $this->usuario);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $fila = $this->linea($lineas[$a]);
        self::assertNull($fila['idUsuarioCuenta']);
        self::assertNull($fila['stockFinal']);
        self::assertSame('Sin contar', $fila['estado']);
    }

    /** @comportamiento Un producto que otra persona está contando no se guarda. */
    public function test_noSeGuardaUnProductoReservadoPorOtro(): void
    {
        $a = $this->producto('Fresa', 1.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        $this->hojas->siguienteParaContar($hoja, $this->otro);

        $respuesta = $this->hojas->guardarConteo($hoja, $lineas[$a], '2', $this->usuario, $this->tienda, false);

        self::assertFalse($respuesta['ok'] ?? true);
        self::assertNull($this->linea($lineas[$a])['stockFinal']);
    }

    /** @comportamiento Un producto que ya constaba no se pisa: avisa de quién, cuándo y cuánto. */
    public function test_unProductoQueYaConstabaAvisaYNoSePisa(): void
    {
        $a = $this->producto('Melón', 9.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        $this->hojas->guardarConteo($hoja, $lineas[$a], '5', $this->otro, $this->tienda, false);

        $respuesta = $this->hojas->guardarConteo($hoja, $lineas[$a], '6', $this->usuario, $this->tienda, false);

        self::assertFalse($respuesta['ok'] ?? true);
        self::assertEquals(5.0, (float) $respuesta['yaConstaba']['cantidad']);
        self::assertArrayHasKey('cuando', $respuesta['yaConstaba']);
        self::assertArrayHasKey('quien', $respuesta['yaConstaba']);
        self::assertEquals(5.0, (float) $this->linea($lineas[$a])['stockFinal']);
    }

    /** @comportamiento Confirmado, guarda el conteo nuevo y conserva el anterior. */
    public function test_confirmadoGuardaElNuevoYConservaElAnterior(): void
    {
        $a = $this->producto('Sandía', 9.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        $this->hojas->guardarConteo($hoja, $lineas[$a], '5', $this->otro, $this->tienda, false);

        $respuesta = $this->hojas->guardarConteo($hoja, $lineas[$a], '6', $this->usuario, $this->tienda, true);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $fila = $this->linea($lineas[$a]);
        self::assertEquals(6.0, (float) $fila['stockFinal']);
        self::assertStringContainsString('5', (string) $fila['conteoAnterior']);
    }

    /** @comportamiento Repetir la petición de guardar no duplica ni cambia lo guardado. */
    public function test_repetirLaPeticionNoDuplica(): void
    {
        $a = $this->producto('Piña', 9.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        $this->hojas->guardarConteo($hoja, $lineas[$a], '5', $this->usuario, $this->tienda, false);
        $antes = $this->linea($lineas[$a]);

        $repetida = $this->hojas->guardarConteo($hoja, $lineas[$a], '5', $this->usuario, $this->tienda, false);

        self::assertFalse($repetida['ok'] ?? true);
        self::assertArrayHasKey('yaConstaba', $repetida);
        $despues = $this->linea($lineas[$a]);
        self::assertSame($antes['fechaConteo'], $despues['fechaConteo']);
        self::assertSame($antes['conteoAnterior'], $despues['conteoAnterior']);
    }

    /** @comportamiento No se guarda en una hoja terminada ni anulada. */
    public function test_noSeGuardaEnUnaHojaTerminadaOAnulada(): void
    {
        $a = $this->producto('Higo', 2.0);
        [$hoja, $lineas] = $this->hoja([$a]);
        foreach (['Contada', 'Anulada'] as $estado) {
            $this->db->query("UPDATE stocksRegularizaciont SET estado = '{$estado}' WHERE id = {$hoja}");

            $respuesta = $this->hojas->guardarConteo($hoja, $lineas[$a], '2', $this->usuario, $this->tienda, false);

            self::assertFalse($respuesta['ok'] ?? true, $estado);
        }
        self::assertNull($this->linea($lineas[$a])['stockFinal']);
    }

    /** @comportamiento Un producto que no es de la hoja no se guarda. */
    public function test_noSeGuardaUnProductoQueNoEsDeLaHoja(): void
    {
        $a = $this->producto('Dátil', 2.0);
        $b = $this->producto('Nuez', 2.0);
        [$hoja] = $this->hoja([$a]);
        [, $lineasDeOtra] = $this->hoja([$b]);

        $respuesta = $this->hojas->guardarConteo($hoja, $lineasDeOtra[$b], '2', $this->usuario, $this->tienda, false);

        self::assertFalse($respuesta['ok'] ?? true);
        self::assertNull($this->linea($lineasDeOtra[$b])['stockFinal']);
    }

    /** @comportamiento Una hoja mezclada de lista y tarjeta calcula cada línea con su propio stock. */
    public function test_unaHojaMezcladaCalculaCadaLineaConSuStock(): void
    {
        $a = $this->producto('Espinaca', 10.0);
        $b = $this->producto('Rúcula', 6.0);
        [$hoja, $lineas] = $this->hoja([$a, $b]);
        $this->hojas->guardarConteo($hoja, $lineas[$a], '8', $this->usuario, $this->tienda, false);
        $this->db->query("UPDATE articulosStocks SET stockOn = 5 WHERE idArticulo = {$b} AND idTienda = {$this->tienda}");
        $this->db->query("UPDATE stocksRegularizaciont SET fechaInicio = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id = {$hoja}");
        $fin = date('Y-m-d H:i', strtotime((string) $this->db->query('SELECT NOW()')->fetch_row()[0]) - 60);

        $guardada = $this->hojas->guardar($hoja, $fin, [$lineas[$b] => '4'], $this->usuario);
        self::assertTrue($guardada['ok'] ?? false, json_encode($guardada));
        $terminada = $this->hojas->terminar($hoja, $this->usuario);

        self::assertTrue($terminada['ok'] ?? false, json_encode($terminada));
        self::assertEquals(-2.0, (float) $this->linea($lineas[$a])['stockModif']);
        self::assertEquals(-1.0, (float) $this->linea($lineas[$b])['stockModif']);
    }

    /** @comportamiento Al terminar, cada línea lleva la fecha de su conteo y, si no la tiene, la hora de fin de la hoja. */
    public function test_terminarUsaLaFechaDelConteoDeCadaLinea(): void
    {
        $a = $this->producto('Perejil', 3.0);
        $b = $this->producto('Cilantro', 3.0);
        [$hoja, $lineas] = $this->hoja([$a, $b]);
        $this->hojas->guardarConteo($hoja, $lineas[$a], '3', $this->usuario, $this->tienda, false);
        $this->db->query("UPDATE stocksRegularizacion SET fechaConteo = '2026-12-04 10:15:00' WHERE id = {$lineas[$a]}");
        $this->db->query("UPDATE stocksRegularizaciont SET fechaInicio = '2026-12-04 09:00:00' WHERE id = {$hoja}");
        $this->hojas->guardar($hoja, '2026-12-04 11:30', [$lineas[$b] => '2'], $this->usuario);

        $this->hojas->terminar($hoja, $this->usuario);

        self::assertSame('2026-12-04 10:15:00', $this->linea($lineas[$a])['fechaRegularizacion']);
        self::assertSame('2026-12-04 11:30:00', $this->linea($lineas[$b])['fechaRegularizacion']);
    }

    /** @comportamiento Contar en tarjeta no cambia el stock. */
    public function test_contarEnTarjetaNoCambiaElStock(): void
    {
        $a = $this->producto('Albahaca', 10.0);
        [$hoja, $lineas] = $this->hoja([$a]);

        $this->hojas->siguienteParaContar($hoja, $this->usuario);
        $this->hojas->guardarConteo($hoja, $lineas[$a], '1', $this->usuario, $this->tienda, false);

        self::assertEquals(10.0, $this->stock($a));
    }

    /** @comportamiento Un producto que otra persona está contando no se quita de la hoja. */
    public function test_noSeQuitaUnProductoReservadoPorOtro(): void
    {
        $a = $this->producto('Menta', 1.0);
        $b = $this->producto('Romero', 1.0);
        [$hoja, $lineas] = $this->hoja([$a, $b]);
        $this->hojas->siguienteParaContar($hoja, $this->otro);
        $reservada = (int) $this->db->query("SELECT id FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja} AND idUsuarioCuenta IS NOT NULL")->fetch_row()[0];

        $respuesta = $this->hojas->quitar($hoja, $reservada, $this->usuario);

        self::assertFalse($respuesta['ok'] ?? true);
        self::assertSame('Sin contar', $this->linea($reservada)['estado']);
    }

    /** La configuración del local con las imágenes configuradas. */
    private function conImagenes(): void
    {
        $respuesta = $this->hojas->guardarConfiguracionConteo(['imagenes_url' => 'https://web.ejemplo/index.php', 'imagenes_token' => 'token-de-prueba', 'reserva_conteo_minutos' => '10', 'consumo_interno' => '0']);
        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
    }

    private function productoConEan(string $nombre, string $ean): int
    {
        $id = $this->producto($nombre, 1.0);
        $this->db->query("INSERT INTO articulosCodigoBarras (idArticulo, codBarras) VALUES ({$id}, '{$ean}')");

        return $id;
    }

    /** @comportamiento La imagen sale de la búsqueda del EAN en la web, con una web simulada. */
    public function test_laImagenSaleDelEanConLaWebSimulada(): void
    {
        $this->conImagenes();
        $a = $this->productoConEan('Cola', '5449000000996');
        $pedida = [];
        $this->hojas->respuestaWeb = function ($url) use (&$pedida) {
            $pedida[] = $url;

            return json_encode(['products' => [['name' => 'Cola', 'image' => 'https://web.ejemplo/img/cola.jpg']]]);
        };

        $imagen = $this->hojas->imagenDelProducto($a);

        self::assertSame('https://web.ejemplo/img/cola.jpg', $imagen);
        self::assertCount(1, $pedida);
        self::assertStringContainsString('keyword=5449000000996', $pedida[0]);
    }

    /** @comportamiento Sin imagen —varios productos, un error, una respuesta que no es JSON o sin configurar— la imagen va vacía. */
    public function test_sinImagenOConErrorLaImagenVaVacia(): void
    {
        $a = $this->productoConEan('Zumo', '8410000000017');
        $llamadas = 0;
        $this->hojas->respuestaWeb = function ($url) use (&$llamadas) {
            $llamadas++;

            return json_encode(['products' => []]);
        };
        self::assertSame('', $this->hojas->imagenDelProducto($a), 'Sin configurar');
        self::assertSame(0, $llamadas, 'Sin configurar no se consulta');

        $this->conImagenes();
        $respuestas = [
            json_encode(['products' => [['image' => 'https://web.ejemplo/a.jpg'], ['image' => 'https://web.ejemplo/b.jpg']]]),
            'Error: la respuesta no es un JSON válido.',
            json_encode(['products' => []]),
            false,
        ];
        foreach ($respuestas as $n => $respuesta) {
            $this->hojas->respuestaWeb = function ($url) use ($respuesta) {
                return $respuesta;
            };
            self::assertSame('', $this->hojas->imagenDelProducto($a), 'Respuesta ' . $n);
        }
    }

    /** Una web simulada que da una imagen por EAN, salvo para los EAN de `$fallan`, que no responden. */
    private function webPorEan(array $fallan = []): void
    {
        $this->hojas->respuestaWeb = function ($url) use ($fallan) {
            preg_match('/keyword=(\d+)/', $url, $e);
            if (in_array($e[1], $fallan, true)) {
                return false;
            }

            return json_encode(['products' => [['image' => 'https://web.ejemplo/img/' . $e[1] . '.jpg']]]);
        };
    }

    /** @comportamiento La precarga (`TQB/CC-2026-034`) da primero los productos sin contar de la hoja, en el orden de las tarjetas, sin tocar la web. */
    public function test_laPrecargaDaLosProductosSinContarEnElOrdenDeLasTarjetasSinTocarLaWeb(): void
    {
        $this->conImagenes();
        $b = $this->productoConEan('Pera', '8410000000100');
        $a = $this->productoConEan('Manzana', '8410000000101');
        $c = $this->productoConEan('Uva', '8410000000102');
        [$hoja, $lineas] = $this->hoja([$a, $b, $c]);
        $this->hojas->guardarConteo($hoja, $lineas[$c], '1', $this->usuario, $this->tienda, false);
        $llamadas = 0;
        $this->hojas->respuestaWeb = function ($url) use (&$llamadas) {
            $llamadas++;

            return false;
        };

        $respuesta = $this->hojas->imagenesDeLaHoja($hoja);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame([$a, $b], $respuesta['productos'], 'Manzana antes que Pera, y la contada fuera');
        self::assertSame(0, $llamadas);
        self::assertSame($this->hojas->siguienteParaContar($hoja, $this->usuario)['linea']['idArticulo'], (string) $respuesta['productos'][0]);
    }

    /** @comportamiento Una tanda da la imagen de cada producto con su identificador; sin EAN, vacía. */
    public function test_unaTandaDaLaImagenDeCadaProductoConSuIdentificador(): void
    {
        $this->conImagenes();
        $a = $this->productoConEan('Pera', '8410000000110');
        $b = $this->productoConEan('Manzana', '8410000000111');
        $c = $this->producto('Sin código', 1.0);
        [$hoja] = $this->hoja([$a, $b, $c]);
        $this->webPorEan();

        $respuesta = $this->hojas->imagenesDeLaHoja($hoja, [$b, $c, $a]);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame([$b => 'https://web.ejemplo/img/8410000000111.jpg', $c => '', $a => 'https://web.ejemplo/img/8410000000110.jpg'], $respuesta['imagenes']);
    }

    /** @comportamiento Una imagen que falla —sin respuesta o con algo que no es JSON— se da vacía y no impide dar las demás. */
    public function test_unaImagenQueFallaNoImpideDarLasDemas(): void
    {
        $this->conImagenes();
        $a = $this->productoConEan('Pera', '8410000000120');
        $b = $this->productoConEan('Manzana', '8410000000121');
        $c = $this->productoConEan('Uva', '8410000000122');
        [$hoja] = $this->hoja([$a, $b, $c]);
        $this->hojas->respuestaWeb = function ($url) {
            if (str_contains($url, '8410000000120')) {
                return false;
            }
            if (str_contains($url, '8410000000121')) {
                return 'Error: no es JSON';
            }

            return json_encode(['products' => [['image' => 'https://web.ejemplo/uva.jpg']]]);
        };

        $respuesta = $this->hojas->imagenesDeLaHoja($hoja, [$a, $b, $c]);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame([$a => '', $b => '', $c => 'https://web.ejemplo/uva.jpg'], $respuesta['imagenes']);
    }

    /** @comportamiento Una tanda es de 10 productos como máximo y se pide a la web de 4 en 4. */
    public function test_laTandaPideALaWebDeCuatroEnCuatroYEsDeDiezComoMaximo(): void
    {
        $this->conImagenes();
        $productos = [];
        for ($i = 0; $i < 12; $i++) {
            $productos[] = $this->productoConEan('Producto ' . $i, '84100000002' . str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }
        [$hoja] = $this->hoja($productos);
        $grupos = [];
        $this->hojas->respuestaVariasWeb = function (array $urls) use (&$grupos) {
            $grupos[] = count($urls);

            return array_map(fn ($url) => json_encode(['products' => [['image' => 'https://web.ejemplo/x.jpg']]]), $urls);
        };

        $respuesta = $this->hojas->imagenesDeLaHoja($hoja, $productos);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertCount(10, $respuesta['imagenes']);
        self::assertSame([4, 4, 2], $grupos);
    }

    /** @comportamiento Lo que no es un producto de la hoja no se pide a la web ni sale en la respuesta. */
    public function test_laTandaIgnoraLosProductosQueNoSonDeLaHoja(): void
    {
        $this->conImagenes();
        $a = $this->productoConEan('Pera', '8410000000130');
        $ajeno = $this->productoConEan('Ajeno', '8410000000131');
        [$hoja] = $this->hoja([$a]);
        $pedidas = [];
        $this->hojas->respuestaWeb = function ($url) use (&$pedidas) {
            $pedidas[] = $url;

            return json_encode(['products' => [['image' => 'https://web.ejemplo/a.jpg']]]);
        };

        $respuesta = $this->hojas->imagenesDeLaHoja($hoja, [$a, $ajeno]);

        self::assertSame([$a], array_keys($respuesta['imagenes']));
        self::assertCount(1, $pedidas);
    }

    /** @comportamiento Sin dirección o sin token todas van vacías y no se consulta. */
    public function test_laPrecargaSinConfigurarDaVaciasYNoConsulta(): void
    {
        $a = $this->productoConEan('Pera', '8410000000140');
        [$hoja] = $this->hoja([$a]);
        $llamadas = 0;
        $this->hojas->respuestaWeb = function ($url) use (&$llamadas) {
            $llamadas++;

            return false;
        };

        $respuesta = $this->hojas->imagenesDeLaHoja($hoja, [$a]);

        self::assertSame([$a => ''], $respuesta['imagenes']);
        self::assertSame(0, $llamadas);
    }

    /** @comportamiento La precarga solo lee: no reserva ningún producto ni cambia la hoja ni sus líneas. */
    public function test_laPrecargaNoReservaNiCambiaLaHoja(): void
    {
        $this->conImagenes();
        $a = $this->productoConEan('Pera', '8410000000150');
        $b = $this->productoConEan('Manzana', '8410000000151');
        [$hoja] = $this->hoja([$a, $b]);
        $this->webPorEan();
        $antes = [$this->hojaFila($hoja), $this->db->query("SELECT * FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja} ORDER BY id")->fetch_all(MYSQLI_ASSOC)];

        $this->hojas->imagenesDeLaHoja($hoja);
        $this->hojas->imagenesDeLaHoja($hoja, [$a, $b]);

        $despues = [$this->hojaFila($hoja), $this->db->query("SELECT * FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja} ORDER BY id")->fetch_all(MYSQLI_ASSOC)];
        self::assertSame($antes, $despues);
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja} AND idUsuarioCuenta IS NOT NULL")->fetch_row()[0]);
    }

    /** @comportamiento Una hoja que ya no admite contar —anulada o contada— rechaza la precarga. */
    public function test_laPrecargaDeUnaHojaQueYaNoAdmiteContarSeRechaza(): void
    {
        $this->conImagenes();
        $a = $this->productoConEan('Pera', '8410000000160');
        [$hoja] = $this->hoja([$a]);
        $this->hojas->anular($hoja, $this->usuario);

        $respuesta = $this->hojas->imagenesDeLaHoja($hoja);

        self::assertFalse($respuesta['ok'] ?? true, json_encode($respuesta));
        self::assertNotSame('', (string) ($respuesta['motivo'] ?? ''));
    }

    /** @comportamiento Ni el token ni la dirección de la consulta salen en lo que da la precarga. */
    public function test_elTokenNoSaleEnLaPrecarga(): void
    {
        $this->conImagenes();
        $a = $this->productoConEan('Pera', '8410000000170');
        [$hoja] = $this->hoja([$a]);
        $this->webPorEan();

        $texto = json_encode([$this->hojas->imagenesDeLaHoja($hoja), $this->hojas->imagenesDeLaHoja($hoja, [$a])]);

        self::assertStringNotContainsString('token-de-prueba', $texto);
        self::assertStringNotContainsString('results,1-4', $texto);
    }

    /** @comportamiento La lista de la precarga dice si el local tiene imágenes configuradas, sin dar la dirección ni el token (`TQB/CC-2026-036`). */
    public function test_laListaDeLaPrecargaDiceSiElLocalTieneImagenesSinDarLosDatos(): void
    {
        $a = $this->productoConEan('Pera', '8410000000180');
        [$hoja] = $this->hoja([$a]);

        $sin = $this->hojas->imagenesDeLaHoja($hoja);
        $this->conImagenes();
        $con = $this->hojas->imagenesDeLaHoja($hoja);

        self::assertFalse($sin['conImagenes'] ?? null, json_encode($sin));
        self::assertTrue($con['conImagenes'] ?? null, json_encode($con));
        self::assertSame([$a], $con['productos']);
        self::assertStringNotContainsString('token-de-prueba', json_encode($con));
        self::assertStringNotContainsString('web.ejemplo', json_encode($con));
    }

    /** @comportamiento El token de la web no sale en la imagen ni en el resultado. */
    public function test_elTokenNoSaleEnLaImagen(): void
    {
        $this->conImagenes();
        $a = $this->productoConEan('Agua', '8410000000024');
        $this->hojas->respuestaWeb = function ($url) {
            return json_encode(['products' => [['image' => 'https://web.ejemplo/agua.jpg']]]);
        };

        $imagen = $this->hojas->imagenDelProducto($a);
        $siguiente = $this->hojas->siguienteParaContar($this->hoja([$a])[0], $this->usuario);

        self::assertStringNotContainsString('token-de-prueba', $imagen);
        self::assertStringNotContainsString('token-de-prueba', json_encode($siguiente));
    }
}
