<?php

/**
 * Las columnas y las filas del CSV de POSStock (`modulos/mod_informes/tareas/helpers/exportarPosstock.php`):
 * las seis columnas de siempre, con el detalle como resumen, y detrás una columna fija por cada dato, vacía
 * cuando la incidencia no lo tiene. Se prueba con incidencias de ejemplo de cada tipo, como las devuelve el
 * motor, sin la base.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModInformes;

use PHPUnit\Framework\TestCase;

final class ExportarPosstockTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once RUTA_TPVFOX . '/modulos/mod_informes/tareas/helpers/exportarPosstock.php';
    }

    /** La fila de una incidencia, como `nombre de columna => valor`. */
    private function fila(array $incidencia): array
    {
        return array_combine(columnasCsvPosstock(), filaCsvPosstock($incidencia));
    }

    private function puntoDePedido(array $cambios = []): array
    {
        return $cambios + ['idArticulo' => 9741, 'nombre' => 'Pan de molde', 'tipo' => 'Punto de Pedido', 'severidad' => 'CRITICA',
            'stock_actual' => 0.0, 'rop' => 4.26, 'stock_seguridad' => 1.5, 'dias_autonomia' => 0.0, 'lead_time_dias' => 12,
            'modelo_usado' => 'Poisson', 'posible_causa' => 'Agotamiento estimado antes del próximo pedido'];
    }

    /**
     * @codigo-afectado modulos/mod_informes/tareas/exportarPOSStockCSV.php:54-61
     *
     * @group defecto
     * @group exportacion
     * @group medio
     *
     * @que-ocurre-hoy El CSV tiene seis columnas y todos los datos de cada incidencia van juntos en «Detalle».
     * @que-deberia-ocurrir Que detrás de las seis de siempre vaya una columna fija por cada dato.
     * @por-que-ocurre El detalle se arma como una frase.
     * @como-deberia-funcionar Una lista fija de columnas, cada una con el campo del motor del que sale.
     */
    public function test_laCabeceraLlevaLasSeisDeSiempreYDetrasLasFijas(): void
    {
        self::assertSame([
            'Articulo', 'Nombre', 'Tipo incidencia', 'Severidad', 'Detalle', 'Posible causa',
            'Stock', 'Mín. en el periodo', 'Stock previo', 'Entrada', 'Fecha de entrada', 'Última venta', 'Semanas en almacén',
            'Rotura desde', 'Rotura hasta', 'Días de rotura', 'Última salida', 'Semanas desde la última salida',
            'ROP', 'Stock de seguridad', 'Días de autonomía', 'Plazo de entrega (días)', 'A pedir', 'Modelo',
            'Desfase estimado', 'Confianza', 'Recepciones', 'Merma total (kg)', '% de merma', 'Merma declarada (kg)',
            'Fecha del último pedido', 'Unidades en el último pedido',
        ], columnasCsvPosstock());
    }

    /**
     * @codigo-afectado modulos/mod_informes/tareas/exportarPOSStockCSV.php:99-110
     *
     * @group defecto
     * @group exportacion
     * @group medio
     *
     * @que-ocurre-hoy El stock, el ROP, lo que hay que pedir y los demás datos del punto de pedido van juntos en
     *   el texto del detalle: no se pueden filtrar ni ordenar.
     * @que-deberia-ocurrir Que cada dato vaya en su columna, y las que no son suyas, vacías.
     * @por-que-ocurre El detalle se arma como una frase.
     * @como-deberia-funcionar Escribir cada campo del motor en su columna.
     */
    public function test_elPuntoDePedidoLlevaCadaDatoEnSuColumna(): void
    {
        $fila = $this->fila($this->puntoDePedido());

        self::assertSame(['0.00', '4.26', '1.50', '0.0', '12', '5', 'Poisson'], [$fila['Stock'], $fila['ROP'], $fila['Stock de seguridad'], $fila['Días de autonomía'], $fila['Plazo de entrega (días)'], $fila['A pedir'], $fila['Modelo']]);
        self::assertSame(['', '', ''], [$fila['Stock previo'], $fila['Última venta'], $fila['Merma total (kg)']]);
        self::assertStringContainsString('ROP: 4.26', $fila['Detalle']);
    }

    /**
     * @codigo-afectado modulos/mod_informes/tareas/exportarPOSStockCSV.php:102
     *
     * @group defecto
     * @group exportacion
     * @group medio
     *
     * @que-ocurre-hoy Lo que hay que pedir del CSV no es lo de la tabla: con el modelo BN suma además el
     *   stock de seguridad, que el punto de pedido ya lleva, y con un stock reconstruido y negativo, resta
     *   el negativo.
     * @que-deberia-ocurrir Que sea el número de la insignia «Pedir» de la tabla.
     * @por-que-ocurre El CSV lo calcula a su manera.
     * @como-deberia-funcionar El punto de pedido menos el stock, redondeado arriba, con cualquier modelo.
     */
    public function test_aPedirEsElDeLaTabla(): void
    {
        $bn = $this->fila($this->puntoDePedido(['modelo_usado' => 'BN', 'stock_actual' => 1.0]));
        $reconstruido = $this->fila($this->puntoDePedido(['stock_actual' => -3.0, 'stock_reconstituido' => true]));

        self::assertSame(['4', '5'], [$bn['A pedir'], $reconstruido['A pedir']]);
    }

    /**
     * @codigo-afectado modulos/mod_informes/tareas/helpers/exportarPosstock.php:77-91
     *
     * @group defecto
     * @group exportacion
     * @group medio
     *
     * @que-ocurre-hoy Un producto de modelo BN con stock de sobra sale en el CSV con su stock de seguridad
     *   como cantidad a pedir, cuando la tabla dice «Stock OK»; y con un stock negativo sin reconstruir, el
     *   CSV pide más que la tabla, que no deja que el negativo pase del punto de pedido.
     * @que-deberia-ocurrir Cero con stock de sobra, y con el negativo, lo mismo que la tabla.
     * @por-que-ocurre El CSV suma el stock de seguridad al modelo BN y no acota el negativo.
     * @como-deberia-funcionar La cuenta de la insignia de la tabla.
     */
    public function test_aPedirConStockDeSobraYConNegativo(): void
    {
        $deSobra = $this->fila($this->puntoDePedido(['modelo_usado' => 'BN', 'severidad' => 'MEDIA', 'stock_actual' => 300.0, 'rop' => 120.34, 'stock_seguridad' => 59.42]));
        $negativo = $this->fila($this->puntoDePedido(['stock_actual' => -50.0, 'rop' => 20.0]));

        self::assertSame(['0', '40'], [$deSobra['A pedir'], $negativo['A pedir']]);
    }

    /**
     * @codigo-afectado modulos/mod_informes/tareas/exportarPOSStockCSV.php:66-79
     *
     * @group defecto
     * @group exportacion
     * @group medio
     *
     * @que-ocurre-hoy El inventario en negativo sale sin detalle, y la entrada con stock alto pone 0 recibido.
     * @que-deberia-ocurrir Que el negativo lleve su stock y la entrada, lo recibido.
     * @por-que-ocurre El tipo y el campo son de otra versión del motor.
     * @como-deberia-funcionar Usar «Inventario en negativo» y `nunidades`.
     */
    public function test_elNegativoYLaEntradaLlevanSuDetalle(): void
    {
        $negativo = $this->fila(['idArticulo' => 1, 'tipo' => 'Inventario en negativo', 'severidad' => 'CRITICA', 'stock_actual' => -3.0]);
        $entrada = $this->fila(['idArticulo' => 2, 'tipo' => 'Entrada con stock alto', 'severidad' => 'MEDIA', 'stock_previo' => 40.0, 'nunidades' => 10.0, 'fecha' => '2019-03-10']);

        self::assertSame(['Stock actual: -3.00', '-3.00'], [$negativo['Detalle'], $negativo['Stock']]);
        self::assertSame(['40.00', '10.00', '2019-03-10'], [$entrada['Stock previo'], $entrada['Entrada'], $entrada['Fecha de entrada']]);
        self::assertStringContainsString('Entrada: 10.00', $entrada['Detalle']);
    }

    /**
     * @codigo-afectado modulos/mod_informes/tareas/exportarPOSStockCSV.php:81-83
     *
     * @group defecto
     * @group exportacion
     * @group bajo
     *
     * @que-ocurre-hoy La caducidad teórica sale sin detalle.
     * @que-deberia-ocurrir Que lleve la última venta y las semanas en almacén.
     * @por-que-ocurre El tipo es de otra versión del motor.
     * @como-deberia-funcionar Usar «Caducidad teórica» y sus campos.
     */
    public function test_laCaducidadLlevaSuDetalle(): void
    {
        $fila = $this->fila(['idArticulo' => 3, 'tipo' => 'Caducidad teórica', 'severidad' => 'ALTA', 'stock_actual' => 6.0, 'ultima_venta' => '2019-01-20', 'semanas_en_almacen' => 9]);

        self::assertSame(['6.00', '2019-01-20', '9'], [$fila['Stock'], $fila['Última venta'], $fila['Semanas en almacén']]);
        self::assertStringContainsString('2019-01-20', $fila['Detalle']);
    }

    /**
     * @codigo-afectado modulos/mod_informes/tareas/exportarPOSStockCSV.php:65-111
     *
     * @group defecto
     * @group exportacion
     * @group bajo
     *
     * @que-ocurre-hoy El C7 y el C9 salen sin detalle.
     * @que-deberia-ocurrir Que lleven su detalle y sus datos en sus columnas.
     * @por-que-ocurre No tienen rama en el detalle.
     * @como-deberia-funcionar Una rama para cada uno, con sus campos.
     */
    public function test_elC7YElC9LlevanSuDetalle(): void
    {
        $c7 = $this->fila(['idArticulo' => 4, 'tipo' => 'Merma acumulada', 'severidad' => 'ALTA', 'offset_estimado' => -2.5, 'confianza' => 'ALTA', 'n_recepciones' => 6]);
        $c9 = $this->fila(['idArticulo' => 5, 'tipo' => 'Merma backstaging', 'severidad' => 'MEDIA', 'merma_total_kg' => 3.2, 'pct_merma' => 4.1, 'merma_declarada_kg' => 1.0, 'stock_final' => 12.0]);

        self::assertSame(['-2.50', 'ALTA', '6'], [$c7['Desfase estimado'], $c7['Confianza'], $c7['Recepciones']]);
        self::assertNotSame('', $c7['Detalle']);
        self::assertSame(['3.20', '4.10', '1.00', '12.00'], [$c9['Merma total (kg)'], $c9['% de merma'], $c9['Merma declarada (kg)'], $c9['Stock']]);
        self::assertNotSame('', $c9['Detalle']);
    }

    /** @comportamiento Cada fila tiene tantas columnas como la cabecera, también la de un tipo desconocido. */
    public function test_cadaFilaTieneLasColumnasDeLaCabecera(): void
    {
        $columnas = count(columnasCsvPosstock());

        foreach ([$this->puntoDePedido(), ['idArticulo' => 6, 'tipo' => 'Otro', 'severidad' => 'BAJA']] as $incidencia) {
            self::assertCount($columnas, filaCsvPosstock($incidencia));
        }
    }

    /**
     * @comportamiento El punto de pedido de un producto que va en el último pedido de su proveedor lleva la
     *   fecha y las unidades de ese pedido en sus dos columnas y en el detalle, sin cambiar lo que hay que
     *   pedir; el que no va, las dos columnas vacías.
     */
    public function test_elPuntoDePedidoLlevaElUltimoPedidoDelProveedor(): void
    {
        $pedido = $this->fila($this->puntoDePedido(['ultimo_pedido_fecha' => '2026-11-21', 'ultimo_pedido_unidades' => 12.0]));
        $sinPedir = $this->fila($this->puntoDePedido());

        self::assertSame(['2026-11-21', '12.00', '5'], [$pedido['Fecha del último pedido'], $pedido['Unidades en el último pedido'], $pedido['A pedir']]);
        self::assertStringContainsString('Ya pedido el 2026-11-21: 12.00', $pedido['Detalle']);
        self::assertSame(['', '', '5'], [$sinPedir['Fecha del último pedido'], $sinPedir['Unidades en el último pedido'], $sinPedir['A pedir']]);
        self::assertStringNotContainsString('Ya pedido', $sinPedir['Detalle']);
    }

    /**
     * @comportamiento Las columnas de datos van en seis grupos. Con unos grupos elegidos, la cabecera y cada
     *   fila llevan las seis columnas de siempre y las de esos grupos, en su orden; un grupo que no existe se
     *   ignora, sin grupos quedan las seis de siempre, y sin elegir van todas.
     */
    public function test_elCsvLlevaLosGruposDeColumnasElegidos(): void
    {
        $seis = ['Articulo', 'Nombre', 'Tipo incidencia', 'Severidad', 'Detalle', 'Posible causa'];
        $grupos = ['ultimo_pedido', 'stock', 'inventado'];
        $fila = array_combine(columnasCsvPosstock($grupos), filaCsvPosstock($this->puntoDePedido(['ultimo_pedido_fecha' => '2026-11-21', 'ultimo_pedido_unidades' => 12.0]), $grupos));

        self::assertSame(['stock', 'entradas', 'ventas', 'pedido', 'mermas', 'ultimo_pedido'], array_keys(gruposCsvPosstock()));
        self::assertSame(array_merge($seis, ['Stock', 'Mín. en el periodo', 'Fecha del último pedido', 'Unidades en el último pedido']), columnasCsvPosstock($grupos));
        self::assertSame(['0.00', '', '2026-11-21', '12.00'], [$fila['Stock'], $fila['Mín. en el periodo'], $fila['Fecha del último pedido'], $fila['Unidades en el último pedido']]);
        self::assertSame($seis, columnasCsvPosstock([]));
        self::assertCount(32, columnasCsvPosstock());
        self::assertSame(columnasCsvPosstock(), columnasCsvPosstock(array_keys(gruposCsvPosstock())));
    }

    /**
     * @comportamiento Las filas del CSV y del PDF se ordenan como la tabla: por su clave de orden y, con la misma
     *   clave, por el producto; una fila sin clave va al final (`TQT/CC-2026-012`).
     */
    public function test_lasFilasSeOrdenanComoLaTabla(): void
    {
        $filas = [
            ['idArticulo' => 9, 'orden_clave' => '1'],
            ['idArticulo' => 5],
            ['idArticulo' => 8, 'orden_clave' => '0'],
            ['idArticulo' => 3, 'orden_clave' => '1'],
        ];

        self::assertSame([8, 3, 9, 5], array_column(ordenarFilasPosstock($filas), 'idArticulo'));
    }
}
