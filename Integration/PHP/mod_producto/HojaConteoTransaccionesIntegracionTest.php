<?php
/**
 * Las transacciones de la hoja de conteo (`TQB/CC-2026-058`): un rechazo deshace lo escrito, cada escritura exige el
 * estado de la hoja aunque otra petición lo haya cambiado desde que se leyó, guardar dice qué líneas no guardó por
 * estar reservadas, y un fallo de la base da un aviso fijo y deja el detalle en el registro.
 *
 * La otra petición se simula con una hoja leída antes de que cambiara: la clase la lee igual, pero la base ya tiene la
 * nueva. Cada caso corre en un proceso aparte, dentro de una transacción que se deshace.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class HojaConteoTransaccionesIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private int $tienda;
    private int $usuario;
    private int $articulo;
    private \ClaseHojasConteo $hojas;
    private string $registro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseArticulosStocks.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
        $this->articulo = $this->siembra->articulo('Costilla', ['iva' => 10]);
        $this->siembra->existenciaRegistrada($this->articulo, 10.0);
        $this->hojas = new \ClaseHojasConteo();
        $this->registro = (string) tempnam(sys_get_temp_dir(), 'hojas');
        ini_set('error_log', $this->registro);
    }

    protected function tearDown(): void
    {
        unlink($this->registro);
        parent::tearDown();
    }

    /** Una hoja creada con el producto, con su incidencia. */
    private function hojaNueva(): int
    {
        $creada = $this->hojas->crear($this->tienda, $this->usuario, [$this->articulo]);
        self::assertTrue($creada['ok'] ?? false, json_encode($creada));

        return (int) $creada['id'];
    }

    private function pasos(int $hoja): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM modulo_incidencia WHERE num_incidencia = (SELECT idIncidencia FROM stocksRegularizaciont WHERE id = ' . $hoja . ')')->fetch_row()[0];
    }

    private function estado(int $hoja): string
    {
        return (string) $this->db->query("SELECT estado FROM stocksRegularizaciont WHERE id = {$hoja}")->fetch_row()[0];
    }

    /** La clase, con la hoja leída en el estado que tenía antes de que otra petición la cambiara. */
    private function conLaHojaLeidaEn(string $estado): \ClaseHojasConteo
    {
        $clase = new class extends \ClaseHojasConteo {
            public string $estadoLeido = '';

            public function hoja($id)
            {
                $fila = parent::hoja($id);
                if ($fila !== null) {
                    $fila['estado'] = $this->estadoLeido;
                }

                return $fila;
            }
        };
        $clase->estadoLeido = $estado;

        return $clase;
    }

    /** @comportamiento Un trabajo que escribe y después rechaza no deja nada escrito, y devuelve el rechazo. */
    public function test_unRechazoDeshaceLoEscrito(): void
    {
        $empezar = new \ReflectionMethod(\ClaseHojasConteo::class, 'empezarTransaccion');
        $terminar = new \ReflectionMethod(\ClaseHojasConteo::class, 'terminarTransaccion');

        $punto = $empezar->invoke($this->hojas);
        $this->db->query("INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES (NOW(), {$this->tienda}, {$this->usuario}, 'Rechazada', 'En creación')");
        $respuesta = $terminar->invoke($this->hojas, $punto, ['ok' => false, 'motivo' => 'No vale.']);

        self::assertSame(['ok' => false, 'motivo' => 'No vale.'], $respuesta);
        self::assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM stocksRegularizaciont WHERE tipoConteo = 'Rechazada'")->fetch_row()[0]);
    }

    /** @comportamiento Anular una hoja que otra petición ya anuló se rechaza y no anota otro paso en su incidencia. */
    public function test_anularUnaHojaYaAnuladaSeRechazaSinOtroPaso(): void
    {
        $hoja = $this->hojaNueva();
        self::assertTrue($this->hojas->anular($hoja, $this->usuario)['ok'] ?? false);
        $pasos = $this->pasos($hoja);

        $respuesta = $this->conLaHojaLeidaEn('En creación')->anular($hoja, $this->usuario);

        self::assertFalse($respuesta['ok'] ?? true, json_encode($respuesta));
        self::assertSame($pasos, $this->pasos($hoja));
        self::assertSame('Anulada', $this->estado($hoja));
    }

    /** @comportamiento Deshacer una anulación que otra petición ya deshizo se rechaza y no anota otro paso. */
    public function test_deshacerUnaAnulacionYaDeshechaNoAnotaElPaso(): void
    {
        $hoja = $this->hojaNueva();
        $this->hojas->anular($hoja, $this->usuario);
        self::assertTrue($this->hojas->deshacerAnulacion($hoja, 'Fue sin querer', $this->usuario)['ok'] ?? false);
        $pasos = $this->pasos($hoja);

        $respuesta = $this->conLaHojaLeidaEn('Anulada')->deshacerAnulacion($hoja, 'Otra vez', $this->usuario);

        self::assertFalse($respuesta['ok'] ?? true, json_encode($respuesta));
        self::assertSame($pasos, $this->pasos($hoja));
    }

    /** @comportamiento Terminar una hoja que otra petición ya anuló se rechaza y la hoja sigue anulada. */
    public function test_terminarUnaHojaYaAnuladaSeRechaza(): void
    {
        $hoja = $this->hojaNueva();
        $this->hojas->empezar($hoja, $this->tienda, $this->usuario);
        $linea = (int) $this->db->query("SELECT id FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja}")->fetch_row()[0];
        $this->hojas->guardar($hoja, '', [$linea => '8'], $this->usuario);
        $this->db->query("UPDATE stocksRegularizaciont SET fechaFinal = fechaInicio WHERE id = {$hoja}");
        $this->hojas->anular($hoja, $this->usuario);

        $respuesta = $this->conLaHojaLeidaEn('En conteo')->terminar($hoja, $this->usuario);

        self::assertFalse($respuesta['ok'] ?? true, json_encode($respuesta));
        self::assertSame('Anulada', $this->estado($hoja));
        self::assertSame('Sin contar', (string) $this->db->query("SELECT estado FROM stocksRegularizacion WHERE id = {$linea}")->fetch_row()[0]);
    }

    /** @comportamiento Guardar dice qué líneas no guardó porque otra persona las está contando, y guarda las demás. */
    public function test_guardarDiceLasLineasReservadasQueNoGuardo(): void
    {
        $otro = $this->siembra->articulo('Lomo', ['iva' => 10]);
        $creada = $this->hojas->crear($this->tienda, $this->usuario, [$this->articulo, $otro]);
        $hoja = (int) $creada['id'];
        $this->hojas->empezar($hoja, $this->tienda, $this->usuario);
        [$libre, $reservada] = array_map('intval', array_column($this->db->query("SELECT id FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja} ORDER BY id")->fetch_all(), 0));
        $otraPersona = $this->usuario + 1;
        $this->db->query("UPDATE stocksRegularizacion SET idUsuarioCuenta = {$otraPersona}, cuentaDesde = NOW() WHERE id = {$reservada}");

        $respuesta = $this->hojas->guardar($hoja, '', [$libre => '8', $reservada => '3'], $this->usuario);

        self::assertSame(['ok' => true, 'reservadas' => [$reservada]], $respuesta);
        self::assertSame('8', rtrim(rtrim((string) $this->db->query("SELECT stockFinal FROM stocksRegularizacion WHERE id = {$libre}")->fetch_row()[0], '0'), '.'));
        self::assertNull($this->db->query("SELECT stockFinal FROM stocksRegularizacion WHERE id = {$reservada}")->fetch_row()[0]);
    }

    /** @comportamiento Un fallo de la base al escribir da un aviso fijo, sin el texto de la base, y el detalle queda en el registro. */
    public function test_unFalloDeLaBaseDaUnAvisoFijoYQuedaEnElRegistro(): void
    {
        $hoja = $this->hojaNueva();
        $linea = (int) $this->db->query("SELECT id FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja}")->fetch_row()[0];
        $clase = new class extends \ClaseHojasConteo {
            protected function consultaDML($sql, $params = [])
            {
                if (str_starts_with($sql, 'UPDATE stocksRegularizacion SET estado')) {
                    throw new \mysqli_sql_exception('Lock wait timeout exceeded');
                }

                return parent::consultaDML($sql, $params);
            }
        };

        $respuesta = $clase->quitar($hoja, $linea, $this->usuario);

        self::assertSame(['ok' => false, 'motivo' => 'No se pudo guardar la hoja de conteo.'], $respuesta);
        self::assertStringContainsString('Lock wait timeout exceeded', (string) file_get_contents($this->registro));
        self::assertSame('Sin contar', (string) $this->db->query("SELECT estado FROM stocksRegularizacion WHERE id = {$linea}")->fetch_row()[0]);
    }

    /** @comportamiento Un fallo de la base al guardar la configuración da su aviso fijo y el detalle queda en el registro. */
    public function test_unFalloAlGuardarLaConfiguracionQuedaEnElRegistro(): void
    {
        $clase = new class extends \ClaseHojasConteo {
            protected function consultaDML($sql, $params = [])
            {
                if (str_contains($sql, 'modulos_configuracion')) {
                    return parent::consultaDML('UPDATE tabla_que_no_existe_en_la_prueba SET campo = 1');
                }

                return parent::consultaDML($sql, $params);
            }
        };

        $respuesta = $clase->guardarConfiguracionConteo(['reserva_conteo_minutos' => '15']);

        self::assertSame(['ok' => false, 'error' => 'No se pudo guardar la configuración.'], $respuesta);
        self::assertStringContainsString('tabla_que_no_existe_en_la_prueba', (string) file_get_contents($this->registro));
    }
}
