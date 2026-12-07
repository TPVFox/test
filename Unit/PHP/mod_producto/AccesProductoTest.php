<?php

/**
 * Los permisos que declara `modulos/mod_producto/acces.xml`: cada acción declarada la consulta alguna pantalla o
 * petición; una que nada consulta saldría en Permisos sin hacer nada.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModProducto;

use PHPUnit\Framework\TestCase;

final class AccesProductoTest extends TestCase
{
    /** @comportamiento La vista de las hojas de conteo declara solo «Configurar»: «Borrar ajustes antiguos» no la consultaba nada (`TQB/CC-2026-057`). */
    public function test_laListaDeHojasDeclaraSoloConfigurar(): void
    {
        $xml = simplexml_load_file(RUTA_TPVFOX . '/modulos/mod_producto/acces.xml');
        $vistas = $xml->xpath("vista[@nombre='ListaArticulosRegularizacion.php']");

        self::assertCount(1, $vistas);
        $acciones = array_map(static fn (\SimpleXMLElement $accion): string => (string) $accion['nombre'], $vistas[0]->xpath('accion'));
        self::assertSame(['Configurar'], $acciones);
    }
}
