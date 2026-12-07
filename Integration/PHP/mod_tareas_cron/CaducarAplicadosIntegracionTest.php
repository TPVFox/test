<?php
/**
 * La tarea «Caducar aplicados» (`TQB/CC-2026-045`): anula entero cada aplicado abierto cuya incidencia tiene más días
 * que el plazo, devuelve el stock y deja la incidencia abierta con el texto de la tarea, firmado por quien la activó y
 * sin cambiar su responsable. No toca los que están dentro del plazo, documentados, anulados o en un albarán temporal.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModTareasCron;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\PrecargaInicial;
use TPVFox\Test\Siembra\EscenarioTareasCron;
use TPVFox\Test\Siembra\Siembra;

final class CaducarAplicadosIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private const TEXTO = 'Caducó a los {días} días sin averiguar qué pasó. Se anuló el aplicado nº {aplicado} del producto «{producto}» ({diferencia}, del conteo de la hoja nº {hoja} del {fecha}): el stock vuelve a como estaba antes de aplicarlo. Para decidir: vuelve a contar el producto (Reconteo en la lista de hojas), compara en su mayor el conteo de la hoja nº {hoja} con el nuevo y aplica el que corresponda desde su hoja. El conteo de la hoja nº {hoja} se puede volver a aplicar.';

    private EscenarioTareasCron $tareas;
    private int $tienda;
    private int $aplicador;
    private int $activador;
    private int $siguienteIncidencia = 910001;

    protected function setUp(): void
    {
        parent::setUp();
        PrecargaInicial::hacer();
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/TareasCron.php');
        $this->incluirTPVFox('/modulos/mod_tareas_cron/clases/CTareasCron.php');
        $siembra = new Siembra($this->db);
        $this->tienda = $siembra->tiendaPorDefecto();
        $this->tareas = new EscenarioTareasCron($this->db);
        $this->tareas->soloLasDelCaso();
        $this->aplicador = $this->tareas->usuario('Quien aplicó');
        $this->activador = $this->tareas->usuario('Quien activó la tarea');
    }

    /** @comportamiento La tarea sale entre las disponibles con sus días (28) y su texto predefinido. */
    public function test_laTareaSaleEntreLasDisponiblesConSusCampos(): void
    {
        $disponibles = (new \CTareasCron())->tareasDisponibles();

        self::assertArrayHasKey('CaducarAplicadosTarea', $disponibles);
        $campos = array_column($disponibles['CaducarAplicadosTarea']['campos'], null, 'nombre');
        self::assertSame(['dias', 'texto'], array_keys($campos));
        self::assertSame(28, $campos['dias']['defecto']);
        self::assertSame(self::TEXTO, $campos['texto']['defecto']);
    }

    /** @comportamiento El texto se edita en un cuadro de varias líneas: no cabe en una. */
    public function test_elTextoSeEditaEnVariasLineas(): void
    {
        $disponibles = (new \CTareasCron())->tareasDisponibles();

        $campos = array_column($disponibles['CaducarAplicadosTarea']['campos'], null, 'nombre');
        self::assertSame('textolargo', $campos['texto']['tipo']);
    }

    /**
     * @comportamiento Un aplicado abierto con la incidencia más vieja que el plazo se anula: el stock vuelve atrás y la
     *   incidencia sigue abierta, con su responsable, y el texto relleno como paso de quien activó la tarea.
     */
    public function test_anulaElAplicadoCaducadoYDejaLaIncidenciaAbierta(): void
    {
        $caso = $this->aplicado('Kiwi', 'Activo', 30);
        $tarea = $this->tarea(['dias' => 28, 'texto' => self::TEXTO]);

        $this->ejecutar($tarea);

        self::assertSame(['Anulado', '-2.000000'], $this->estadoYAnulado($caso['aplicado']));
        self::assertSame(5.0, $this->stock($caso['producto']));
        $incidencia = $this->db->query('SELECT estado, id_responsable FROM modulo_incidenciat WHERE id = ' . $caso['incidencia'])->fetch_row();
        self::assertSame(['Abierta', (string) $this->aplicador], $incidencia);
        $paso = $this->db->query('SELECT mensaje, id_usuario FROM modulo_incidencia WHERE num_incidencia = ' . $caso['incidencia'] . ' ORDER BY id DESC LIMIT 1')->fetch_row();
        $esperado = strtr(self::TEXTO, ['{días}' => '28', '{aplicado}' => (string) $caso['aplicado'], '{producto}' => 'Kiwi',
            '{diferencia}' => 'Faltan 2', '{hoja}' => (string) $caso['hoja'], '{fecha}' => '08/11/2026']);
        self::assertSame([$esperado, (string) $this->activador], $paso);
    }

    /** @comportamiento No toca los aplicados dentro del plazo, documentados, anulados ni los que están en un albarán temporal. */
    public function test_noTocaLosQueNoHanCaducadoNiLosCerradosNiLosDeUnTemporal(): void
    {
        $dentro = $this->aplicado('Pera', 'Activo', 20);
        $documentado = $this->aplicado('Higo', 'Documentado', 30);
        $anulado = $this->aplicado('Lima', 'Anulado', 30);
        $enTemporal = $this->aplicado('Mango', 'Activo', 30, true);
        $tarea = $this->tarea(['dias' => 28, 'texto' => self::TEXTO]);
        $diario = $this->tareas->ultimaEntradaDelDiario();

        $this->ejecutar($tarea);

        self::assertSame('Activo', $this->estadoYAnulado($dentro['aplicado'])[0]);
        self::assertSame('Documentado', $this->estadoYAnulado($documentado['aplicado'])[0]);
        self::assertSame(['Anulado', '-2.000000'], $this->estadoYAnulado($anulado['aplicado']));
        self::assertSame('Activo', $this->estadoYAnulado($enTemporal['aplicado'])[0]);
        foreach ([$dentro, $documentado, $enTemporal] as $caso) {
            self::assertSame(3.0, $this->stock($caso['producto']));
        }
        $entradas = implode("\n", array_column($this->tareas->diarioDesde($diario), 'descripcion'));
        self::assertStringContainsString('aplicado nº ' . $enTemporal['aplicado'], $entradas);
    }

    /**
     * TQB/CC-2026-050.
     *
     * @comportamiento Un aplicado cuyo temporal se borró, o al que le quitaron la línea, recibe el paso «ya no lo tiene» y
     *   deja de apuntar al temporal; dentro del plazo sigue abierto.
     */
    public function test_elTemporalBorradoOSinLaLineaLoAnotaYLoSuelta(): void
    {
        $borrado = $this->aplicado('Kiwi', 'Activo', 5, true);
        $sinLinea = $this->aplicado('Pera', 'Activo', 5, true);
        $temporalBorrado = $this->temporalDe($borrado['aplicado']);
        $temporalSinLinea = $this->temporalDe($sinLinea['aplicado']);
        $this->db->query("DELETE FROM albcliltemporales WHERE id = {$temporalBorrado}");
        $this->db->query("UPDATE albcliltemporales SET Productos = REPLACE(Productos, '\"estadoLinea\":\"Activo\"', '\"estadoLinea\":\"Eliminado\"') WHERE id = {$temporalSinLinea}");
        $tarea = $this->tarea(['dias' => 28, 'texto' => self::TEXTO]);

        $this->ejecutar($tarea);

        foreach ([[$borrado, $temporalBorrado], [$sinLinea, $temporalSinLinea]] as [$caso, $temporal]) {
            self::assertSame('Activo', $this->estadoYAnulado($caso['aplicado'])[0]);
            self::assertSame(0, $this->temporalDe($caso['aplicado']));
            self::assertSame([['El albarán temporal nº ' . $temporal . ' ya no lo tiene: el aplicado vuelve a estar sin explicar.', (string) $this->activador]],
                $this->pasosDe($caso['incidencia'], 'El albarán temporal nº%'));
            self::assertSame('Abierta', $this->db->query('SELECT estado FROM modulo_incidenciat WHERE id = ' . $caso['incidencia'])->fetch_row()[0]);
        }
    }

    /**
     * TQB/CC-2026-050.
     *
     * @comportamiento Con su temporal borrado y pasado el plazo, en la misma ejecución recibe el paso del temporal y caduca.
     */
    public function test_elTemporalBorradoYPasadoElPlazoCaducaEnLaMismaEjecucion(): void
    {
        $caso = $this->aplicado('Kiwi', 'Activo', 30, true);
        $this->db->query('DELETE FROM albcliltemporales WHERE id = ' . $this->temporalDe($caso['aplicado']));
        $tarea = $this->tarea(['dias' => 28, 'texto' => self::TEXTO]);

        $this->ejecutar($tarea);

        self::assertSame('Anulado', $this->estadoYAnulado($caso['aplicado'])[0]);
        $pasos = array_column($this->pasosDe($caso['incidencia'], '%'), 0);
        self::assertStringStartsWith('El albarán temporal nº', $pasos[count($pasos) - 2]);
        self::assertStringStartsWith('Caducó a los 28 días', $pasos[count($pasos) - 1]);
    }

    /**
     * TQB/CC-2026-050.
     *
     * @comportamiento Un aplicado que pasó el plazo y sigue en su temporal no se anula: su incidencia recibe una sola vez
     *   «No se anuló: está en el albarán temporal…», aunque la tarea corra dos veces.
     */
    public function test_elTemporalOlvidadoLoAnotaUnaSolaVez(): void
    {
        $caso = $this->aplicado('Mango', 'Activo', 30, true);
        $temporal = $this->temporalDe($caso['aplicado']);
        $tarea = $this->tarea(['dias' => 28, 'texto' => self::TEXTO]);

        $this->ejecutar($tarea);
        $this->ejecutar($tarea);

        self::assertSame('Activo', $this->estadoYAnulado($caso['aplicado'])[0]);
        self::assertSame([['No se anuló: está en el albarán temporal nº ' . $temporal . ' de ventas, sin guardar.', (string) $this->activador]],
            $this->pasosDe($caso['incidencia'], 'No se anuló%'));
    }

    private function temporalDe(int $aplicado): int
    {
        return (int) $this->db->query('SELECT idTemporal FROM stocksRegularizacion WHERE id = ' . $aplicado)->fetch_row()[0];
    }

    /** @return list<array{0:string, 1:string}> Los pasos de la incidencia cuyo mensaje cumple el patrón, en orden, con quién firma. */
    private function pasosDe(int $incidencia, string $patron): array
    {
        $patron = $this->db->real_escape_string($patron);
        return $this->db->query("SELECT mensaje, id_usuario FROM modulo_incidencia WHERE num_incidencia = {$incidencia} AND mensaje LIKE '{$patron}' ORDER BY id")->fetch_all();
    }

    /** @comportamiento Sin unos días válidos la tarea queda en error y no anula nada. */
    public function test_sinDiasValidosQuedaEnErrorSinAnularNada(): void
    {
        $caso = $this->aplicado('Kiwi', 'Activo', 30);
        $tarea = $this->tarea(['dias' => 0, 'texto' => self::TEXTO]);

        $resultado = $this->lanzar($tarea);

        self::assertSame('error', $resultado['resultado']);
        self::assertSame('Activo', $this->estadoYAnulado($caso['aplicado'])[0]);
        self::assertSame(3.0, $this->stock($caso['producto']));
    }

    /**
     * Un producto con 3 en el programa, contado en una hoja contada (faltan 2, contado el 08/11/2026), y su aplicado de
     * -2 en el estado indicado, con su incidencia abierta hace los días indicados a nombre de quien aplicó; si se pide,
     * en un albarán temporal de ventas.
     *
     * @return array{producto:int, hoja:int, aplicado:int, incidencia:int}
     */
    private function aplicado(string $nombre, string $estado, int $diasIncidencia, bool $enTemporal = false, ?int $diasAplicado = null): array
    {
        $this->db->query("INSERT INTO articulos (articulo_name, estado, fecha_creado, ultimoCoste, iva, beneficio, tipo) VALUES ('{$nombre}', 'Activo', '2026-01-01', 1, 21, 0, 'unidad')");
        $producto = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO articulosStocks (idArticulo, idTienda, stockOn, stockMin, stockMax) VALUES ({$producto}, {$this->tienda}, 3, 0, 0)");
        $this->db->query("INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado, fechaInicio, fechaFinal) VALUES ('2026-11-08 09:00:00', {$this->tienda}, {$this->aplicador}, 'A mano', 'Contada', '2026-11-08 09:00:00', '2026-11-08 10:00:00')");
        $hoja = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, stockModif, fechaRegularizacion, estado) VALUES ({$hoja}, {$producto}, {$this->tienda}, 5, 3, -2, '2026-11-08 10:00:00', 'Contado')");
        $conteo = (int) $this->db->insert_id;
        $incidencia = $this->siguienteIncidencia++;
        $this->db->query("INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES ({$incidencia}, 'Abierta', {$this->aplicador}, {$this->aplicador}, NOW() - INTERVAL {$diasIncidencia} DAY, 'mod_producto', NOW())");
        $this->db->query("INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado) VALUES ({$incidencia}, NOW() - INTERVAL {$diasIncidencia} DAY, {$this->aplicador}, 'mod_producto', 'Averiguar la diferencia', '{}', 'Abierta')");
        $temporal = 'NULL';
        $tipo = 'NULL';
        if ($enTemporal) {
            $this->db->query("INSERT INTO albcliltemporales (idTienda, idUsuario, fechaInicio, Fecha, idCliente, total, Productos, Pedidos) VALUES ({$this->tienda}, {$this->aplicador}, NOW(), NOW(), 1, 0, '[{\"idArticulo\":\"{$producto}\",\"estadoLinea\":\"Activo\",\"deConteo\":1}]', '[]')");
            $temporal = (string) $this->db->insert_id;
            $tipo = "'V'";
        }
        $anulado = $estado === 'Anulado' ? -2 : 0;
        // Sin $diasAplicado, el aplicado nace con su incidencia; con él, es uno vuelto a aplicar (TQB/CC-2026-047)
        $diasDelAplicado = $diasAplicado ?? $diasIncidencia;
        $this->db->query("INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, anulado, idUsuario, estado, origen, idConteo, idIncidencia, idTemporal, tipoTemporal)"
            . " VALUES ({$producto}, {$this->tienda}, NOW() - INTERVAL {$diasDelAplicado} DAY, 5, -2, 3, {$anulado}, {$this->aplicador}, '{$estado}', 'Directo', {$conteo}, {$incidencia}, {$temporal}, {$tipo})");

        return ['producto' => $producto, 'hoja' => $hoja, 'aplicado' => (int) $this->db->insert_id, 'incidencia' => $incidencia];
    }

    /**
     * TQB/CC-2026-047.
     *
     * @comportamiento El plazo cuenta desde que se aplicó: un aplicado vuelto a aplicar hace 2 días sobre una incidencia de
     *   40 días no caduca; uno de 30 días con su incidencia de 40, sí.
     */
    public function test_elPlazoCuentaDesdeQueSeAplico(): void
    {
        $reciente = $this->aplicado('Kiwi', 'Activo', 40, false, 2);
        $viejo = $this->aplicado('Pera', 'Activo', 40, false, 30);

        $tarea = $this->tarea(['dias' => 28, 'texto' => self::TEXTO]);

        $this->ejecutar($tarea);

        self::assertSame('Activo', $this->estadoYAnulado($reciente['aplicado'])[0]);
        self::assertSame('Anulado', $this->estadoYAnulado($viejo['aplicado'])[0]);
    }

    /** Una tarea «Caducar aplicados» activa, con sus valores, activada por quien activa. */
    private function tarea(array $parametros): int
    {
        $json = json_encode($parametros, JSON_UNESCAPED_UNICODE);
        $inicio = date('Y-m-d', strtotime('-30 days'));
        $alta = $this->db->prepare(
            "INSERT INTO tareas_cron (nombre, cantidad_periodo, tipo_periodo, nombre_clase, inicio_ejecucion, estado, parametros, id_usuario_activa, fecha_activacion)"
            . " VALUES ('Caducar aplicados', 1, 3, 'CaducarAplicadosTarea', ?, 1, ?, ?, NOW() - INTERVAL 30 DAY)"
        );
        $alta->bind_param('ssi', $inicio, $json, $this->activador);
        $alta->execute();

        return (int) $this->db->insert_id;
    }

    /** Lanza la tarea como el planificador. */
    private function lanzar(int $id): array
    {
        $tareaCron = new \MTareasCron();

        return (new \TareasCron(RUTA_TPVFOX))->lanzar($tareaCron, $tareaCron->leer($id),
            RUTA_TPVFOX . '/modulos/mod_tareas_cron/tareas/CaducarAplicadosTarea.php', \MTareasCron::ESTADO_ACTIVO, date('Y-m-d H:i:s'));
    }

    private function ejecutar(int $id): void
    {
        $resultado = $this->lanzar($id);
        self::assertSame('ok', $resultado['resultado'], 'La tarea termina bien: ' . $resultado['mensaje']);
    }

    /** @return array{0:string, 1:string} */
    private function estadoYAnulado(int $aplicado): array
    {
        return $this->db->query('SELECT estado, anulado FROM stocksRegularizacion WHERE id = ' . $aplicado)->fetch_row();
    }

    private function stock(int $producto): float
    {
        return (float) $this->db->query('SELECT stockOn FROM articulosStocks WHERE idArticulo = ' . $producto . ' AND idTienda = ' . $this->tienda)->fetch_row()[0];
    }
}
