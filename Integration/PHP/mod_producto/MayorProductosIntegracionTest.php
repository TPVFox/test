<?php

/**
 * El mayor de un producto de `mod_productos` (`DetalleMayor.php`): sus movimientos entre dos fechas
 * —compras, ventas por ticket y albaranes de venta—, con la existencia que deja cada uno, los
 * subtotales de cada mes y el enlace a su documento.
 *
 * Cada pantalla se pinta en un PHP aparte, desde la carpeta de `mod_productos`, con la sesión del
 * usuario de pruebas y su tienda —o sin sesión, si el caso lo pide— y una transacción que se deshace
 * al terminar. El caso siembra un producto (`:p1`, `:p2`…), un proveedor y un cliente, y los
 * documentos de cada movimiento.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class MayorProductosIntegracionTest extends CasoIntegracion
{
    private const SCRIPT = '<script>x=1</script>';

    private int $idUsuario;

    private int $idTienda;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->idTienda = $siembra->tiendaPorDefecto();
    }

    /**
     * @comportamiento El mayor enseña cada movimiento del producto entre las dos fechas, en orden, con su
     *   entrada o su salida y la existencia que deja desde la inicial indicada.
     */
    public function test_elMayorEnsenaCadaMovimientoConLaExistenciaQueDeja(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31', 'stock' => '5'], [
            ...$this->producto('Kiwi'), ...$this->terceros(),
            ...$this->compra('2026-10-01 10:00:00', 10), ...$this->ticket('2026-10-02 10:00:00', 3), ...$this->albaranDeVenta('2026-10-03 10:00:00', 2),
        ]);

        self::assertStringContainsString('<h2 class="text-center">Kiwi</h2>', $pantalla['html']);
        self::assertSame(['15', '12', '10'], $this->existencias($pantalla['html']));
        self::assertSame('', $pantalla['errores']);
    }

    /** @comportamiento Un movimiento fuera de las dos fechas no sale en el mayor. */
    public function test_unMovimientoFueraDeLasFechasNoSale(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-09-30 10:00:00', 10), ...$this->ticket('2026-10-02 10:00:00', 3),
        ]);

        self::assertSame(['-3'], $this->existencias($pantalla['html']));
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:31
     *
     * @group defecto
     * @group medio
     *
     * @que-ocurre-hoy Con la fecha inicial y sin la final, el mayor sale sin ningún movimiento: toma la
     *   final vacía en lugar de la de hoy.
     * @que-deberia-ocurrir Que sin fecha final tome la de hoy, como dice la pantalla.
     * @por-que-ocurre La comprobación de la fecha final mira si falta la inicial.
     * @como-deberia-funcionar Comprobar la fecha final.
     */
    public function test_sinFechaFinalTomaLaDeHoy(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => ''], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10),
        ]);

        self::assertSame(['10'], $this->existencias($pantalla['html']));
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:246
     *
     * @group defecto
     * @group alto
     *
     * @que-ocurre-hoy El enlace de una compra del mayor abre el albarán de compra cuyo identificador es el
     *   número del albarán, que puede ser otro.
     * @que-deberia-ocurrir Que abra el albarán de la compra.
     * @por-que-ocurre El cálculo del mayor da como identificador de la compra su número de albarán.
     * @como-deberia-funcionar Enlazar por el identificador del albarán.
     */
    public function test_cadaCompraEnlazaConSuAlbaran(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10, 777777),
        ]);

        self::assertStringContainsString('mod_compras/albaran.php?id=' . $pantalla['ids'][':albpro'] . '&accion=ver', $pantalla['html']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:258
     *
     * @group defecto
     * @group alto
     *
     * @que-ocurre-hoy El enlace de un albarán de venta del mayor abre el albarán cuyo identificador es su
     *   número, que puede ser otro.
     * @que-deberia-ocurrir Que abra el albarán de la venta.
     * @por-que-ocurre El cálculo del mayor da como identificador del albarán de venta su número.
     * @como-deberia-funcionar Enlazar por el identificador del albarán.
     */
    public function test_cadaAlbaranDeVentaEnlazaConSuAlbaran(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->albaranDeVenta('2026-10-03 10:00:00', 2, 777777),
        ]);

        self::assertStringContainsString('mod_venta/albaran.php?id=' . $pantalla['ids'][':albcli'] . '&estado=ver', $pantalla['html']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:283
     *
     * @group defecto
     * @group alto
     *
     * @que-ocurre-hoy El mayor escribe tal cual el nombre del cliente o del proveedor de cada movimiento: un
     *   nombre con una etiqueta de script la ejecuta al abrir el mayor.
     * @que-deberia-ocurrir Que lo escriba como texto.
     * @por-que-ocurre La fila pinta el nombre sin escaparlo.
     * @como-deberia-funcionar Escapar el nombre al pintarlo.
     */
    public function test_losNombresSeEscribenComoTexto(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(self::SCRIPT), ...$this->ticket('2026-10-02 10:00:00', 3),
        ]);

        self::assertStringNotContainsString(self::SCRIPT, $pantalla['html']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:215
     *
     * @group defecto
     * @group medio
     *
     * @que-ocurre-hoy Con movimientos en el mismo mes de dos años seguidos y ninguno entre medias, el mayor
     *   los suma en un solo subtotal.
     * @que-deberia-ocurrir Que cada mes de cada año tenga su subtotal.
     * @por-que-ocurre El cambio de mes se mira por el número del mes, sin el año.
     * @como-deberia-funcionar Comparar el año y el mes.
     */
    public function test_elMismoMesDeDosAnosTieneSuSubtotal(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2025-01-01', 'fecha_final' => '2026-12-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2025-01-10 10:00:00', 10), ...$this->ticket('2026-01-10 10:00:00', 3),
        ]);

        self::assertSame(2, substr_count($pantalla['html'], '<b>Subtotal</b>'));
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:225
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:309
     *
     * @group defecto
     * @group alto
     *
     * @que-ocurre-hoy Con movimientos en el mismo mes de dos años y otros entre medias, el total del mayor y
     *   sus tablas por mes pierden los del primer año.
     * @que-deberia-ocurrir Que el total sume todos los movimientos, y las tablas den cada mes de cada año.
     * @por-que-ocurre Las cuentas de cada mes se guardan por el número del mes, y el del segundo año
     *   reemplaza al del primero.
     * @como-deberia-funcionar Guardarlas por el año y el mes.
     */
    public function test_elTotalCuentaElMismoMesDeCadaAno(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2025-01-01', 'fecha_final' => '2026-12-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2025-01-10 10:00:00', 10),
            ...$this->ticket('2025-02-10 10:00:00', 3), ...$this->ticket('2026-01-10 10:00:00', 2),
        ]);

        preg_match('#<b>Total</b></td>\s*<td><b>([^<]*)</b></td>\s*<td><b>([^<]*)</b></td>#', $pantalla['html'], $total);
        self::assertSame(['10', '5'], array_slice($total, 1));
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:17
     * @codigo-afectado modulos/mod_producto/clases/ClaseArticulos.php:214
     *
     * @group defecto
     * @group medio
     *
     * @que-ocurre-hoy Un número de producto con una condición añadida en la dirección enseña en el mayor
     *   los movimientos de todos los productos.
     * @que-deberia-ocurrir Que enseñe solo los del producto indicado.
     * @por-que-ocurre La pantalla toma el número como llega, y el cálculo del mayor lo pega a su consulta.
     * @como-deberia-funcionar Convertir el número del producto a entero al recibirlo.
     */
    public function test_unNumeroDeProductoConUnaCondicionNoEnsenaOtrosProductos(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1 OR 1=1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10),
            ...$this->producto('Pera'), ...$this->compra('2026-10-02 10:00:00', 4),
        ]);

        self::assertCount(1, $this->existencias($pantalla['html']));
    }

    /** @comportamiento Sin fechas, el mayor enseña todos los movimientos del producto hasta hoy. */
    public function test_sinFechasEnsenaTodosLosMovimientos(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2020-01-10 10:00:00', 10), ...$this->ticket('2026-01-10 10:00:00', 3),
        ]);

        self::assertSame(['10', '7'], $this->existencias($pantalla['html']));
    }

    /** @comportamiento El enlace de un ticket del mayor abre ese ticket. */
    public function test_cadaTicketEnlazaConSuTicket(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->ticket('2026-10-02 10:00:00', 3),
        ]);

        self::assertStringContainsString('mod_tpv/ticketCobrado.php?id=' . $pantalla['ids'][':ticket'] . '"', $pantalla['html']);
    }

    /** @comportamiento Un producto al peso enseña sus entradas y salidas con tres decimales. */
    public function test_unProductoAlPesoEnsenaTresDecimales(): void
    {
        $alPeso = array_map(static fn ($sql) => str_replace("'unidad'", "'peso'", $sql), $this->producto('Kiwi'));
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$alPeso, ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 1.5),
        ]);

        self::assertStringContainsString('<td>1.500</td>', $pantalla['html']);
    }

    /**
     * @comportamiento La fila que deja la existencia sin unidades se destaca, la de un cliente especial en
     *   otro color, y el domingo se marca.
     */
    public function test_cadaFilaSeDestacaPorSuExistenciaSuClienteYSuDia(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10), ...$this->albaranDeVenta('2026-10-02 10:00:00', 12),
            "INSERT INTO clientes (Nombre, estado) VALUES ('Cliente especial', 'Especial')", ...$this->ticket('2026-10-04 10:00:00', 1),
        ]);

        self::assertSame(1, preg_match_all('#<tr><td class="text-center"><b></b></td><td>2026-10-01#', $pantalla['html']));
        self::assertSame(1, preg_match_all('#<tr class="bg-warning"><td class="text-center"><b></b></td><td>2026-10-02#', $pantalla['html']));
        self::assertSame(1, preg_match_all('#<tr class="bg-danger"><td class="text-center"><b>X</b></td><td>2026-10-04#', $pantalla['html']));
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_producto/clases/ClaseProductos.php:158
     * @codigo-afectado modulos/mod_producto/clases/ClaseProductos.php:363
     *
     * @group defecto
     * @group medio
     *
     * @que-ocurre-hoy El mayor de un producto que no existe lo avisa, pero deja un aviso de PHP.
     * @que-deberia-ocurrir Que lo avise sin avisos de PHP.
     * @por-que-ocurre La lectura del producto comprueba el estado sobre la respuesta vacía.
     * @como-deberia-funcionar Comprobar el estado solo de un producto leído.
     */
    public function test_unProductoQueNoExisteLoDice(): void
    {
        $pantalla = $this->pintar(['idArticulo' => '999999', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31']);

        self::assertStringContainsString('No se encontró un producto con ese id', $pantalla['html']);
        self::assertSame('', $pantalla['errores']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:16
     * @codigo-afectado modulos/mod_producto/clases/ClaseArticulos.php:214
     *
     * @group defecto
     * @group bajo
     *
     * @que-ocurre-hoy Sin el número del producto en la dirección, la página termina con un error de la base.
     * @que-deberia-ocurrir Que avise de que no se encontró el producto, como con un número que no existe.
     * @por-que-ocurre Sin el número no se fijan ni el producto ni las fechas, y la lectura y el cálculo se
     *   hacen igual.
     * @como-deberia-funcionar Avisar y no pedir los movimientos si no llega el número.
     */
    public function test_sinNumeroDeProductoLoDice(): void
    {
        $pantalla = $this->pintar([]);

        self::assertStringContainsString('No se encontró un producto con ese id', $pantalla['html']);
        self::assertSame('', $pantalla['errores']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:40
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:249
     *
     * @group defecto
     * @group bajo
     *
     * @que-ocurre-hoy Una existencia inicial con letras termina la página en el primer movimiento.
     * @que-deberia-ocurrir Que avise de que la existencia no vale y pinte la página entera.
     * @por-que-ocurre La existencia se toma tal como llega y se le suma la entrada del primer movimiento.
     * @como-deberia-funcionar Tomar la existencia como número y avisar de la que no lo es.
     */
    public function test_unaExistenciaConLetrasNoTerminaLaPagina(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31', 'stock' => 'abc'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10),
        ]);

        self::assertStringContainsString('</html>', $pantalla['html']);
        self::assertSame('', $pantalla['errores']);
    }

    /** @comportamiento Sin sesión, la cabecera pide el acceso y no se pintan los movimientos. */
    public function test_sinSesionPideElAccesoSinPintarLosMovimientos(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10),
        ], false);

        self::assertSame([], $this->existencias($pantalla['html']));
        self::assertSame('', $pantalla['errores']);
    }

    /** @comportamiento Cada mes tiene su subtotal, y el total suma los de todos. */
    public function test_cadaMesTieneSuSubtotalYElTotalLosSuma(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-11-30'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10), ...$this->ticket('2026-11-02 10:00:00', 3),
        ]);

        self::assertSame(2, substr_count($pantalla['html'], '<b>Subtotal</b>'));
        self::assertSame(['10', '3'], array_slice($this->total($pantalla['html']), 0, 2));
    }

    /** @comportamiento Las ventas a un cliente especial se cuentan también aparte. */
    public function test_lasVentasAUnClienteEspecialSeCuentanAparte(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->ticket('2026-10-02 10:00:00', 3),
            "INSERT INTO clientes (Nombre, estado) VALUES ('Cliente especial', 'Especial')", ...$this->ticket('2026-10-03 10:00:00', 2),
        ]);

        self::assertSame('5', $this->total($pantalla['html'])[1]);
        self::assertSame(1, preg_match('#<b>Especiales</b></td>\s*<td><b>0</b></td>\s*<td><b>2</b></td>#', $pantalla['html']));
    }

    /** @comportamiento Sin movimientos entre las dos fechas, el total sale a cero. */
    public function test_sinMovimientosElTotalSaleACero(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [...$this->producto('Kiwi')]);

        self::assertSame(['0', '0', '0.00', '0.00'], $this->total($pantalla['html']));
        self::assertSame('', $pantalla['errores']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:226
     * @codigo-afectado modulos/mod_productos/DetalleMayor.php:298
     *
     * @group defecto
     * @group medio
     *
     * @que-ocurre-hoy Los importes de cada mes y del total de un producto por unidades salen en euros
     *   enteros: las compras de 3,63 € salen 4,00 € y las ventas de 2,42 €, 2,00 €.
     * @que-deberia-ocurrir Que salgan con sus céntimos.
     * @por-que-ocurre Las cuentas de cada mes redondean los importes con los decimales de las unidades del
     *   producto, que por unidades son cero.
     * @como-deberia-funcionar Redondear los importes a dos decimales.
     */
    public function test_losImportesDelTotalLlevanSusCentimos(): void
    {
        $pantalla = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 3), ...$this->ticket('2026-10-02 10:00:00', 1),
        ]);

        self::assertSame(['3.63', '2.42'], array_slice($this->total($pantalla['html']), 2, 2));
    }

    /**
     * @comportamiento El mayor de `mod_productos` enseña los conteos como el de `mod_producto`: en su sitio, con lo
     *   contado, el stock de la hoja, la diferencia y la existencia del mayor, sin cambiar sus cuentas, y con la
     *   casilla que los oculta.
     */
    public function test_losConteosSalenComoEnElMayorDeMod_producto(): void
    {
        $movimientos = [...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10), ...$this->ticket('2026-10-05 10:00:00', 3)];
        $conteo = [
            "INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, fechaInicio, fechaFinal, estado) VALUES ('2026-10-03 12:00:00', :tienda, :usuario, 'A mano', '2026-10-03 12:00:00', '2026-10-03 12:00:00', 'Contada')",
            'SET @hoja = LAST_INSERT_ID()',
            "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, estado) VALUES (@hoja, :pN, :tienda, 9, 7, 'Contado')",
        ];
        $sin = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], $movimientos);
        $con = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], [...$movimientos, ...$conteo]);
        $oculta = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31', 'verConteos' => '0'], [...$movimientos, ...$conteo]);

        preg_match_all('#<tr class="filaConteo[^"]*"[^>]*>.*?</tr>#s', $con['html'], $m);
        self::assertCount(1, $m[0], $con['errores']);
        self::assertStringContainsString('<td>7</td>', $m[0][0]);
        self::assertStringContainsString('<td title="Respecto al stock del programa al contar: 9">Faltan 2</td>', $m[0][0]);
        self::assertSame($this->total($sin['html']), $this->total($con['html']));
        self::assertSame(1, preg_match('#<input type="checkbox" id="verConteos"[^>]*\bchecked\b#', $con['html']));
        self::assertSame(0, preg_match('#<input type="checkbox" id="verConteos"[^>]*\bchecked\b#', $oculta['html']));
    }

    /**
     * @comportamiento El mayor de `mod_productos` enseña el aplicado abierto como el de `mod_producto`: un movimiento
     *   en su fecha, con su salida, que mueve la existencia y las unidades del total; «Ver conteos» no lo oculta
     *   (`TQB/CC-2026-014`).
     */
    public function test_elAplicadoSaleComoEnElMayorDeMod_producto(): void
    {
        $preparacion = [
            ...$this->producto('Kiwi'), ...$this->terceros(), ...$this->compra('2026-10-01 10:00:00', 10), ...$this->ticket('2026-10-05 10:00:00', 3),
            "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, anulado, idUsuario, origen, estado) VALUES (:pN, :tienda, '2026-10-03 11:00:00', 0, -2, 0, 0, :usuario, 'Directo', 'Activo')",
        ];
        $con = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31'], $preparacion);
        $oculta = $this->pintar(['idArticulo' => ':p1', 'fecha_inicial' => '2026-10-01', 'fecha_final' => '2026-10-31', 'verConteos' => '0'], $preparacion);

        preg_match_all('#<tr[^>]*>(?:(?!</tr>).)*<td>Aplicado</td>.*?</tr>#s', $con['html'], $m);
        self::assertCount(1, $m[0], $con['errores']);
        self::assertStringContainsString('<td></td><td>2</td><td>8</td>', $m[0][0]);
        self::assertStringContainsString('<td>Aplicado</td><td>Directo</td><td>Abierto</td>', $m[0][0]);
        self::assertSame(['10', '8', '5'], $this->existencias($con['html']));
        self::assertSame(['10', '5'], array_slice($this->total($con['html']), 0, 2));
        self::assertStringContainsString('<td>Aplicado</td>', $oculta['html']);
        self::assertSame(0, preg_match('#<tr[^>]*display:none[^>]*>(?:(?!</tr>).)*<td>Aplicado</td>#s', $oculta['html']));
    }

    /** @return list<string> La existencia de cada fila de movimiento, en orden. */
    private function existencias(string $html): array
    {
        preg_match_all('#<td>\d{4}-\d\d-\d\d[^<]*</td>(?:<td>[^<]*</td>){2}<td>(-?[\d.]+)</td>#', $html, $m);

        return $m[1];
    }

    /** @return list<string> Las entradas, las salidas, las compras y las ventas de la fila del total. */
    private function total(string $html): array
    {
        preg_match('#<b>Total</b></td>\s*<td><b>([^<]*)</b></td>\s*<td><b>([^<]*)</b></td>\s*<td></td>\s*<td><b>([^<]*)</b></td>\s*<td><b>([^<]*)</b></td>#', $html, $m);

        return array_slice($m, 1);
    }

    /** @return list<string> */
    private function producto(string $nombre): array
    {
        return [
            "INSERT INTO articulos (articulo_name, estado, fecha_creado, ultimoCoste, iva, beneficio, tipo) VALUES ('{$nombre}', 'Activo', '2026-01-01', 1, 21, 10, 'unidad')",
            'INSERT INTO articulosPrecios (idArticulo, pvpCiva, pvpSiva, idTienda) VALUES (:pN, 2.42, 2, :tienda)',
        ];
    }

    /** @return list<string> El proveedor y el cliente de los movimientos. */
    private function terceros(string $nombre = 'Frutas del Norte'): array
    {
        return [
            "INSERT INTO proveedores (nombrecomercial, razonsocial, nif, direccion, fecha_creado, estado) VALUES ('{$nombre}', '{$nombre}', 'B00000000', 'Calle Mayor 1', '2026-01-01', 'activo')",
            "INSERT INTO clientes (Nombre, estado) VALUES ('{$nombre}', 'Activo')",
        ];
    }

    /** @return list<string> */
    private function compra(string $fecha, float $unidades, int $numero = 1): array
    {
        return [
            "INSERT INTO albprot (Numalbpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva) VALUES ({$numero}, '{$fecha}', :tienda, :usuario, :proveedor, 'Guardado', 0)",
            "INSERT INTO albprolinea (idalbpro, Numalbpro, idArticulo, ref_prov, nunidades, costeSiva) VALUES (:albpro, {$numero}, :pN, '', {$unidades}, 1)",
        ];
    }

    /** @return list<string> */
    private function ticket(string $fecha, float $unidades): array
    {
        return [
            "INSERT INTO ticketst (Numticket, Numtempticket, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES (1, 1, '{$fecha}', :tienda, :usuario, :cliente, 'Cobrado', 'contado', 0, 0)",
            "INSERT INTO ticketslinea (idticketst, Numticket, idArticulo, cref, ccodbar, cdetalle, ncant, nunidades, precioCiva, iva, nfila, estadoLinea) VALUES (:ticket, 1, :pN, '', '', '', {$unidades}, {$unidades}, 2.42, 21, 1, 'Activo')",
        ];
    }

    /** @return list<string> */
    private function albaranDeVenta(string $fecha, float $unidades, int $numero = 1): array
    {
        return [
            "INSERT INTO albclit (Numalbcli, Fecha, idTienda, idUsuario, idCliente, estado) VALUES ({$numero}, '{$fecha}', :tienda, :usuario, :cliente, 'Guardado')",
            "INSERT INTO albclilinea (idalbcli, Numalbcli, idArticulo, nunidades, precioCiva) VALUES (:albcli, {$numero}, :pN, {$unidades}, 2.42)",
        ];
    }

    /**
     * Pinta el mayor de `mod_productos` en un PHP aparte, con la preparación sembrada en una transacción
     * que se deshace al terminar.
     *
     * @param array<string, string> $consulta
     * @param list<string> $preparacion
     * @return array{html: string, errores: string, ids: array<string, string>}
     */
    private function pintar(array $consulta, array $preparacion = [], bool $conSesion = true): array
    {
        $sesion = $conSesion ? [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => $this->idTienda, 'razonsocial' => 'Tienda de pruebas'],
        ] : [];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_productos/DetalleMayor.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_productos', true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ' $sembrados = [":usuario" => "' . $this->idUsuario . '", ":tienda" => "' . $this->idTienda . '"]; $cuentas = 0;'
            . ' $claves = ["proveedores" => ":proveedor", "clientes" => ":cliente", "albprot" => ":albpro", "ticketst" => ":ticket", "albclit" => ":albcli"];'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(strtr($sql, $sembrados));'
            . ' if (preg_match("/^INSERT INTO (\\\\w+) /", $sql, $t)) { $id = (string) $BDTpv->insert_id;'
            . ' if (isset($claves[$t[1]])) { $sembrados[$claves[$t[1]]] = $id; } elseif ($t[1] === "articulos") { $cuentas++; $sembrados[":p" . $cuentas] = $sembrados[":pN"] = $id; } } }'
            . ' $_GET = array_map(fn ($valor) => strtr((string) $valor, $sembrados), ' . var_export($consulta, true) . ');'
            . ($conSesion ? ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);' : '')
            . ' register_shutdown_function(function () use (&$sembrados) { echo "\n@@DATOS@@" . json_encode(["ids" => $sembrados]); });'
            . ' include "DetalleMayor.php";';

        $errores = (string) tempnam(sys_get_temp_dir(), 'mayor');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        [$html, $datos] = array_pad(explode('@@DATOS@@', implode("\n", $salida), 2), 2, 'null');
        $datos = json_decode($datos, true) ?? [];
        $pintada = ['html' => trim($html), 'errores' => (string) file_get_contents($errores), 'ids' => $datos['ids'] ?? []];
        unlink($errores);

        return $pintada;
    }
}
