<?php

/**
 * La descripción del producto en la línea de un documento de venta (`htmlLineaProductos()`): en el pedido es una caja
 * editable, como en el pedido de proveedor, y bloqueada en «ver»; en el albarán y la factura sigue fija.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModVenta;

use PHPUnit\Framework\TestCase;
use TPVFox\Test\CargaAislada;

final class DescripcionEditableTest extends TestCase
{
    private static function linea(string $dedonde, string $accion): string
    {
        CargaAislada::requerir(RUTA_TPVFOX . '/modulos/mod_venta/funciones.php');

        return \htmlLineaProductos([
            'pvpSiva' => 10.0, 'nunidades' => 2, 'idArticulo' => 1, 'cref' => 'R1', 'ccodbar' => '',
            'cdetalle' => 'Pan "de leña"', 'precioCiva' => 12.1, 'iva' => 21, 'nfila' => 3, 'estadoLinea' => 'Activo',
        ], $dedonde, $accion);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group mejora
     * @group pedido
     * @group medio
     *
     * @que-ocurre-hoy La descripción de la línea del pedido es un texto fijo.
     * @que-deberia-ocurrir En el pedido, una caja con la descripción, escapada, que lleva sus teclas.
     * @por-que-ocurre La línea la pinta como celda en los tres documentos.
     * @como-deberia-funcionar Como el pedido de proveedor: una caja `Descripcion_Fila_N`.
     */
    public function test_enElPedidoLaDescripcionEsUnaCajaEditable(): void
    {
        $html = self::linea('pedido', 'editar');

        self::assertMatchesRegularExpression('/<input[^>]*id="Descripcion_Fila_3"[^>]*>/', $html);
        self::assertStringContainsString('data-obj="Descripcion_Fila"', $html);
        self::assertStringContainsString('value="Pan &quot;de leña&quot;"', $html);
        self::assertDoesNotMatchRegularExpression('/<input[^>]*id="Descripcion_Fila_3"[^>]*disabled/', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group mejora
     * @group pedido
     * @group medio
     *
     * @que-ocurre-hoy La descripción es un texto fijo en todos los documentos.
     * @que-deberia-ocurrir En «ver», la caja del pedido está bloqueada; el albarán y la factura siguen con el texto fijo.
     * @por-que-ocurre La línea la pinta como celda en los tres documentos.
     * @como-deberia-funcionar La caja solo en el pedido, y bloqueada como las unidades y el precio.
     */
    public function test_enVerBloqueadaYEnAlbaranYFacturaFija(): void
    {
        self::assertMatchesRegularExpression('/<input[^>]*id="Descripcion_Fila_3"[^>]*disabled/', self::linea('pedido', 'ver'));
        foreach (['albaran', 'factura'] as $dedonde) {
            $html = self::linea($dedonde, 'editar');
            self::assertStringNotContainsString('Descripcion_Fila', $html, $dedonde);
            self::assertStringContainsString('<td class="detalle">Pan "de leña"</td>', $html, $dedonde);
        }
    }
}
