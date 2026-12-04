<?php

/**
 * Las líneas de la pantalla de la factura de cliente, con la cabecera de cada albarán: su número con su enlace, su fecha
 * y su total, antes de sus líneas, como en la factura de proveedor.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModVenta;

use TPVFox\Test\CargaAislada;
use TPVFox\Test\CasoIntegracion;

final class FacturaPantallaLineasIntegracionTest extends CasoIntegracion
{
    protected function setUp(): void
    {
        parent::setUp();
        CargaAislada::requerir(RUTA_TPVFOX . '/modulos/mod_venta/funciones.php');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     * @codigo-afectado modulos/mod_venta/factura.php
     *
     * @group defecto
     * @group factura
     * @group bajo
     *
     * @que-ocurre-hoy Las líneas de la factura solo llevan el número de su albarán; su fecha, solo en la tabla de arriba.
     * @que-deberia-ocurrir Antes de las líneas de cada albarán, su cabecera con el número, el enlace, la fecha y el total;
     *   el albarán sin líneas, con su cabecera sola al final.
     * @por-que-ocurre La pantalla pinta las líneas una a una, sin cabeceras.
     * @como-deberia-funcionar Como la factura de proveedor: una fila de cabecera cuando cambia el albarán de las líneas.
     */
    public function test_cadaAlbaranLlevaSuCabeceraConSuFechaAntesDeSusLineas(): void
    {
        $adjuntos = [
            ['id' => '40', 'NumAdjunto' => '35', 'fecha' => '2026-11-30', 'total' => '5.45', 'estado' => 'Activo'],
            ['id' => '41', 'NumAdjunto' => '36', 'fecha' => '2026-12-01', 'total' => '2.18', 'estado' => 'Activo'],
        ];
        $productos = [$this->linea(1, '35', 'Manzana golden'), $this->linea(2, '35', 'Pera conferencia')];

        $html = \htmlLineasFactura($productos, $adjuntos, 'ver');

        $cabecera35 = strpos($html, 'albaran.php?id=40');
        $cabecera36 = strpos($html, 'albaran.php?id=41');
        self::assertNotFalse($cabecera35, 'La cabecera del albarán 35, con su enlace');
        self::assertStringContainsString('30-11-2026', $html);
        self::assertStringContainsString('01-12-2026', $html);
        self::assertLessThan(strpos($html, 'Manzana golden'), $cabecera35, 'Antes de sus líneas');
        self::assertLessThan(strpos($html, 'Pera conferencia'), $cabecera35);
        self::assertNotFalse($cabecera36, 'El albarán sin líneas, con su cabecera');
        self::assertGreaterThan(strpos($html, 'Manzana golden'), $cabecera36, 'Al final');
        self::assertSame(2, substr_count($html, 'class="success"'), 'Una cabecera por albarán');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group defecto
     * @group factura
     * @group bajo
     *
     * @que-ocurre-hoy No existe la función.
     * @que-deberia-ocurrir Una factura sin albaranes pinta sus líneas, sin cabeceras.
     * @por-que-ocurre No existe la función.
     * @como-deberia-funcionar Solo hay cabecera si la línea tiene albarán.
     */
    public function test_unaFacturaSinAlbaranesNoLlevaCabeceras(): void
    {
        $html = \htmlLineasFactura([$this->linea(1, '0', 'Linea directa')], [], 'ver');

        self::assertStringContainsString('Linea directa', $html);
        self::assertStringNotContainsString('class="success"', $html);
    }

    /** @return array<string, mixed> Una línea de la factura, como la lee la pantalla. */
    private function linea(int $fila, string $albaran, string $detalle): array
    {
        return ['nfila' => $fila, 'idArticulo' => '7', 'cref' => '1001', 'ccodbar' => '', 'cdetalle' => $detalle, 'ncant' => '1', 'nunidades' => '1',
            'precioCiva' => '1.10', 'pvpSiva' => '1.00', 'iva' => '10', 'importe' => '1.10', 'estadoLinea' => 'Activo', 'NumalbCli' => $albaran];
    }
}
