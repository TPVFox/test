<?php
/**
 * La escritura por lotes de las tareas largas: cada lote, una transacción —o un punto de guardado si
 * ya hay una abierta—, con una pausa entre uno y otro; si una escritura falla, se deshace su lote.
 *
 * Las filas se escriben en una tabla temporal del caso.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\PrecargaInicial;

final class EscrituraPorLotesIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    protected function setUp(): void
    {
        parent::setUp();
        PrecargaInicial::hacer();
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/EscrituraPorLotes.php');
        // Una tabla temporal no confirma la transacción del caso al crearse
        $this->db->query('CREATE TEMPORARY TABLE lotes_de_prueba (id INT PRIMARY KEY)');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/EscrituraPorLotes.php
     *
     * @group esperado
     * @group lotes
     * @group alto
     *
     * @que-ocurre-hoy Las tareas escriben fila a fila, cada una confirmada por separado.
     * @que-deberia-ocurrir Que escriban por lotes y lleguen todas las filas.
     * @por-que-ocurre No hay escritura por lotes.
     * @como-deberia-funcionar Agrupar las escrituras en lotes del tamaño indicado.
     */
    public function test_T1_conLotesDeDosEscribeTodasLasFilas(): void
    {
        $escrito = $this->escribirPorLotes(range(1, 5), 0);

        self::assertTrue($escrito);
        self::assertSame([1, 2, 3, 4, 5], $this->filas());
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/EscrituraPorLotes.php
     *
     * @group esperado
     * @group lotes
     * @group alto
     *
     * @que-ocurre-hoy Un fallo de escritura de una tarea no se mira.
     * @que-deberia-ocurrir Que, si una escritura falla, se deshaga su lote, queden los anteriores y se
     *   sepa que falló.
     * @por-que-ocurre No hay escritura por lotes.
     * @como-deberia-funcionar Deshacer el lote en curso y devolver que falló.
     */
    public function test_T2_siFallaUnaEscrituraSeDeshaceSuLoteYQuedanLosAnteriores(): void
    {
        $escrito = $this->escribirPorLotes(range(1, 6), 5);

        self::assertFalse($escrito);
        self::assertSame([1, 2, 3, 4], $this->filas());
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_tareas_cron/clases/EscrituraPorLotes.php
     *
     * @group esperado
     * @group lotes
     * @group alto
     *
     * @que-ocurre-hoy No hay escritura por lotes.
     * @que-deberia-ocurrir Que, dentro de una transacción ya abierta, los lotes no la confirmen.
     * @por-que-ocurre No hay escritura por lotes.
     * @como-deberia-funcionar Un punto de guardado por lote cuando ya hay una transacción.
     */
    public function test_T3_dentroDeUnaTransaccionAbiertaNoLaConfirma(): void
    {
        $this->escribirPorLotes(range(1, 5), 0);

        self::assertSame('1', (string) $this->db->query('SELECT @@in_transaction')->fetch_row()[0]);
    }

    /**
     * Escribe las filas con lotes de dos, como lo hacen las tareas; la fila indicada falla.
     */
    private function escribirPorLotes(array $filas, int $falla): bool
    {
        $lotes = new \EscrituraPorLotes(2, 0);
        $bien = true;
        $lotes->empezar();
        foreach ($filas as $fila) {
            if ($bien) {
                $lotes->antesDeEscribir();
                $bien = $fila !== $falla && $this->insertar($fila);
                if ($bien) {
                    $lotes->escrita();
                }
            }
        }
        $lotes->terminar($bien);

        return $bien;
    }

    private function insertar(int $fila): bool
    {
        return $this->db->query('INSERT INTO lotes_de_prueba (id) VALUES (' . $fila . ')') === true;
    }

    /** @return list<int> */
    private function filas(): array
    {
        return array_map('intval', array_column($this->db->query('SELECT id FROM lotes_de_prueba ORDER BY id')->fetch_all(), 0));
    }
}
