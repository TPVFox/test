<?php

/**
 * La composición de la hoja de conteo impresa (`modulos/mod_informes/funciones.php`): el árbol de familias, la
 * familia en la que sale cada producto, los grupos por familia y el HTML de los dos modelos, «Para contar» y «Con
 * el stock». Las funciones no leen la base: reciben los productos y las familias.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModInformes;

use PHPUnit\Framework\TestCase;

final class HojaConteoImpresaTest extends TestCase
{
    /** Verdura con su subfamilia Hoja; Fruta, al mismo nivel que Verdura. */
    private const FAMILIAS = [
        ['idFamilia' => 1, 'familiaNombre' => 'Verdura', 'familiaPadre' => 0],
        ['idFamilia' => 2, 'familiaNombre' => 'Hoja', 'familiaPadre' => 1],
        ['idFamilia' => 3, 'familiaNombre' => 'Fruta', 'familiaPadre' => 0],
    ];

    protected function setUp(): void
    {
        require_once RUTA_TPVFOX . '/modulos/mod_informes/funciones.php';
    }

    /** @comportamiento Un producto en una familia y en su subfamilia sale en la subfamilia, la más concreta. */
    public function test_unProductoSaleEnSuFamiliaMasConcreta(): void
    {
        $arbol = arbolFamiliasConteo(self::FAMILIAS);

        self::assertSame(2, familiaDeConteo([1, 2], $arbol));
        self::assertSame(1, familiaDeConteo([1], $arbol));
    }

    /** @comportamiento Entre dos familias del mismo nivel, sale en la primera del árbol, que se ordena por nombre. */
    public function test_entreDosDelMismoNivelSaleEnLaPrimeraDelArbol(): void
    {
        self::assertSame(3, familiaDeConteo([1, 3], arbolFamiliasConteo(self::FAMILIAS)), 'Fruta va antes que Verdura');
    }

    /** @comportamiento Sin familia, o con una que no existe, no tiene familia. */
    public function test_sinFamiliaNoTieneFamilia(): void
    {
        $arbol = arbolFamiliasConteo(self::FAMILIAS);

        self::assertNull(familiaDeConteo([], $arbol));
        self::assertNull(familiaDeConteo([99], $arbol));
    }

    /**
     * @comportamiento Los grupos siguen el orden del árbol —cada familia antes que sus subfamilias—, con la ruta de su
     *   familia y los productos por nombre; cada producto sale una sola vez, y los que no tienen familia, al final.
     */
    public function test_losGruposSiguenElArbolYCadaProductoSaleUnaVez(): void
    {
        $productos = [
            ['idArticulo' => 10, 'articulo_name' => 'Puerro', 'familias' => [1]],
            ['idArticulo' => 11, 'articulo_name' => 'Lechuga', 'familias' => [1, 2]],
            ['idArticulo' => 12, 'articulo_name' => 'Ajo', 'familias' => [1]],
            ['idArticulo' => 13, 'articulo_name' => 'Kiwi', 'familias' => [3]],
            ['idArticulo' => 14, 'articulo_name' => 'Bolsa', 'familias' => []],
        ];

        $grupos = agruparProductosConteo($productos, arbolFamiliasConteo(self::FAMILIAS));

        self::assertSame(['Fruta', 'Verdura', 'Verdura › Hoja', 'Sin familia'], array_column($grupos, 'familia'), 'Cada grupo, con la ruta de su familia');
        self::assertSame(['Ajo', 'Puerro'], array_column($grupos[1]['productos'], 'articulo_name'));
        self::assertSame(5, array_sum(array_map(fn ($grupo) => count($grupo['productos']), $grupos)));
    }

    /** @comportamiento El stock lleva los decimales de su tipo: ninguno por unidades, tres al peso. */
    public function test_elStockLlevaLosDecimalesDeSuTipo(): void
    {
        self::assertSame('12', cantidadConteoImpresa(12.0, 'unidad'));
        self::assertSame('2,500', cantidadConteoImpresa(2.5, 'peso'));
    }

    /**
     * @comportamiento «Para contar» no lleva el stock; «Con el stock», sí, sin destacar ninguna fila ni columna —un
     *   producto sin stock lleva un 0—, porque lo destacado se toma por algo que no hay que rellenar.
     */
    public function test_paraContarNoDejaVerElStock(): void
    {
        $grupos = [['familia' => 'Verdura', 'productos' => [
            ['idArticulo' => 10, 'articulo_name' => 'Puerro', 'referencia' => 'P1', 'stock' => 12.0, 'tipo' => 'unidad'],
            ['idArticulo' => 11, 'articulo_name' => 'Lechuga', 'referencia' => 'L1', 'stock' => 0.0, 'tipo' => 'unidad'],
        ]]];
        $cabecera = ['titulo' => 'Hoja de conteo', 'total' => 2];

        $contar = htmlHojaConteoImpresa($grupos, false, $cabecera);
        $conStock = htmlHojaConteoImpresa($grupos, true, $cabecera);

        self::assertStringNotContainsString('>12<', $contar);
        self::assertStringNotContainsString('Stock', $contar);
        self::assertStringContainsString('>12<', $conStock);
        self::assertStringContainsString('>0<', $conStock);
        self::assertStringNotContainsString('S/S', $conStock);
        self::assertSame(1, preg_match_all('#<tr nobr="true" bgcolor="(\#[0-9a-f]+)">\s*<td[^>]*><font size="9">2<#', $conStock, $m));
        self::assertSame(['#ffffff'], array_values(array_unique($m[1])), 'La fila sin stock, sin destacar');
        self::assertStringContainsString('Para contar', $contar);
        self::assertStringContainsString('Con el stock', $conStock);
    }

    /**
     * @comportamiento Arriba de la primera página va el protocolo, antes que la cabecera con los recuadros para
     *   rellenar —quién cuenta, la fecha y las horas de inicio y de fin—; al final, la firma; y cada familia, con su
     *   nombre como encabezado de su grupo.
     */
    public function test_elProtocoloVaArribaYLuegoLosRecuadros(): void
    {
        $html = htmlHojaConteoImpresa([['familia' => 'Verdura', 'productos' => [
            ['idArticulo' => 10, 'articulo_name' => 'Puerro', 'referencia' => 'P1', 'stock' => 1.0, 'tipo' => 'unidad'],
        ]]], false, ['titulo' => 'Hoja de conteo', 'total' => 1]);

        $protocolo = strpos($html, 'Cómo contar');
        self::assertNotFalse($protocolo);
        foreach (['Contado por', 'Fecha', 'Hora de inicio', 'Hora de fin'] as $recuadro) {
            self::assertGreaterThan($protocolo, strpos($html, $recuadro), $recuadro);
        }
        self::assertGreaterThan(strpos($html, 'Hora de fin'), strpos($html, 'Verdura'));
        self::assertGreaterThan(strpos($html, 'Puerro'), strpos($html, 'Firma'));
        self::assertStringNotContainsString('No queda', $html, 'Lo que no hay es un 0, sin otra casilla');
        // Cada paso, con su acción: nadie puede saltarse ninguno.
        foreach (['Escribe tu nombre en «Contado por»', 'pon NA en «Corregida»', 'uno a uno, sin mirar la pantalla',
            'En «Cuenta»', 'En «Total»', 'pon 0 en «Total»', 'pon NA', 'No dejes nada en blanco',
            'cuántos hay al final', 'no te da tiempo', 'tacha con una sola raya', 'pon tus iniciales', 'que se pueda leer', 'apunta la hora de fin y firma', 'Entrega la hoja al encargado'] as $paso) {
            self::assertStringContainsString($paso, $html, $paso);
        }
        self::assertSame(8, preg_match_all('#<br/>\d\. |>\d\. #', substr($html, 0, strpos($html, '</table>'))), 'Ocho pasos numerados');
        self::assertLessThan(900, mb_strlen(strip_tags(substr($html, 0, strpos($html, '</table>')))), 'El protocolo, corto');
        self::assertMatchesRegularExpression('#<b>Cuenta</b>.*<b>Total</b>#s', $html, 'La cuenta en sucio y el total, en dos columnas');
        self::assertStringNotContainsString('<b>Contado</b>', $html);
    }

    /** @comportamiento Cada celda de las filas lleva la anchura de su encabezado: las columnas cuadran. */
    public function test_lasColumnasCuadranConSusEncabezados(): void
    {
        $html = htmlHojaConteoImpresa([['familia' => 'Verdura', 'productos' => [
            ['idArticulo' => 10, 'articulo_name' => 'Puerro', 'referencia' => 'P1', 'stock' => 1.0, 'tipo' => 'unidad'],
        ]]], true, ['titulo' => 'Hoja de conteo', 'total' => 1]);

        preg_match('#<thead>.*?</thead>#s', $html, $cabeza);
        preg_match_all('#<th width="(\d+)%"#', $cabeza[0], $encabezados);
        preg_match('#<tr nobr="true" bgcolor="\#[0-9a-f]+">(.*?)</tr>#s', $html, $fila);
        preg_match_all('#<td width="(\d+)%"#', $fila[1], $celdas);
        self::assertNotEmpty($encabezados[1]);
        self::assertSame($encabezados[1], $celdas[1]);
        self::assertSame(100, array_sum(array_map('intval', $encabezados[1])));
    }

    /** @comportamiento Sin ningún producto con referencia, la columna no sale; con alguno, los que no la tienen llevan un guion. */
    public function test_laReferenciaSaleSoloSiAlgunoLaTiene(): void
    {
        $sin = htmlHojaConteoImpresa([['familia' => 'Verdura', 'productos' => [
            ['idArticulo' => 10, 'articulo_name' => 'Puerro', 'referencia' => '', 'stock' => 1.0, 'tipo' => 'unidad'],
        ]]], false, ['titulo' => 'Hoja de conteo', 'total' => 1]);
        $con = htmlHojaConteoImpresa([['familia' => 'Verdura', 'productos' => [
            ['idArticulo' => 10, 'articulo_name' => 'Puerro', 'referencia' => '', 'stock' => 1.0, 'tipo' => 'unidad'],
            ['idArticulo' => 11, 'articulo_name' => 'Ajo', 'referencia' => 'A1', 'stock' => 1.0, 'tipo' => 'unidad'],
        ]]], false, ['titulo' => 'Hoja de conteo', 'total' => 2]);

        self::assertStringNotContainsString('Referencia', $sin);
        self::assertStringContainsString('Referencia', $con);
        self::assertStringContainsString('>—<', $con);
    }

    /**
     * @comportamiento La fecha y la hora de inicio salen ya rellenas, con un hueco al lado para corregirlas; la hora de fin,
     *   para rellenar. El protocolo empieza por comprobarlas, no por imprimir.
     */
    public function test_laFechaYLaHoraDeInicioSalenRellenas(): void
    {
        $html = htmlHojaConteoImpresa([['familia' => 'Verdura', 'productos' => [
            ['idArticulo' => 10, 'articulo_name' => 'Puerro', 'referencia' => '', 'stock' => 1.0, 'tipo' => 'unidad'],
        ]]], false, ['titulo' => 'Hoja de conteo', 'total' => 1, 'fecha' => '28/11/2026', 'horaInicio' => '18:42']);

        self::assertStringContainsString('28/11/2026', $html);
        self::assertStringContainsString('18:42', $html);
        self::assertSame(2, substr_count($html, 'Corregida:'));
        self::assertStringContainsString('Hora de fin: &nbsp;__:__', $html);
        self::assertStringNotContainsString('Imprime esta hoja', $html);
        self::assertStringContainsString('Comprueba la fecha y la hora de inicio', $html);
        self::assertStringContainsString('escribe en «Corregida» la fecha y la hora reales', $html);
        self::assertStringNotContainsString('las buenas', $html);
    }

    /** @comportamiento Desde una hoja de conteo, la cabecera lleva su número, su tipo y su motivo, escapados. */
    public function test_laCabeceraDeUnaHojaLlevaSuNumeroTipoYMotivo(): void
    {
        $html = htmlHojaConteoImpresa([['familia' => 'Verdura', 'productos' => [
            ['idArticulo' => 10, 'articulo_name' => 'Puerro <b>', 'referencia' => 'P1', 'stock' => 1.0, 'tipo' => 'unidad'],
        ]]], false, ['titulo' => 'Hoja de conteo nº 12', 'total' => 1, 'numero' => 12, 'tipo' => 'A mano', 'motivo' => 'Merma <i>']);

        self::assertStringContainsString('Hoja de conteo nº 12', $html);
        self::assertStringContainsString('A mano', $html);
        self::assertStringContainsString('Merma &lt;i&gt;', $html);
        self::assertStringContainsString('Puerro &lt;b&gt;', $html);
        self::assertStringNotContainsString('Puerro <b>', $html);
    }
}
