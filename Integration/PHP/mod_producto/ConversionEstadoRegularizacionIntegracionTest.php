<?php
/**
 * La base de las hojas de conteo y el estado de las regularizaciones en texto: la estructura que deja el
 * fichero de instalación, la conversión de las regularizaciones que ya había —las de 1 a «Activo» y las de
 * 2 a «Borrado»— sin tocar el resto de sus valores, y que la comprobación de existencias marca el producto
 * con una regularización aplicada y no el que solo tiene un conteo.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class ConversionEstadoRegularizacionIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private const FICHERO = RUTA_TPVFOX . '/BD/Update/install_update_v0.4.4.300.sql';

    private Siembra $siembra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siembra = new Siembra($this->db);
    }

    /** Una columna de una tabla, tal como la describe la base, o null si no existe. */
    private function columna(string $tabla, string $columna): ?array
    {
        $fila = $this->db->query(
            "SELECT COLUMN_TYPE AS tipo, IS_NULLABLE AS vacio, COLUMN_DEFAULT AS defecto FROM information_schema.COLUMNS"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$tabla}' AND COLUMN_NAME = '{$columna}'"
        )->fetch_assoc();
        return $fila ?: null;
    }

    /** Las sentencias del fichero de instalación que convierten datos: las que empiezan por UPDATE. */
    private function sentenciasDeConversion(): array
    {
        self::assertFileExists(self::FICHERO);
        $sentencias = [];
        foreach (explode(';', (string) file_get_contents(self::FICHERO)) as $sentencia) {
            $sinComentarios = trim((string) preg_replace('/^\s*--.*$/m', '', $sentencia));
            if (stripos($sinComentarios, 'UPDATE') === 0) {
                $sentencias[] = $sinComentarios;
            }
        }
        return $sentencias;
    }

    /** Una regularización con el estado que se indique, escrito tal cual, y su fila leída de la base. */
    private function regularizacionCon(string $estado): array
    {
        $idArticulo = $this->siembra->articulo('Conversión ' . $estado);
        $id = $this->siembra->regularizacion($idArticulo, '2026-03-01 10:00:00', -2);
        $this->db->query("UPDATE stocksRegularizacion SET estado = '{$estado}' WHERE id = {$id}");
        return $this->fila($id);
    }

    private function fila(int $id): array
    {
        return $this->db->query("SELECT * FROM stocksRegularizacion WHERE id = {$id}")->fetch_assoc();
    }

    /**
     * @comportamiento La base tiene la tabla de las hojas de conteo, con sus columnas; en la de
     *   regularizaciones, la hoja a la que pertenece cada fila y por qué se cuenta, las dos vacías si no
     *   se indican; las cantidades, la fecha y el usuario admiten vacío; y el estado es un texto, «Activo»
     *   si no se indica.
     */
    public function test_T1_laBaseTieneLaTablaDeHojasLasColumnasNuevasYElEstadoEnTexto(): void
    {
        foreach (['id', 'Fecha', 'idTienda', 'idUsuario', 'tipoConteo', 'idpedpro', 'fechaTurno', 'turno', 'estado', 'fechaModificacion', 'modify_by'] as $columna) {
            self::assertNotNull($this->columna('stocksRegularizaciont', $columna), 'stocksRegularizaciont.' . $columna);
        }
        self::assertSame('varchar(12)', $this->columna('stocksRegularizaciont', 'estado')['tipo']);

        foreach (['idstocksRegularizaciont', 'porQue', 'fechaRegularizacion', 'stockActual', 'stockModif', 'stockFinal', 'idUsuario'] as $columna) {
            $descripcion = $this->columna('stocksRegularizacion', $columna);
            self::assertNotNull($descripcion, 'stocksRegularizacion.' . $columna);
            self::assertSame('YES', $descripcion['vacio'], 'stocksRegularizacion.' . $columna);
        }

        $estado = $this->columna('stocksRegularizacion', 'estado');
        self::assertSame('varchar(12)', $estado['tipo']);
        self::assertSame('NO', $estado['vacio']);
        self::assertStringContainsString('Activo', (string) $estado['defecto']);
    }

    /**
     * @comportamiento Las regularizaciones que ya había conservan su estado al convertirlo: la de 1 pasa a
     *   «Activo» y la de 2 —un ajuste sin hoja que se dejó borrado— a «Anulado», con el resto de sus valores igual.
     *   Convertir otra vez no cambia nada.
     */
    public function test_T2_laConversionPasaElUnoAActivoYElDosABorradoYSePuedeRepetir(): void
    {
        $deUno = $this->regularizacionCon('1');
        $deDos = $this->regularizacionCon('2');
        $sentencias = $this->sentenciasDeConversion();
        self::assertNotEmpty($sentencias);

        foreach ([1, 2] as $vez) {
            foreach ($sentencias as $sentencia) {
                self::assertTrue($this->db->query($sentencia), $sentencia);
            }

            self::assertSame(array_merge($deUno, ['estado' => 'Activo']), $this->fila((int) $deUno['id']), "Vez {$vez}");
            self::assertSame(array_merge($deDos, ['estado' => 'Anulado']), $this->fila((int) $deDos['id']), "Vez {$vez}");
        }
    }

    /** @comportamiento Una regularización que no indica su estado queda «Activo», el valor de la constante. */
    public function test_T3_unaRegularizacionSinEstadoQuedaActiva(): void
    {
        $idArticulo = $this->siembra->articulo('Sin estado');
        $this->db->query("INSERT INTO stocksRegularizacion (idArticulo, idTienda, stockActual, stockModif, stockFinal, idUsuario)"
            . " VALUES ({$idArticulo}, {$this->siembra->tiendaPorDefecto()}, 5, -1, 4, {$this->siembra->usuarioPorDefecto()})");

        $fila = $this->fila((int) $this->db->insert_id);

        self::assertSame('Activo', $fila['estado']);
        self::assertSame(K_STOCKREGULARIZACION_ESTADO_ACTIVO, $fila['estado']);
        self::assertNull($fila['idstocksRegularizaciont']);
        self::assertNull($fila['porQue']);
    }

    /**
     * @comportamiento La comprobación de existencias marca el producto con una regularización «Activo» en
     *   el periodo —se le cambió el stock sin documento— y no el que solo tiene un conteo, contado o sin
     *   contar, ni el de una regularización borrada.
     */
    public function test_T4_laComprobacionVeLaRegularizacionActivaYNoLosConteos(): void
    {
        $this->incluirTPVFox('/modulos/mod_reorganizacion/clases/ClaseComprobacionStockConsulta.php');
        $activa = $this->regularizacionCon(K_STOCKREGULARIZACION_ESTADO_ACTIVO);
        $borrada = $this->regularizacionCon(K_STOCKREGULARIZACION_ESTADO_BORRADO);
        $contada = $this->regularizacionCon(K_STOCKREGULARIZACION_ESTADO_CONTADO);
        $sinContar = $this->regularizacionCon(K_STOCKREGULARIZACION_ESTADO_SIN_CONTAR);
        $ids = array_map('intval', array_column([$activa, $borrada, $contada, $sinContar], 'idArticulo'));

        $marcados = (new \ClaseComprobacionStockConsulta())->conRegularizacionEntre($ids, '2026-01-01', '2026-12-31');

        self::assertSame([(int) $activa['idArticulo']], array_map('intval', $marcados));
    }
}
