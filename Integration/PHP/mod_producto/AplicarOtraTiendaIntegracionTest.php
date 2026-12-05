<?php

/**
 * Aplicar un conteo solo en la tienda de su hoja (`TQB/CC-2026-016`): una línea de una hoja de otra tienda no se aplica
 * con la tienda de la sesión, ni suelta ni dentro de una hoja entera; la de la propia tienda sigue aplicándose.
 *
 * Cada caso corre dentro de una transacción que se deshace al terminar.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class AplicarOtraTiendaIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private int $tienda;
    private int $otraTienda;
    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseArticulosStocks.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->otraTienda = $this->siembra->tiendaConId($this->tienda + 500, '2026', 'web');
        $this->usuario = $this->siembra->usuarioPorDefecto();
    }

    /** @return array{linea: int, hoja: int, articulo: int} Una hoja contada de esa tienda con un producto: 3 donde el programa tenía 5. */
    private function hojaContadaDe(int $tienda): array
    {
        $a = $this->siembra->articulo('Kiwi');
        $this->siembra->existenciaRegistrada($a, 5.0, $tienda);
        $this->db->query("INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES (NOW(), {$tienda}, {$this->usuario}, 'A mano', 'Contada')");
        $hoja = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, estado) VALUES ({$hoja}, {$a}, {$tienda}, 5, 3, 'Contado')");

        return ['linea' => (int) $this->db->insert_id, 'hoja' => $hoja, 'articulo' => $a];
    }

    private function aplicados(int $articulo): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idArticulo = {$articulo} AND idstocksRegularizaciont IS NULL")->fetch_row()[0];
    }

    private function stock(int $articulo, int $tienda): float
    {
        return (float) $this->db->query("SELECT stockOn FROM articulosStocks WHERE idArticulo = {$articulo} AND idTienda = {$tienda}")->fetch_row()[0];
    }

    /** @comportamiento Una línea de una hoja de otra tienda no se aplica con la tienda de la sesión: ni aplicado ni stock tocados. */
    public function test_unaLineaDeOtraTiendaNoSeAplica(): void
    {
        $h = $this->hojaContadaDe($this->otraTienda);

        $respuesta = (new \ClaseHojasConteo())->aplicar($h['linea'], 'Directo', $this->tienda, $this->usuario);

        self::assertFalse($respuesta['ok'] ?? true, json_encode($respuesta));
        self::assertStringContainsString('otra tienda', (string) ($respuesta['motivo'] ?? ''));
        self::assertSame(0, $this->aplicados($h['articulo']));
        self::assertSame(5.0, $this->stock($h['articulo'], $this->otraTienda));
    }

    /** @comportamiento Una hoja entera de otra tienda tampoco se aplica con la tienda de la sesión. */
    public function test_unaHojaEnteraDeOtraTiendaNoSeAplica(): void
    {
        $h = $this->hojaContadaDe($this->otraTienda);

        $respuesta = (new \ClaseHojasConteo())->aplicarHoja($h['hoja'], 'Directo', $this->tienda, $this->usuario);

        self::assertSame(0, $this->aplicados($h['articulo']));
        self::assertSame(5.0, $this->stock($h['articulo'], $this->otraTienda));
        self::assertNotSame('', json_encode($respuesta));
    }

    /** @comportamiento La línea de la propia tienda se aplica como siempre. */
    public function test_laLineaDeLaPropiaTiendaSigueAplicandose(): void
    {
        $h = $this->hojaContadaDe($this->tienda);

        $respuesta = (new \ClaseHojasConteo())->aplicar($h['linea'], 'Directo', $this->tienda, $this->usuario);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame(1, $this->aplicados($h['articulo']));
    }
}
