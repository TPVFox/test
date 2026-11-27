<?php
/**
 * El día como unidad del lote en la reconstrucción del ejercicio anterior: las recepciones de un mismo
 * día forman un solo lote, y dentro del día van primero las devoluciones a proveedor —salida del lote
 * anterior—, después las recepciones y después las ventas. Así el stock justificado no depende de en
 * cuántos albaranes llegó o se devolvió la mercancía de un día.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModReorganizacion\Comprobacion;

use PHPUnit\Framework\TestCase;

final class ComprobacionStockMinimoDiaTest extends TestCase
{
    private static function instancia(): \ClaseComprobacionStockMinimo
    {
        global $RutaServidor, $HostNombre, $URLCom;
        require_once RUTA_TPVFOX . '/modulos/mod_reorganizacion/clases/ClaseComprobacionStockMinimo.php';
        return new \ClaseComprobacionStockMinimo();
    }

    private function movimiento(string $fecha, float $delta, string $tipo): array
    {
        return ['fecha' => $fecha, 'delta' => $delta, 'tipo' => $tipo];
    }

    /**
     * @comportamiento Dos albaranes de entrada el mismo día dan el mismo stock justificado que uno solo
     *   con la suma: el día 1 entran 10; el día 5 entran 5 y 5 y se venden 8. Pasan 12.
     */
    public function test_T1_dosRecepcionesDelMismoDiaFormanUnSoloLote(): void
    {
        $comprobacion = self::instancia();

        $dosAlbaranes = $comprobacion->justificar([
            $this->movimiento('2025-12-01', 10.0, 'recepcion'),
            $this->movimiento('2025-12-05', 5.0, 'recepcion'),
            $this->movimiento('2025-12-05', 5.0, 'recepcion'),
            $this->movimiento('2025-12-05', -8.0, 'venta'),
        ], 'unidad');
        $unAlbaran = $comprobacion->justificar([
            $this->movimiento('2025-12-01', 10.0, 'recepcion'),
            $this->movimiento('2025-12-05', 10.0, 'recepcion'),
            $this->movimiento('2025-12-05', -8.0, 'venta'),
        ], 'unidad');

        self::assertSame(12.0, $dosAlbaranes['stockJustificado']);
        self::assertSame($unAlbaran['stockJustificado'], $dosAlbaranes['stockJustificado']);
    }

    /**
     * @comportamiento Una devolución a proveedor del mismo día que una entrega consta como salida del
     *   lote anterior: el día 1 entran 10; el día 5 llegan 3 y se devuelven 5. Pasan 8. La devolución
     *   se pasa después de la entrega a propósito: el orden dentro del día no lo decide la lista.
     */
    public function test_T2_laDevolucionDelMismoDiaQueUnaEntregaSaleDelLoteAnterior(): void
    {
        $resultado = self::instancia()->justificar([
            $this->movimiento('2025-12-01', 10.0, 'recepcion'),
            $this->movimiento('2025-12-05', 3.0, 'recepcion'),
            $this->movimiento('2025-12-05', -5.0, 'devolucion'),
        ], 'unidad');

        self::assertSame(8.0, $resultado['stockJustificado']);
    }

    /**
     * @comportamiento Una devolución el mismo día que la primera recepción del ejercicio no tiene lote
     *   anterior del que salir: no entra en ningún lote, como cualquier movimiento anterior a la
     *   primera recepción.
     */
    public function test_T3_laDevolucionDelDiaDeLaPrimeraRecepcionNoEntraEnNingunLote(): void
    {
        $resultado = self::instancia()->justificar([
            $this->movimiento('2025-12-05', 3.0, 'recepcion'),
            $this->movimiento('2025-12-05', -5.0, 'devolucion'),
            $this->movimiento('2025-12-05', -1.0, 'venta'),
        ], 'unidad');

        self::assertSame(2.0, $resultado['stockJustificado']);
    }
}
