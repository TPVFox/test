<?php

/**
 * La ventana de «Imprimir ticket» del albarán de cliente (`htmlElegirTicketAlbaran()`): los dos modelos, cada uno con
 * una línea que dice qué lleva.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModVenta;

use PHPUnit\Framework\TestCase;
use TPVFox\Test\CargaAislada;

final class ElegirTicketAlbaranTest extends TestCase
{
    /**
     * @estado verde
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group mejora
     * @group impreso
     * @group bajo
     *
     * @que-ocurre-hoy La ventana enseña los dos botones sin decir qué lleva cada modelo.
     * @que-deberia-ocurrir Debajo de cada botón, una línea: con precios, desglose de IVA y total; o solo productos y cantidades.
     * @por-que-ocurre La ventana solo pinta la pregunta y los botones.
     * @como-deberia-funcionar Una línea bajo cada botón, con el texto aprobado por el Responsable de Calidad.
     */
    public function test_cadaModeloDiceQueLleva(): void
    {
        CargaAislada::requerir(RUTA_TPVFOX . '/modulos/mod_venta/funciones.php');

        $html = \htmlElegirTicketAlbaran(7);

        self::assertStringContainsString("imprimirTicketAlbaran(7, 'ticket')", $html);
        self::assertStringContainsString("imprimirTicketAlbaran(7, 'entrega')", $html);
        self::assertStringContainsString('Con precios, desglose de IVA y total, como el ticket de caja.', $html);
        self::assertStringContainsString('Solo los productos y las cantidades, sin precios: para acompañar la mercancía.', $html);
    }
}
