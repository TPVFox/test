<?php

/**
 * Lo que la pantalla de POSStock calcula sin la base: los parámetros que arma desde la petición y la
 * configuración (`modulos/mod_informes/tareas/helpers/parsearParamsPosstock.php`) y la tabla de
 * incidencias (`tareas/vistas/vistaTablaPosstock.php`).
 *
 * La configuración se lee de `parametros.xml` relativo a la carpeta de trabajo: cada caso trabaja en una
 * carpeta suya con una copia del fichero del módulo —cambiada si el caso lo pide—, que se borra al
 * terminar; la carpeta de trabajo de la suite se devuelve.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModInformes;

use PHPUnit\Framework\TestCase;

final class PosstockPantallaTest extends TestCase
{
    private string $carpeta;

    private string $antes;

    protected function setUp(): void
    {
        parent::setUp();
        require_once RUTA_TPVFOX . '/controllers/parametros.php';
        require_once RUTA_TPVFOX . '/modulos/mod_informes/tareas/helpers/parsearParamsPosstock.php';
        require_once RUTA_TPVFOX . '/modulos/mod_informes/tareas/vistas/vistaTablaPosstock.php';
        $this->carpeta = sys_get_temp_dir() . '/posstock-params-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->carpeta);
        copy(RUTA_TPVFOX . '/modulos/mod_informes/parametros.xml', $this->carpeta . '/parametros.xml');
        $this->antes = (string) getcwd();
        chdir($this->carpeta);
    }

    protected function tearDown(): void
    {
        chdir($this->antes);
        $_POST = [];
        unlink($this->carpeta . '/parametros.xml');
        if (is_dir($this->carpeta . '/cache')) {
            rmdir($this->carpeta . '/cache');
        }
        rmdir($this->carpeta);
        parent::tearDown();
    }

    /** Lee los parámetros de una petición de marzo de 2019 con lo que se le añada. */
    private function parametros(array $otros = []): ?array
    {
        $_POST = $otros + ['fecha_inicio_movimientos' => '2019-03-01', 'fecha_fin_movimientos' => '2019-03-31', 'fecha_inicio_stock' => '2019-01-01', 'fecha_fin_stock' => '2019-02-28'];
        $respuesta = [];
        $parametros = parsearParamsPosstock($respuesta);

        return $parametros ?? $respuesta;
    }

    /** Cambia un valor de la configuración de la copia. */
    private function configurar(string $nodo, string $valor): void
    {
        $xml = (string) file_get_contents('parametros.xml');
        file_put_contents('parametros.xml', (string) preg_replace("#<{$nodo}>[^<]*</{$nodo}>#", "<{$nodo}>{$valor}</{$nodo}>", $xml));
    }

    /**
     * @comportamiento Los parámetros llevan las fechas, los casos válidos, las familias y los proveedores
     *   como números positivos, el mínimo de ventas del tipo de periodo y la ventana estadística: en un mes,
     *   la duración del periodo antes y después —31 días—, dentro del año.
     */
    public function test_losParametrosDeUnMes(): void
    {
        $p = $this->parametros(['casos_incluir' => 'caso1, caso9,cosa', 'familias_incluir' => '3,x,-2,5', 'proveedores_incluir' => '7', 'proveedor_todos_productos' => '1', 'tipo_periodo' => 'mes']);

        self::assertSame(['caso1', 'caso9'], $p['casos_incluir']);
        self::assertSame([[3, 5], [], [7], true], [$p['familias_incluir'], $p['familias_excluir'], $p['proveedores_incluir'], $p['proveedor_todos_productos']]);
        self::assertSame([7, '2019-01-29', '2019-05-01'], [$p['min_ventas_c5'], $p['fecha_inicio_stats'], $p['fecha_fin_stats']]);
    }

    /**
     * @comportamiento En una estación, la ventana estadística es la estación; en el resto, del inicio del
     *   stock al final del periodo. Sin tipo, el mínimo de ventas que llegue, y nunca menos de 3.
     */
    public function test_laVentanaSegunElTipoDePeriodo(): void
    {
        $estacion = $this->parametros(['tipo_periodo' => 'estacional']);
        $anio = $this->parametros(['tipo_periodo' => 'anual']);
        $sinTipo = $this->parametros(['min_ventas_c5' => '1']);

        self::assertSame(['2019-03-01', '2019-03-31', 12], [$estacion['fecha_inicio_stats'], $estacion['fecha_fin_stats'], $estacion['min_ventas_c5']]);
        self::assertSame(['2019-01-01', '2019-03-31', 30], [$anio['fecha_inicio_stats'], $anio['fecha_fin_stats'], $anio['min_ventas_c5']]);
        self::assertSame(3, $sinTipo['min_ventas_c5']);
    }

    /**
     * @comportamiento Los umbrales salen de la configuración: el sobrestock de porcentaje a factor, con sus
     *   dos derivados del C2; la significancia da la confianza y el nivel de servicio; un modelo que no
     *   existe vuelve al automático, y un valor fuera de su rango, a su límite.
     */
    public function test_losUmbralesDeLaConfiguracion(): void
    {
        $partida = $this->parametros();
        $this->configurar('modelo_estadistico', 'cuantico');
        $this->configurar('modelo_significancia', '0.99');
        $this->configurar('c3b_dias_post_periodo', '100');
        $cambiada = $this->parametros();

        self::assertSame([0.5, 1.0, 3.0, 24, 12, 'automatico', 0.95, 0.05], [$partida['umbral_sobrestock'], $partida['c2_umbral_duplicado'], $partida['c2_umbral_sobrestock_severo'], $partida['umbral_caducidad_semanas'], $partida['umbral_sin_rotacion_semanas'], $partida['modelo_estadistico'], $partida['c6_nivel_servicio'], $partida['umbral_confianza_poisson']]);
        self::assertSame(['automatico', 0.99, 0.01, 30], [$cambiada['modelo_rotura_c5'], $cambiada['c6_nivel_servicio'], $cambiada['umbral_confianza_poisson'], $cambiada['c3b_dias_post_periodo']]);
    }

    /**
     * @comportamiento Las desviaciones que marcan una venta excepcional en el punto de pedido salen de la
     *   configuración: 3 de partida; 0 apaga el recorte; un valor negativo se queda en 0 y uno mayor que 10,
     *   en 10.
     */
    public function test_lasDesviacionesDeLaVentaExcepcional(): void
    {
        $partida = $this->parametros();
        $this->configurar('c6_excepcional_desviaciones', '0');
        $apagado = $this->parametros();
        $this->configurar('c6_excepcional_desviaciones', '-2');
        $negativo = $this->parametros();
        $this->configurar('c6_excepcional_desviaciones', '25');
        $alto = $this->parametros();

        self::assertSame([3.0, 0.0, 0.0, 10.0], [$partida['c6_excepcional_desviaciones'], $apagado['c6_excepcional_desviaciones'], $negativo['c6_excepcional_desviaciones'], $alto['c6_excepcional_desviaciones']]);
    }

    /** @comportamiento Con una fecha que no es AAAA-MM-DD, el error y ningún parámetro. */
    public function test_unaFechaQueNoEsFecha(): void
    {
        self::assertSame(['error' => 'Fechas no válidas o incompletas.'], $this->parametros(['fecha_fin_stock' => '28/02/2019']));
    }

    /**
     * @comportamiento La tabla pinta una fila por incidencia con el producto, el nombre y la causa como
     *   texto, la severidad con su etiqueta, el tipo, la clave de orden y el enlace al mayor del año; sin
     *   incidencias, el aviso. Las filas sueltas, sin la cabecera.
     */
    public function test_laTablaDeIncidencias(): void
    {
        $fila = ['idArticulo' => 7, 'nombre' => 'Zz <b>Negativo</b>', 'tipo' => 'Inventario en negativo', 'severidad' => 'CRITICA', 'stock_actual' => -3.0, 'min_balance' => -3.0, 'posible_causa' => 'Ventas "sin" recepción', 'orden_clave' => '00'];
        $cfg = ['fecha_fin_movimientos' => '2019-03-31', 'fecha_inicio_stock' => '2019-01-01', 'anio' => 2019];

        $tabla = renderTablaPosstock([$fila], $cfg);
        $filas = renderFilasTablaPosstock([$fila], $cfg);

        self::assertStringContainsString('<table class="table table-condensed table-hover table-bordered" id="posstockTabla">', $tabla);
        self::assertStringContainsString('<td>7</td><td>Zz &lt;b&gt;Negativo&lt;/b&gt;</td>', $tabla);
        self::assertStringContainsString('<span class="label label-danger">Crítica</span>', $tabla);
        self::assertStringContainsString('Ventas &quot;sin&quot; recepción', $tabla);
        self::assertStringContainsString('data-tipo="Inventario en negativo"', $tabla);
        self::assertStringContainsString('data-orden="00"', $tabla);
        self::assertMatchesRegularExpression('/fecha_final=2019-12-31/', $tabla);
        self::assertStringStartsWith('<tr', $filas);
        self::assertStringNotContainsString('<thead>', $filas);
        self::assertSame('<div class="alert alert-success">Sin incidencias detectadas para este periodo.</div>', renderTablaPosstock([], $cfg));
    }

    /**
     * @comportamiento La fila del punto de pedido de un producto que va en el último pedido de su proveedor
     *   enseña una etiqueta con la fecha y las unidades de ese pedido; la del que no va, no.
     */
    public function test_laFilaDelPuntoDePedidoEnsenaElUltimoPedido(): void
    {
        $fila = ['idArticulo' => 7, 'nombre' => 'Zz Pan', 'tipo' => 'Punto de Pedido', 'severidad' => 'CRITICA', 'stock_actual' => 0.0, 'rop' => 4.26, 'stock_seguridad' => 1.5, 'dias_autonomia' => 0.0, 'lead_time_dias' => 12, 'modelo_usado' => 'Poisson', 'demanda_diaria' => 0.3, 'posible_causa' => '', 'orden_clave' => '00'];
        $cfg = ['fecha_fin_movimientos' => '2026-11-25', 'fecha_inicio_stock' => '2026-01-01', 'anio' => 2026];

        $pedido = renderFilasTablaPosstock([$fila + ['ultimo_pedido_fecha' => '2026-11-21', 'ultimo_pedido_unidades' => 12.0]], $cfg);
        $sinPedir = renderFilasTablaPosstock([$fila], $cfg);

        self::assertStringContainsString('Ya pedido el 21/11/2026: 12', $pedido);
        self::assertStringNotContainsString('Ya pedido', $sinPedir);
    }

    /**
     * @comportamiento La fila del punto de pedido con días de venta excepcional recortados lleva la
     *   insignia «Venta exc.», que dice qué días y de cuánto a cuánto; la que no tiene ninguno, no.
     */
    public function test_laFilaDelPuntoDePedidoAvisaDeLaVentaExcepcional(): void
    {
        $fila = ['idArticulo' => 7, 'nombre' => 'Zz Cola', 'tipo' => 'Punto de Pedido', 'severidad' => 'CRITICA', 'stock_actual' => 0.0, 'rop' => 12.4, 'stock_seguridad' => 3.1, 'dias_autonomia' => 0.0, 'lead_time_dias' => 7, 'modelo_usado' => 'Normal', 'd_diaria' => 1.3, 'posible_causa' => '', 'orden_clave' => '00'];
        $cfg = ['fecha_fin_movimientos' => '2026-11-25', 'fecha_inicio_stock' => '2026-01-01', 'anio' => 2026];

        $recortada = renderFilasTablaPosstock([$fila + ['dias_excepcionales' => [['fecha' => '2026-10-27', 'unidades' => 300.0, 'cuenta' => 2.75], ['fecha' => '2026-11-03', 'unidades' => 250.0, 'cuenta' => 2.75]]]], $cfg);
        $normal = renderFilasTablaPosstock([$fila + ['dias_excepcionales' => []]], $cfg);

        self::assertStringContainsString('>Venta exc.</span>', $recortada);
        self::assertStringContainsString('27/10/2026: 300 → 2.75', $recortada);
        self::assertStringContainsString('03/11/2026: 250 → 2.75', $recortada);
        self::assertStringNotContainsString('Venta exc.', $normal);
    }

    /**
     * @comportamiento Con el permiso de crear pedidos, la fila del punto de pedido lleva su casilla con el
     *   producto y su nombre, la cantidad recomendada —1 con «Stock OK»—, la severidad y si el proveedor
     *   elegido es el principal; sin el permiso, o en otro caso, no la lleva (`TQT/CC-2026-014`).
     */
    public function test_laFilaDelPuntoDePedidoLlevaLaCasillaDelPedido(): void
    {
        $fila = ['idArticulo' => 7, 'nombre' => 'Zz Cola', 'tipo' => 'Punto de Pedido', 'severidad' => 'CRITICA', 'stock_actual' => 0.0, 'rop' => 12.4, 'stock_seguridad' => 3.1, 'dias_autonomia' => 0.0, 'lead_time_dias' => 7, 'modelo_usado' => 'Normal', 'd_diaria' => 1.3, 'posible_causa' => '', 'orden_clave' => '00', 'proveedor_es_principal' => true];
        $cfg = ['fecha_fin_movimientos' => '2026-11-25', 'fecha_inicio_stock' => '2026-01-01', 'anio' => 2026];
        $otroCaso = ['idArticulo' => 8, 'nombre' => 'Zz Pan', 'tipo' => 'Agotamiento Estimado'] + $fila;

        $conPermiso = renderFilasTablaPosstock([$fila, $otroCaso], $cfg + ['puede_pedir' => true]);
        $sinPermiso = renderFilasTablaPosstock([$fila], $cfg);

        $stockOk = renderFilasTablaPosstock([['stock_actual' => 300.0, 'severidad' => 'MEDIA', 'modelo_usado' => 'BN'] + $fila], $cfg + ['puede_pedir' => true]);

        self::assertStringContainsString('<input type="checkbox" class="posstockPedir" data-idarticulo="7" data-nombre="Zz Cola" data-cantidad="13" data-severidad="CRITICA" data-principal="1">', $conPermiso);
        self::assertStringContainsString('data-cantidad="1" data-severidad="MEDIA"', $stockOk, 'Con «Stock OK», 1: ninguna línea entra a 0');
        self::assertSame(1, substr_count($conPermiso, 'posstockPedir'), 'Solo en el punto de pedido');
        self::assertStringNotContainsString('posstockPedir', $sinPermiso);
    }

    /**
     * @comportamiento En el punto de pedido, la etiqueta de la fila dice «Reponer ahora» cuando la insignia
     *   pide algo y «ROP alcanzado» cuando dice «Stock OK», también con el modelo BN y stock de sobra.
     */
    public function test_laEtiquetaDeReponerVaConLaInsignia(): void
    {
        $fila = ['idArticulo' => 7, 'nombre' => 'Zz Pan', 'tipo' => 'Punto de Pedido', 'severidad' => 'MEDIA', 'stock_actual' => 300.0, 'rop' => 120.34, 'stock_seguridad' => 59.42, 'dias_autonomia' => 34.0, 'lead_time_dias' => 7, 'modelo_usado' => 'BN', 'd_diaria' => 8.7, 'posible_causa' => '', 'orden_clave' => '00'];
        $cfg = ['fecha_fin_movimientos' => '2026-11-25', 'fecha_inicio_stock' => '2026-01-01', 'anio' => 2026];

        $deSobra = renderFilasTablaPosstock([$fila], $cfg);
        $falta = renderFilasTablaPosstock([['stock_actual' => 100.0, 'severidad' => 'ALTA'] + $fila], $cfg);

        self::assertStringContainsString('Stock OK', $deSobra);
        self::assertStringContainsString('ROP alcanzado', $deSobra);
        self::assertStringNotContainsString('Reponer ahora', $deSobra);
        self::assertStringContainsString('Pedir ~21', $falta);
        self::assertStringContainsString('Reponer ahora', $falta);
    }

    /**
     * @comportamiento La fila de una entrada con stock alto enseña la cantidad que entró y cuántas veces
     *   cabe en el stock que había; si la recepción anterior fue el día antes y de una cantidad parecida,
     *   lleva «Duplicado probable».
     */
    public function test_laEntradaConStockAltoEnsenaSuCantidadYElDuplicado(): void
    {
        $fila = ['idArticulo' => 7, 'nombre' => 'Zz Arroz', 'tipo' => 'Entrada con stock alto', 'severidad' => 'ALTA', 'c2_categoria' => 'elevado', 'fecha' => '2026-09-11', 'nunidades' => 100.0, 'stock_previo' => 248.0, 'cobertura_dias' => 248, 'dias_desde_anterior' => 1, 'nunidades_anterior' => 100.0, 'ventas_entre_recepciones' => 1.0, 'posible_causa' => '', 'orden_clave' => '00'];
        $cfg = ['fecha_fin_movimientos' => '2026-09-30', 'fecha_inicio_stock' => '2026-01-01', 'anio' => 2026];

        $tabla = renderFilasTablaPosstock([$fila], $cfg);

        self::assertStringContainsString('Entrada: <strong>100.00 ud.', $tabla);
        self::assertStringNotContainsString('Entrada: <strong>0.00', $tabla);
        self::assertStringContainsString('Duplicado probable', $tabla);
    }
}
