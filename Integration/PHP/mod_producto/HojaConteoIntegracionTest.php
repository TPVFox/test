<?php
/**
 * La hoja de conteo de `mod_producto`, como un documento: se crea con los productos seleccionados en el
 * listado, se quitan productos mientras está en creación, «Empezar conteo» guarda la hora y el stock que
 * tiene el programa de cada producto, se rellena lo contado y la hora de fin, y al darla por terminada cada
 * producto contado lleva su diferencia y los datos quedan fijos. Contar no cambia el stock del programa.
 * Cada orden pide sesión y su acción, y el estado de la hoja decide cuáles se atienden.
 *
 * Cada petición corre en un PHP aparte, dentro de una transacción que se deshace al terminar.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class HojaConteoIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private int $idTienda;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->idTienda = $siembra->tiendaPorDefecto();
    }

    /** Un producto con su stock en la tienda de la sesión. */
    private function producto(string $nombre, float $stock): array
    {
        return [
            "INSERT INTO articulos (articulo_name, estado, fecha_creado, ultimoCoste, iva, beneficio, tipo) VALUES ('{$nombre}', 'Activo', '2026-01-01', 1, 21, 0, 'unidad')",
            "INSERT INTO articulosStocks (idArticulo, idTienda, stockOn, stockMin, stockMax) VALUES (:pN, :tienda, {$stock}, 0, 0)",
        ];
    }

    /** Una hoja ya creada con los productos indicados, en el estado indicado. */
    private function hoja(string $estado, array $productos, array $lineas = []): array
    {
        $sql = ["INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES ('2026-11-27 09:00:00', :tienda, :usuario, 'A mano', '{$estado}')"];
        foreach ($productos as $i => $producto) {
            $datos = $lineas[$i] ?? [];
            $stockActual = $datos['stockActual'] ?? 'NULL';
            $stockFinal = $datos['stockFinal'] ?? 'NULL';
            $estadoLinea = $datos['estado'] ?? 'Sin contar';
            $sql[] = "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, estado) VALUES (:h, {$producto}, :tienda, {$stockActual}, {$stockFinal}, '{$estadoLinea}')";
        }
        return $sql;
    }

    /** @comportamiento Crear la hoja con la selección la deja en creación, con cada producto una vez y sin contar. */
    public function test_crearLaHojaConLosSeleccionadosCadaUnoUnaVez(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'crearHojaConteo'], [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3)], true, [':p1', ':p2', ':p1'], [
            'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = (SELECT MAX(id) FROM stocksRegularizaciont)',
            'tipo' => 'SELECT tipoConteo FROM stocksRegularizaciont WHERE id = (SELECT MAX(id) FROM stocksRegularizaciont)',
            'lineas' => 'SELECT COUNT(*) FROM stocksRegularizacion WHERE idstocksRegularizaciont = (SELECT MAX(id) FROM stocksRegularizaciont)',
            'sinContar' => "SELECT COUNT(*) FROM stocksRegularizacion WHERE idstocksRegularizaciont = (SELECT MAX(id) FROM stocksRegularizaciont) AND estado = 'Sin contar' AND stockActual IS NULL AND stockFinal IS NULL",
        ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores']);
        self::assertSame('En creación', $peticion['consultas']['estado']);
        self::assertSame('A mano', $peticion['consultas']['tipo']);
        self::assertSame('2', $peticion['consultas']['lineas']);
        self::assertSame('2', $peticion['consultas']['sinContar']);
    }

    /** @comportamiento Sin productos seleccionados, la hoja no se crea. */
    public function test_sinSeleccionNoSeCreaLaHoja(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'crearHojaConteo'], [], true, [], [
            'hojas' => 'SELECT COUNT(*) FROM stocksRegularizaciont',
        ]);

        self::assertFalse($peticion['respuesta']['ok'] ?? null);
        self::assertSame($this->hojasAntes(), $peticion['consultas']['hojas']);
    }

    /** @comportamiento En creación, quitar un producto lo deja borrado y la fila sigue; en conteo, se rechaza. */
    public function test_quitarUnProductoEnCreacionLoBorraYEnConteoNo(): void
    {
        $enCreacion = $this->ejecutar(['pulsado' => 'quitarProductoHojaConteo', 'id' => ':h', 'idLinea' => ':l1'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])], true, [], [
                'estado' => 'SELECT estado FROM stocksRegularizacion WHERE id = :l1',
            ]);
        $enConteo = $this->ejecutar(['pulsado' => 'quitarProductoHojaConteo', 'id' => ':h', 'idLinea' => ':l1'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'])], true, [], [
                'estado' => 'SELECT estado FROM stocksRegularizacion WHERE id = :l1',
            ]);

        self::assertTrue($enCreacion['respuesta']['ok'] ?? null, $enCreacion['errores']);
        self::assertSame('Borrado', $enCreacion['consultas']['estado']);
        self::assertFalse($enConteo['respuesta']['ok'] ?? null);
        self::assertSame('Sin contar', $enConteo['consultas']['estado']);
    }

    /**
     * @comportamiento Empezar el conteo guarda la hora de inicio y el stock que tiene el programa de cada
     *   producto en ese momento, y pasa la hoja a conteo; los productos quitados no se tocan.
     */
    public function test_empezarGuardaLaHoraYElStockDeCadaProducto(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'empezarHojaConteo', 'id' => ':h'],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3.5), ...$this->producto('Higo', 9),
                ...$this->hoja('En creación', [':p1', ':p2', ':p3'], [2 => ['estado' => 'Borrado']])], true, [], [
                'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
                'inicio' => 'SELECT fechaInicio IS NOT NULL FROM stocksRegularizaciont WHERE id = :h',
                'kiwi' => 'SELECT stockActual FROM stocksRegularizacion WHERE id = :l1',
                'pera' => 'SELECT stockActual FROM stocksRegularizacion WHERE id = :l2',
                'higo' => 'SELECT stockActual FROM stocksRegularizacion WHERE id = :l3',
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores']);
        self::assertSame('En conteo', $peticion['consultas']['estado']);
        self::assertSame('1', $peticion['consultas']['inicio']);
        self::assertSame(5.0, (float) $peticion['consultas']['kiwi']);
        self::assertSame(3.5, (float) $peticion['consultas']['pera']);
        self::assertNull($peticion['consultas']['higo']);
    }

    /**
     * TQB/CC-2026-049.
     *
     * @comportamiento Empezar el conteo, que ya solo hace imprimir, deja en la incidencia de la hoja «Conteo empezado al
     *   imprimir la hoja.», firmado por quien imprime, sin cambiar su estado ni su responsable.
     */
    public function test_empezarAlImprimirLoAnotaEnLaIncidenciaDeLaHoja(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'empezarHojaConteo', 'id' => ':h'], [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1']),
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (900091, 'En espera', NULL, :usuario, NOW(), 'mod_producto', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES (900091, NOW(), :usuario, 'mod_producto', 'hoja', :h, 'Contar', '{}', 'En espera')",
            'UPDATE stocksRegularizaciont SET idIncidencia = 900091 WHERE id = :h'], true, [], [
            'cabecera' => "SELECT CONCAT(estado, '|', IFNULL(id_responsable, '-')) FROM modulo_incidenciat WHERE id = 900091",
            'paso' => "SELECT CONCAT(mensaje, '|', id_usuario) FROM modulo_incidencia WHERE num_incidencia = 900091 ORDER BY id DESC LIMIT 1",
            'quien' => 'SELECT :usuario',
        ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('Conteo empezado al imprimir la hoja.|' . $peticion['consultas']['quien'], $peticion['consultas']['paso']);
        self::assertSame('En espera|-', $peticion['consultas']['cabecera']);
    }

    /**
     * @comportamiento «Iniciar conteo» desde la hoja la pasa a conteo y deja en su incidencia «Conteo iniciado desde la
     *   hoja.», sin cambiar su estado ni su responsable (`TQB/CC-2026-053`).
     */
    public function test_iniciarDesdeLaHojaLoAnotaComoIniciado(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'empezarHojaConteo', 'id' => ':h', 'desde' => 'hoja'], [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1']),
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (900531, 'En espera', NULL, :usuario, NOW(), 'mod_producto', NOW())",
            'UPDATE stocksRegularizaciont SET idIncidencia = 900531 WHERE id = :h'], true, [], [
            'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
            'cabecera' => "SELECT CONCAT(estado, '|', IFNULL(id_responsable, '-')) FROM modulo_incidenciat WHERE id = 900531",
            'paso' => 'SELECT mensaje FROM modulo_incidencia WHERE num_incidencia = 900531 ORDER BY id DESC LIMIT 1',
        ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('En conteo', $peticion['consultas']['estado']);
        self::assertSame('Conteo iniciado desde la hoja.', $peticion['consultas']['paso']);
        self::assertSame('En espera|-', $peticion['consultas']['cabecera']);
    }

    /** Una hoja en conteo con Kiwi y Pera, empezada el 2026-11-27 a las 9:00 con el stock de entonces (2 y 1), y su incidencia. */
    private function enConteoDesdeLas9(array $lineas = []): array
    {
        return [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3),
            ...$this->hoja('En conteo', [':p1', ':p2'], $lineas + [['stockActual' => 2], ['stockActual' => 1]]),
            "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00' WHERE id = :h",
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (900532, 'En espera', NULL, :usuario, NOW(), 'mod_producto', NOW())",
            'UPDATE stocksRegularizaciont SET idIncidencia = 900532 WHERE id = :h'];
    }

    /** Lo que se pregunta al imprimir una hoja en conteo: su inicio, el stock de inicio de cada producto y la incidencia. */
    private function consultasAlImprimir(): array
    {
        return [
            'inicio' => "SELECT fechaInicio > '2026-11-27 09:00:00' FROM stocksRegularizaciont WHERE id = :h",
            'stock' => "SELECT GROUP_CONCAT(CAST(stockActual AS SIGNED) ORDER BY id) FROM stocksRegularizacion WHERE idstocksRegularizaciont = :h",
            'cabecera' => "SELECT CONCAT(estado, '|', IFNULL(id_responsable, '-')) FROM modulo_incidenciat WHERE id = 900532",
            'pasos' => "SELECT GROUP_CONCAT(mensaje) FROM modulo_incidencia WHERE num_incidencia = 900532",
        ];
    }

    /**
     * @comportamiento Imprimir una hoja en conteo sin nada contado vuelve a tomar la hora de inicio y el stock de cada
     *   producto, y lo anota en su incidencia sin cambiar su estado ni su responsable (`TQB/CC-2026-053`).
     */
    public function test_imprimirSinNadaContadoVuelveATomarLaHoraYElStock(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'reimprimirHojaConteo', 'id' => ':h'], $this->enConteoDesdeLas9(), true, [], $this->consultasAlImprimir());

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertTrue($peticion['respuesta']['tomado'] ?? null);
        self::assertSame('1', $peticion['consultas']['inicio']);
        self::assertSame('5,3', $peticion['consultas']['stock']);
        self::assertSame('Hoja impresa de nuevo: hora y stock de inicio tomados otra vez.', $peticion['consultas']['pasos']);
        self::assertSame('En espera|-', $peticion['consultas']['cabecera']);
    }

    /**
     * @comportamiento Con algo contado, imprimir no cambia la hora de inicio ni el stock, ni anota nada: la hora vigila los
     *   movimientos de lo ya contado. Una hoja que no está en conteo no vuelve a tomar nada (`TQB/CC-2026-053`).
     */
    public function test_imprimirConAlgoContadoNoCambiaNada(): void
    {
        $contado = $this->ejecutar(['pulsado' => 'reimprimirHojaConteo', 'id' => ':h'],
            $this->enConteoDesdeLas9([1 => ['stockActual' => 1, 'stockFinal' => 1]]), true, [], $this->consultasAlImprimir());
        $enCreacion = $this->ejecutar(['pulsado' => 'reimprimirHojaConteo', 'id' => ':h'], [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])], true, [], [
            'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
            'stock' => 'SELECT stockActual FROM stocksRegularizacion WHERE id = :l1',
        ]);

        self::assertTrue($contado['respuesta']['ok'] ?? null, $contado['errores'] . json_encode($contado['respuesta']));
        self::assertFalse($contado['respuesta']['tomado'] ?? null);
        self::assertSame('0', $contado['consultas']['inicio']);
        self::assertSame('2,1', $contado['consultas']['stock']);
        self::assertNull($contado['consultas']['pasos']);
        self::assertFalse($enCreacion['respuesta']['ok'] ?? null);
        self::assertSame('En creación', $enCreacion['consultas']['estado']);
        self::assertNull($enCreacion['consultas']['stock']);
    }

    /**
     * @comportamiento Una hoja en conteo se abre para contar también con «ver», con el permiso Contar; sin él, se ve
     *   (`TQB/CC-2026-053`).
     */
    public function test_laHojaEnConteoSeAbreParaContarConVer(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])];
        $conPermiso = $this->pintar('hojaConteo.php', $preparacion, ['id' => ':h', 'accion' => 'ver']);
        $sinAccion = $this->pintar('hojaConteo.php', $preparacion, ['id' => ':h']);
        $sinPermiso = $this->pintar('hojaConteo.php', [...$preparacion, $this->quitarPermiso('Contar')], ['id' => ':h', 'accion' => 'ver']);

        self::assertStringContainsString('placeholder="Contado"', $conPermiso);
        self::assertStringContainsString('Guardar (Alt+G)', $conPermiso);
        self::assertStringContainsString('Guardar (Alt+G)', $sinAccion, 'El enlace de la incidencia abre la hoja sin acción');
        self::assertStringNotContainsString('Guardar (Alt+G)', $sinPermiso);
        self::assertStringNotContainsString('placeholder="Contado"', $sinPermiso);
    }

    /** @comportamiento Una hoja sin ningún producto no empieza el conteo. */
    public function test_unaHojaSinProductosNoEmpieza(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'empezarHojaConteo', 'id' => ':h'], $this->hoja('En creación', []), true, [], [
            'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
        ]);

        self::assertFalse($peticion['respuesta']['ok'] ?? null);
        self::assertSame('En creación', $peticion['consultas']['estado']);
    }

    /**
     * @comportamiento Guardar escribe lo contado —un número, cero incluido, o vacío— y la hora de fin; un
     *   contado negativo o que no es un número se rechaza y no se escribe nada.
     */
    public function test_guardarEscribeLoContadoValidoYRechazaElResto(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->producto('Higo', 9),
            ...$this->hoja('En conteo', [':p1', ':p2', ':p3'], [['stockActual' => 5], ['stockActual' => 3], ['stockActual' => 9]])];
        $consultas = [
            'kiwi' => 'SELECT stockFinal FROM stocksRegularizacion WHERE id = :l1',
            'pera' => 'SELECT stockFinal FROM stocksRegularizacion WHERE id = :l2',
            'higo' => 'SELECT stockFinal FROM stocksRegularizacion WHERE id = :l3',
            'fin' => 'SELECT fechaFinal FROM stocksRegularizaciont WHERE id = :h',
        ];

        $bien = $this->ejecutar(['pulsado' => 'guardarHojaConteo', 'id' => ':h', 'fechaFinal' => '2026-11-27 09:30', 'contado' => [':l1' => '4', ':l2' => '0', ':l3' => '']], $preparacion, true, [], $consultas);
        $negativo = $this->ejecutar(['pulsado' => 'guardarHojaConteo', 'id' => ':h', 'fechaFinal' => '2026-11-27 09:30', 'contado' => [':l1' => '-1', ':l2' => '0']], $preparacion, true, [], $consultas);
        $texto = $this->ejecutar(['pulsado' => 'guardarHojaConteo', 'id' => ':h', 'fechaFinal' => '2026-11-27 09:30', 'contado' => [':l1' => 'cuatro', ':l2' => '0']], $preparacion, true, [], $consultas);

        self::assertTrue($bien['respuesta']['ok'] ?? null, $bien['errores'] . json_encode($bien['respuesta']));
        self::assertSame(4.0, (float) $bien['consultas']['kiwi']);
        self::assertSame(0.0, (float) $bien['consultas']['pera']);
        self::assertNotNull($bien['consultas']['pera']);
        self::assertNull($bien['consultas']['higo']);
        self::assertSame('2026-11-27 09:30:00', $bien['consultas']['fin']);
        foreach ([$negativo, $texto] as $rechazada) {
            self::assertFalse($rechazada['respuesta']['ok'] ?? null);
            self::assertNull($rechazada['consultas']['kiwi']);
            self::assertNull($rechazada['consultas']['pera']);
            self::assertNull($rechazada['consultas']['fin']);
        }
    }

    /**
     * @comportamiento Dar por terminada la hoja calcula la diferencia de cada producto contado con el stock
     *   guardado al empezar, apunta quién y la hora de fin, y la deja contada; los no contados siguen sin contar.
     */
    public function test_terminarCalculaLaDiferenciaYDejaLaHojaContada(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->producto('Higo', 9),
                ...$this->hoja('En conteo', [':p1', ':p2', ':p3'], [['stockActual' => 5, 'stockFinal' => 4], ['stockActual' => 3, 'stockFinal' => 3.5], ['stockActual' => 9]]),
                "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00', fechaFinal = '2026-11-27 09:30:00' WHERE id = :h"], true, [], [
                'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
                'kiwi' => "SELECT CONCAT(stockModif, '|', estado, '|', idUsuario, '|', fechaRegularizacion) FROM stocksRegularizacion WHERE id = :l1",
                'pera' => 'SELECT stockModif FROM stocksRegularizacion WHERE id = :l2',
                'higo' => "SELECT CONCAT(IFNULL(stockModif, 'vacío'), '|', estado) FROM stocksRegularizacion WHERE id = :l3",
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores']);
        self::assertSame('Contada', $peticion['consultas']['estado']);
        self::assertSame('-1.000000|Contado|' . $this->idUsuario . '|2026-11-27 09:30:00', $peticion['consultas']['kiwi']);
        self::assertSame(0.5, (float) $peticion['consultas']['pera']);
        self::assertSame('vacío|Sin contar', $peticion['consultas']['higo']);
    }

    /**
     * @comportamiento Sin hora de fin, con la de fin anterior a la de inicio o posterior al momento, o sin
     *   ningún producto contado, la hoja no se da por terminada y se dice por qué.
     */
    public function test_terminarSinHoraValidaOSinContadosSeRechaza(): void
    {
        $base = [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5, 'stockFinal' => 4]])];
        $casos = [
            'sin hora de fin' => "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00' WHERE id = :h",
            'fin antes del inicio' => "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00', fechaFinal = '2026-11-27 08:00:00' WHERE id = :h",
            'fin en el futuro' => "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00', fechaFinal = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = :h",
        ];
        foreach ($casos as $caso => $horas) {
            $peticion = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'], [...$base, $horas], true, [], [
                'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
            ]);
            self::assertFalse($peticion['respuesta']['ok'] ?? null, $caso);
            self::assertNotEmpty($peticion['respuesta']['motivo'] ?? '', $caso);
            self::assertSame('En conteo', $peticion['consultas']['estado'], $caso);
        }

        $sinContados = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]]),
                "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00', fechaFinal = '2026-11-27 09:30:00' WHERE id = :h"], true, [], [
                'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
            ]);
        self::assertFalse($sinContados['respuesta']['ok'] ?? null);
        self::assertSame('En conteo', $sinContados['consultas']['estado']);
    }

    /**
     * @comportamiento La hora de fin se compara con la hora de la base, la misma que apunta la de inicio: una
     *   hora de fin de hace unos minutos se acepta aunque PHP vaya en otra zona horaria.
     */
    public function test_unaHoraDeFinDeHaceUnosMinutosSeAcepta(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5, 'stockFinal' => 4]]),
                'UPDATE stocksRegularizaciont SET fechaInicio = DATE_SUB(NOW(), INTERVAL 10 MINUTE), fechaFinal = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE id = :h'], true, [], [
                'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['respuesta']['motivo'] ?? $peticion['errores']);
        self::assertSame('Contada', $peticion['consultas']['estado']);
    }

    /**
     * @comportamiento La hora de fin se compara con la de inicio al minuto: una hora de fin del mismo minuto que el inicio, que
     *   lleva segundos, se acepta; la de un minuto anterior se rechaza (`TQB/CC-2026-025`).
     */
    public function test_laHoraDeFinDelMismoMinutoSeAcepta(): void
    {
        $base = [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5, 'stockFinal' => 4]])];
        $consultas = ['estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h'];
        $mismoMinuto = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'],
            [...$base, "UPDATE stocksRegularizaciont SET fechaInicio = DATE_SUB(NOW(), INTERVAL 3 HOUR), fechaFinal = DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 3 HOUR), '%Y-%m-%d %H:%i:00') WHERE id = :h"], true, [], $consultas);
        $unMinutoAntes = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'],
            [...$base, "UPDATE stocksRegularizaciont SET fechaInicio = DATE_SUB(NOW(), INTERVAL 3 HOUR), fechaFinal = DATE_FORMAT(DATE_SUB(DATE_SUB(NOW(), INTERVAL 3 HOUR), INTERVAL 1 MINUTE), '%Y-%m-%d %H:%i:00') WHERE id = :h"], true, [], $consultas);

        self::assertTrue($mismoMinuto['respuesta']['ok'] ?? null, $mismoMinuto['respuesta']['motivo'] ?? $mismoMinuto['errores']);
        self::assertSame('Contada', $mismoMinuto['consultas']['estado']);
        self::assertFalse($unMinutoAntes['respuesta']['ok'] ?? null);
        self::assertSame('En conteo', $unMinutoAntes['consultas']['estado']);
    }

    /** @comportamiento Una hoja contada no se edita: quitar, empezar, guardar y terminar se rechazan. */
    public function test_unaHojaContadaNoSeEdita(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado']])];
        foreach ([
            ['pulsado' => 'quitarProductoHojaConteo', 'id' => ':h', 'idLinea' => ':l1'],
            ['pulsado' => 'empezarHojaConteo', 'id' => ':h'],
            ['pulsado' => 'guardarHojaConteo', 'id' => ':h', 'fechaFinal' => '2026-11-27 09:30', 'contado' => [':l1' => '7']],
            ['pulsado' => 'terminarHojaConteo', 'id' => ':h'],
        ] as $orden) {
            $peticion = $this->ejecutar($orden, $preparacion, true, [], [
                'linea' => "SELECT CONCAT(stockFinal, '|', estado) FROM stocksRegularizacion WHERE id = :l1",
            ]);
            self::assertFalse($peticion['respuesta']['ok'] ?? null, $orden['pulsado']);
            self::assertSame('4.000000|Contado', $peticion['consultas']['linea'], $orden['pulsado']);
        }
    }

    /** @comportamiento Sin la acción de su paso, cada orden se rechaza: Crear para crear y quitar, Contar para el resto. */
    public function test_sinSuAccionCadaOrdenSeRechaza(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])];
        foreach ([
            'Crear' => [['pulsado' => 'crearHojaConteo'], ['pulsado' => 'quitarProductoHojaConteo', 'id' => ':h', 'idLinea' => ':l1']],
            'Contar' => [['pulsado' => 'empezarHojaConteo', 'id' => ':h'], ['pulsado' => 'guardarHojaConteo', 'id' => ':h', 'fechaFinal' => '2026-11-27 09:30', 'contado' => [':l1' => '4']], ['pulsado' => 'terminarHojaConteo', 'id' => ':h']],
        ] as $accion => $ordenes) {
            foreach ($ordenes as $orden) {
                $peticion = $this->ejecutar($orden, [...$preparacion, $this->quitarPermiso($accion)], true, [':p1'], [
                    'hojaEstado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
                    'lineaEstado' => 'SELECT estado FROM stocksRegularizacion WHERE id = :l1',
                ]);
                self::assertFalse($peticion['respuesta']['ok'] ?? null, $orden['pulsado']);
                self::assertStringContainsString('permiso', $peticion['respuesta']['motivo'] ?? '', $orden['pulsado']);
                self::assertSame('En creación', $peticion['consultas']['hojaEstado'], $orden['pulsado']);
                self::assertSame('Sin contar', $peticion['consultas']['lineaEstado'], $orden['pulsado']);
            }
        }
    }

    /** @comportamiento Contar no cambia el stock del programa: empezar, guardar y terminar dejan `stockOn` igual. */
    public function test_contarNoCambiaElStockDelPrograma(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])];
        $stock = ['stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1 AND idTienda = :tienda'];

        $empezar = $this->ejecutar(['pulsado' => 'empezarHojaConteo', 'id' => ':h'], $preparacion, true, [], $stock);
        $guardar = $this->ejecutar(['pulsado' => 'guardarHojaConteo', 'id' => ':h', 'fechaFinal' => '2026-11-27 09:30', 'contado' => [':l1' => '2']],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])], true, [], $stock);
        $terminar = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5, 'stockFinal' => 2]]),
                "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00', fechaFinal = '2026-11-27 09:30:00' WHERE id = :h"], true, [], $stock);

        foreach ([$empezar, $guardar, $terminar] as $peticion) {
            self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores']);
            self::assertSame(5.0, (float) $peticion['consultas']['stock']);
        }
    }

    /** @comportamiento La lista enseña las hojas, con su estado y sus productos; los ajustes antiguos, en su vista. */
    public function test_laListaEnsenaLasHojasYDebajoLosAjustesAntiguos(): void
    {
        $preparacion = [...$this->producto('Kiwi <b>', 5), ...$this->hoja('En conteo', [':p1']), $this->ajusteAntiguo()];
        $pantalla = $this->pintar('ListaArticulosRegularizacion.php', $preparacion);
        $ajustes = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1']);

        self::assertStringContainsString('Hojas de conteo', $pantalla);
        self::assertStringContainsString('<td>En conteo <a title="Imprimir hoja"', $pantalla);
        self::assertStringContainsString('hojaConteo.php?id=', $pantalla);
        self::assertStringNotContainsString('borrarAjusteAntiguo(', $pantalla);
        // Sin papelera desde `TQB/CC-2026-040`: el ajuste antiguo se anula con «Anular», que hace lo mismo
        self::assertStringNotContainsString('borrarAjusteAntiguo(', $ajustes);
        self::assertStringContainsString('anularAplicado(', $ajustes);
        self::assertStringNotContainsString('title="Ver hoja"', $ajustes);
    }

    /** @comportamiento La hoja enseña sus productos, con el nombre escrito como texto, y en conteo la caja de lo contado. */
    public function test_laHojaEnsenaSusProductosComoTexto(): void
    {
        $pantalla = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi <b>', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])], ['id' => ':h', 'accion' => 'editar']);

        self::assertStringContainsString('Kiwi &lt;b&gt;', $pantalla);
        self::assertStringNotContainsString('Kiwi <b>', $pantalla);
        self::assertStringContainsString('name="contado[', $pantalla);
        self::assertStringContainsString('No queda', $pantalla);
    }

    /** @comportamiento «Nueva hoja de conteo» crea una hoja vacía, en creación, como un albarán nuevo. */
    public function test_nuevaHojaVaciaEnCreacion(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'nuevaHojaConteo'], [], true, [], [
            'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = (SELECT MAX(id) FROM stocksRegularizaciont)',
            'lineas' => 'SELECT COUNT(*) FROM stocksRegularizacion WHERE idstocksRegularizaciont = (SELECT MAX(id) FROM stocksRegularizaciont)',
        ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertGreaterThan(0, (int) ($peticion['respuesta']['id'] ?? 0));
        self::assertSame('En creación', $peticion['consultas']['estado']);
        self::assertSame('0', $peticion['consultas']['lineas']);
    }

    /**
     * @comportamiento Añadir productos a una hoja en creación con el método de la hoja de conteo de informes
     *   —una familia, unos identificadores, solo los activos— añade los que no están ya, cada uno una vez;
     *   en una hoja en conteo, se rechaza.
     */
    public function test_anadirProductosPorFamiliaOPorIdentificadores(): void
    {
        $familia = "INSERT INTO familias (familiaNombre, familiaPadre, beneficiomedio, mostrar_tpv) VALUES ('Frutas hoja', 0, 0, 1)";
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->producto('Higo', 9), $familia,
            'SET @familia = LAST_INSERT_ID()',
            'INSERT INTO articulosFamilias (idArticulo, idFamilia) VALUES (:p1, @familia), (:p2, @familia)',
            "UPDATE articulos SET estado = 'Baja' WHERE idArticulo = :p2",
            ...$this->hoja('En creación', [':p1'])];
        $lineas = ['lineas' => "SELECT GROUP_CONCAT(idArticulo ORDER BY id) FROM stocksRegularizacion WHERE idstocksRegularizaciont = :h AND estado = 'Sin contar'"];

        $porFamilia = $this->ejecutar(['pulsado' => 'anadirProductosHojaConteo', 'id' => ':h', 'id_familia' => ':f', 'solo_activos' => '0'], $preparacion, true, [], $lineas + ['p1' => 'SELECT :p1', 'p2' => 'SELECT :p2']);
        $porIds = $this->ejecutar(['pulsado' => 'anadirProductosHojaConteo', 'id' => ':h', 'ids_articulos' => ':p2,:p3', 'solo_activos' => '1'], $preparacion, true, [], $lineas + ['p1' => 'SELECT :p1', 'p3' => 'SELECT :p3']);
        $enConteo = $this->ejecutar(['pulsado' => 'anadirProductosHojaConteo', 'id' => ':h', 'ids_articulos' => ':p3'],
            [...$this->producto('Higo', 9), ...$this->hoja('En conteo', [])], true, [], $lineas);

        self::assertTrue($porFamilia['respuesta']['ok'] ?? null, $porFamilia['errores'] . json_encode($porFamilia['respuesta']));
        self::assertSame($porFamilia['consultas']['p1'] . ',' . $porFamilia['consultas']['p2'], $porFamilia['consultas']['lineas']);
        self::assertTrue($porIds['respuesta']['ok'] ?? null, $porIds['errores'] . json_encode($porIds['respuesta']));
        self::assertSame($porIds['consultas']['p1'] . ',' . $porIds['consultas']['p3'], $porIds['consultas']['lineas'], 'Solo activos: la pera de baja no entra');
        self::assertFalse($enConteo['respuesta']['ok'] ?? null);

        $sinNada = $this->ejecutar(['pulsado' => 'anadirProductosHojaConteo', 'id' => ':h', 'solo_activos' => '0'], $preparacion, true, [], $lineas + ['p1' => 'SELECT :p1']);
        self::assertFalse($sinNada['respuesta']['ok'] ?? null, 'Sin familia ni identificadores no se añade el catálogo entero');
        self::assertSame($sinNada['consultas']['p1'], $sinNada['consultas']['lineas']);
    }

    /**
     * @comportamiento Añadir los productos de un proveedor a una hoja en creación añade los que tiene ese
     *   proveedor y no están ya, y con «solo activos» deja fuera los de baja.
     */
    public function test_anadirProductosPorProveedor(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->producto('Higo', 9),
            "INSERT INTO proveedores (nombrecomercial, razonsocial, nif, direccion, fecha_creado, estado) VALUES ('Frutas hoja', 'Frutas hoja SL', 'X1', 'Sin direccion', NOW(), 'Activo')",
            "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado) VALUES (:p1, :v, 'K-1', 1, '2026-01-01', 'activo'), (:p2, :v, 'P-1', 1, '2026-01-01', 'activo')",
            "UPDATE articulos SET estado = 'Baja' WHERE idArticulo = :p2",
            ...$this->hoja('En creación', [':p1'])];
        $lineas = ['lineas' => "SELECT GROUP_CONCAT(idArticulo ORDER BY id) FROM stocksRegularizacion WHERE idstocksRegularizaciont = :h AND estado = 'Sin contar'"];

        $activos = $this->ejecutar(['pulsado' => 'anadirProductosHojaConteo', 'id' => ':h', 'id_proveedor' => ':v', 'solo_activos' => '1'], $preparacion, true, [], $lineas + ['p1' => 'SELECT :p1']);
        $todos = $this->ejecutar(['pulsado' => 'anadirProductosHojaConteo', 'id' => ':h', 'id_proveedor' => ':v', 'solo_activos' => '0'], $preparacion, true, [], $lineas + ['p1' => 'SELECT :p1', 'p2' => 'SELECT :p2']);

        self::assertTrue($activos['respuesta']['ok'] ?? null, $activos['errores'] . json_encode($activos['respuesta']));
        self::assertSame($activos['consultas']['p1'], $activos['consultas']['lineas'], 'El kiwi ya estaba y la pera está de baja');
        self::assertTrue($todos['respuesta']['ok'] ?? null, $todos['errores'] . json_encode($todos['respuesta']));
        self::assertSame($todos['consultas']['p1'] . ',' . $todos['consultas']['p2'], $todos['consultas']['lineas'], 'El higo no es de ese proveedor');
    }

    /**
     * @comportamiento Buscar un producto desde la fila de entrada de la hoja se hace como en un albarán: con un
     *   solo resultado lo devuelve, y con varios devuelve el listado del modal para elegirlo.
     */
    public function test_buscarUnProductoComoEnUnAlbaran(): void
    {
        $preparacion = [...$this->producto('Kiwi busca', 5), ...$this->producto('Kiwi busca verde', 3), ...$this->hoja('En creación', [])];

        $uno = $this->ejecutar(['pulsado' => 'buscarProductosHojaConteo', 'id_input' => 'idArticulo', 'idcaja' => 'idArticulo', 'campo' => 'a.idArticulo', 'valorCampo' => ':p1', 'dedonde' => 'hojaConteo'], $preparacion, true, [], ['p1' => 'SELECT :p1']);
        $varios = $this->ejecutar(['pulsado' => 'buscarProductosHojaConteo', 'id_input' => 'Descripcion', 'idcaja' => 'Descripcion', 'campo' => 'a.articulo_name', 'valorCampo' => 'Kiwi busca', 'dedonde' => 'hojaConteo'], $preparacion);
        $campoMalo = $this->ejecutar(['pulsado' => 'buscarProductosHojaConteo', 'id_input' => 'idArticulo', 'idcaja' => 'idArticulo', 'campo' => 'a.estado', 'valorCampo' => 'Activo', 'dedonde' => 'hojaConteo'], $preparacion);

        self::assertSame(1, $uno['respuesta']['Nitems'] ?? null, $uno['errores'] . json_encode($uno['respuesta']));
        self::assertSame($uno['consultas']['p1'], (string) ($uno['respuesta']['datos'][0]['idArticulo'] ?? ''));
        self::assertSame(2, $varios['respuesta']['Nitems'] ?? null, $varios['errores'] . json_encode($varios['respuesta']));
        self::assertStringContainsString('escribirProductoSeleccionado(', $varios['respuesta']['html'] ?? '');
        self::assertStringContainsString('id="cajaBusqueda"', $varios['respuesta']['html'] ?? '');
        self::assertArrayNotHasKey('datos', $campoMalo['respuesta'] ?? [], 'Solo se busca por las columnas de las cajas');
    }

    /**
     * @comportamiento La hoja en creación tiene la fila de entrada de los documentos —las cajas de identificador,
     *   referencia, código de barras y descripción, con su control de teclado— y el panel para añadir en bloque
     *   por identificadores, familia o proveedor; en conteo no tiene ninguno de los dos.
     */
    public function test_laHojaEnCreacionTieneLaFilaDeEntradaDeLosDocumentos(): void
    {
        $enCreacion = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])], ['id' => ':h', 'accion' => 'editar']);
        $enConteo = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])], ['id' => ':h', 'accion' => 'editar']);

        self::assertStringContainsString('id="Row0"', $enCreacion);
        foreach (['cajaidArticulo', 'cajaReferencia', 'cajaCodBarras', 'cajaDescripcion'] as $caja) {
            self::assertStringContainsString('data-obj="' . $caja . '"', $enCreacion, $caja);
            self::assertMatchesRegularExpression('/var ' . $caja . '\s*=/', $enCreacion, 'El objeto de teclado de ' . $caja);
        }
        self::assertStringContainsString('onkeydown="controlEventos(event)"', $enCreacion);
        self::assertStringContainsString('id="idsHojaConteo"', $enCreacion);
        self::assertStringContainsString('id="familiaHojaConteo"', $enCreacion);
        self::assertStringContainsString('id="id_proveedor"', $enCreacion);
        self::assertStringNotContainsString('id="Row0"', $enConteo);
        self::assertStringNotContainsString('id="idsHojaConteo"', $enConteo);
    }

    /**
     * @comportamiento La lista de hojas se pagina como los listados, la más reciente primero, y se filtra por
     *   estado.
     */
    public function test_laListaPaginaLasHojasYFiltraPorEstado(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5)];
        for ($i = 0; $i < 41; $i++) {
            $preparacion[] = "INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES ('2026-11-27 09:00:00', :tienda, :usuario, 'A mano', 'En conteo')";
        }
        $preparacion[] = "INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES ('2026-11-27 10:00:00', :tienda, :usuario, 'A mano', 'Contada')";

        $primera = $this->pintar('ListaArticulosRegularizacion.php', $preparacion);
        $contadas = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['filtro' => 'Contada']);

        self::assertSame(40, substr_count($primera, 'class="check_hoja"'), 'Una página de los listados');
        self::assertStringContainsString('pagina=2', $primera);
        self::assertStringContainsString('<td>Contada</td>', $primera, 'La más reciente, primero');
        self::assertStringContainsString('name="filtro"', $primera);
        // Solo la lista filtrada: el cuadro «Hojas abiertas» enseña siempre las abiertas (`TQB/CC-2026-040`)
        $contadas = (string) strstr($contadas, 'Hojas encontradas');
        self::assertStringNotContainsString('<td>En conteo</td>', $contadas);
        self::assertStringContainsString('<td>Contada</td>', $contadas);
    }

    /**
     * @comportamiento La lista cuenta como contados los productos con valor guardado, como la hoja, aunque la hoja siga en conteo;
     *   y la hora de fin guardada solo la enseña cuando la hoja ya está terminada.
     */
    public function test_laListaDiceLoMismoQueLaHoja(): void
    {
        $productos = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3)];
        $lineas = [['stockActual' => 5, 'stockFinal' => 4], ['stockActual' => 3, 'stockFinal' => 3]];
        $fechas = "fechaInicio = '2026-11-27 09:00:00', fechaFinal = '2026-11-27 09:30:00'";
        $enConteo = $this->pintar('ListaArticulosRegularizacion.php', [...$productos, ...$this->hoja('En conteo', [':p1', ':p2'], $lineas),
            "UPDATE stocksRegularizaciont SET {$fechas} WHERE id = :h"]);
        $contada = $this->pintar('ListaArticulosRegularizacion.php', [...$productos, ...$this->hoja('Contada', [':p1', ':p2'], [
            ['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado'], ['stockActual' => 3, 'stockFinal' => 3, 'estado' => 'Contado']]),
            "UPDATE stocksRegularizaciont SET {$fechas} WHERE id = :h"]);

        self::assertMatchesRegularExpression('#<td>2</td>\s*<td>2</td>\s*<td>2026-11-27 09:00:00</td>#', $enConteo, 'Dos productos, dos con valor guardado');
        self::assertStringNotContainsString('2026-11-27 09:30:00', $enConteo, 'En conteo, la hora de fin no se enseña en la lista');
        self::assertStringContainsString('<td>2026-11-27 09:30:00</td>', $contada, 'Terminada, sí');
    }

    /**
     * @comportamiento El icono de imprimir de la lista, con una hoja en conteo y el permiso de Contar, pide volver a tomar
     *   el inicio, como el botón de la hoja (`TQB/CC-2026-053`); sin el permiso, solo reimprime (`TQB/CC-2026-056`).
     */
    public function test_imprimirDesdeLaListaTomaElInicioComoLaHoja(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])];
        $conContar = $this->pintar('ListaArticulosRegularizacion.php', $preparacion);
        $sinContar = $this->pintar('ListaArticulosRegularizacion.php', [...$preparacion,
            "UPDATE permisos SET permiso = 0 WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'hojaConteo.php' AND accion = 'Contar'"]);

        self::assertMatchesRegularExpression('#imprimirHojaConteo\(\'ciega\', \'[0-9]+\', \'Hoja de conteo nº [0-9]+\', [0-9]+, false, true\)#', $conContar);
        self::assertMatchesRegularExpression('#imprimirHojaConteo\(\'ciega\', \'[0-9]+\', \'Hoja de conteo nº [0-9]+\', [0-9]+, false, false\)#', $sinContar);
    }

    /** Un pedido guardado de un proveedor, con la incidencia de la hoja `:h` apuntando a él, como la deja «Contar». */
    private function hojaDeUnPedido(): array
    {
        return [
            "INSERT INTO proveedores (nombrecomercial, razonsocial, nif, direccion, fecha_creado, estado) VALUES ('Frutas del Norte', 'Frutas SL', 'X9', 'Sin direccion', NOW(), 'Activo')",
            "INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (7, 0, '2026-12-04', :tienda, :usuario, :v, 'Guardado', 1, 1.1)",
            "UPDATE stocksRegularizaciont SET tipoConteo = 'De un pedido', idIncidencia = 987001 WHERE id = :h",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES (987001, NOW(), :usuario, 'mod_compras', 'pedido', (SELECT MAX(id) FROM pedprot), 'Pedido', '{}', '0')",
        ];
    }

    /**
     * @comportamiento La cabecera de la hoja y la lista dicen de qué pedido viene (el Nº que se ve en el listado de pedidos y
     *   su proveedor), y una hoja a mano no dice nada (`TQB/CC-2026-026`).
     */
    public function test_laHojaYLaListaDicenDeQuePedidoVienen(): void
    {
        $productos = [...$this->producto('Kiwi', 5)];
        $deUnPedido = [...$productos, ...$this->hoja('En conteo', [':p1']), ...$this->hojaDeUnPedido()];
        $aMano = [...$productos, ...$this->hoja('En conteo', [':p1'])];

        $cabecera = $this->pintar('hojaConteo.php', $deUnPedido, ['id' => ':h']);
        $lista = $this->pintar('ListaArticulosRegularizacion.php', $deUnPedido);
        $sinPedido = $this->pintar('hojaConteo.php', $aMano, ['id' => ':h']);

        self::assertStringContainsString('Pedido nº 7 · Frutas del Norte', $cabecera);
        self::assertStringContainsString('Pedido nº 7 · Frutas del Norte', $lista);
        self::assertStringContainsString('<th>PEDIDO</th>', $lista);
        self::assertStringNotContainsString('Pedido nº', $sinPedido);
    }

    /**
     * @comportamiento Un ajuste antiguo se anula con «Anular», como los demás aplicados: entero, se deshace su efecto en
     *   el stock y queda «Anulado» con lo escrito, sin quitar la fila. La papelera y su orden `borrarAjusteAntiguo` ya no
     *   están: la orden no hace nada (`TQB/CC-2026-040`; antes, `test_borrarUnAjusteAntiguoLoDejaBorrado`).
     */
    public function test_unAjusteAntiguoSeAnulaYYaNoSeBorra(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), $this->ajusteAntiguo(), ...$this->permisoAnular(1)];
        $consultas = ['ajuste' => 'SELECT estado FROM stocksRegularizacion WHERE id = :l1', 'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
            'texto' => 'SELECT resolucion FROM stocksRegularizacion WHERE id = :l1'];

        $borrar = $this->ejecutar(['pulsado' => 'borrarAjusteAntiguo', 'idLinea' => ':l1', 'texto' => 'x'], $preparacion, true, [], $consultas);
        $anular = $this->ejecutar(['pulsado' => 'anularAplicado', 'idLinea' => ':l1', 'unidades' => '', 'texto' => 'Se regularizó dos veces'], $preparacion, true, [], $consultas);
        $pantalla = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1']);

        self::assertNotTrue($borrar['respuesta']['ok'] ?? null, $borrar['errores']);
        self::assertSame('Activo', $borrar['consultas']['ajuste']);
        self::assertEquals(5.0, $borrar['consultas']['stock']);
        self::assertTrue($anular['respuesta']['ok'] ?? null, $anular['errores'] . json_encode($anular['respuesta']));
        self::assertSame('Anulado', $anular['consultas']['ajuste']);
        self::assertEquals(6.0, $anular['consultas']['stock']);
        self::assertStringContainsString('Se regularizó dos veces', (string) $anular['consultas']['texto']);
        self::assertStringNotContainsString('borrarAjusteAntiguo(', $pantalla);
        self::assertStringContainsString('anularAplicado(', $pantalla);
    }

    /**
     * @comportamiento Un aplicado documentado que está en un albarán temporal sin guardar lo dice en la lista de aplicados
     *   abiertos, con el enlace para abrir ese temporal, y no se puede marcar ni anular: lo que documenta es guardarlo
     *   (`TQB/CC-2026-011`).
     */
    public function test_laListaDiceEnQueTemporalEstaUnAplicado(): void
    {
        $preparacion = [
            ...$this->producto('Mango', 5),
            "DELETE FROM permisos WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'hojaConteo.php' AND accion IN ('Documentar', 'Anular')",
            "INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (:usuario, 'mod_producto', 'hojaConteo.php', 'Documentar', 1), (:usuario, 'mod_producto', 'hojaConteo.php', 'Anular', 1)",
            "INSERT INTO albcliltemporales (idTienda, idUsuario, fechaInicio, Fecha, idCliente, total, Productos, Pedidos) VALUES (:tienda, :usuario, NOW(), NOW(), 1, 0, '[{\"idArticulo\":\":p1\",\"estadoLinea\":\"Activo\",\"deConteo\":1}]', '[]')",
            'SET @temporal = LAST_INSERT_ID()',
            "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado, origen, idTemporal, tipoTemporal) VALUES (:p1, :tienda, '2026-12-01 10:00:00', 5, -1, 4, :usuario, 'Activo', 'Directo', @temporal, 'V')",
        ];

        $pantalla = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1']);

        self::assertMatchesRegularExpression('#En el albarán temporal nº <a href="\.\./mod_venta/albaran\.php\?tActual=\d+">\d+</a> de ventas, sin guardar#', $pantalla);
        self::assertStringNotContainsString('class="check_aplicado"', $pantalla);
        self::assertStringNotContainsString('anularAplicado(', $pantalla);
    }

    /**
     * @comportamiento Anular una hoja en creación, en conteo o contada la deja «Anulada», con quién y cuándo; sus
     *   productos quedan como estaban, con lo contado (`TQB/CC-2026-044`); no se borra ninguna fila.
     */
    public function test_anularUnaHojaLaDejaAnuladaSinBorrarNada(): void
    {
        foreach (['En creación', 'En conteo', 'Contada'] as $estado) {
            $peticion = $this->ejecutar(['pulsado' => 'anularHojaConteo', 'id' => ':h'],
                [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3),
                    ...$this->hoja($estado, [':p1', ':p2'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado'], ['estado' => 'Borrado']]),
                    ...$this->permisoAnular(1)], true, [], [
                    'estado' => "SELECT CONCAT(estado, '|', modify_by, '|', fechaModificacion IS NOT NULL) FROM stocksRegularizaciont WHERE id = :h",
                    'kiwi' => "SELECT CONCAT(estado, '|', stockFinal) FROM stocksRegularizacion WHERE id = :l1",
                    'pera' => 'SELECT estado FROM stocksRegularizacion WHERE id = :l2',
                    'filas' => 'SELECT COUNT(*) FROM stocksRegularizacion WHERE idstocksRegularizaciont = :h',
                ]);

            self::assertTrue($peticion['respuesta']['ok'] ?? null, $estado . ' ' . $peticion['errores'] . json_encode($peticion['respuesta']));
            self::assertSame('Anulada|' . $this->idUsuario . '|1', $peticion['consultas']['estado'], $estado);
            // Desde `TQB/CC-2026-044` anular no toca los productos: el contado sigue contado y el quitado, quitado
            self::assertSame('Contado|4.000000', $peticion['consultas']['kiwi'], $estado);
            self::assertSame('Borrado', $peticion['consultas']['pera'], $estado);
            self::assertSame('2', $peticion['consultas']['filas'], $estado);
        }
    }

    /**
     * @comportamiento Una hoja ya anulada no se vuelve a anular, y sin sesión o sin la acción `Anular` no se anula
     *   ninguna: se dice por qué y nada cambia, tampoco los productos de otra hoja.
     */
    public function test_anularSeRechazaSiYaEstaAnuladaOSinSesionOSinLaAccion(): void
    {
        $otra = "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, estado) VALUES (:h, :p1, :tienda, 5, 4, 'Contado')";
        $consultas = [
            'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
            'otra' => 'SELECT estado FROM stocksRegularizacion WHERE id = :l1',
        ];
        $casos = [
            'ya anulada' => [[...$this->producto('Kiwi', 5), ...$this->hoja('Anulada', [':p1'], [['estado' => 'Borrado']]), ...$this->permisoAnular(1)], true, 'Anulada'],
            'sin sesión' => [[...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado']])], false, 'Contada'],
            'sin la acción' => [[...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado']]), ...$this->permisoAnular(0)], true, 'Contada'],
        ];
        foreach ($casos as $caso => [$preparacion, $conSesion, $queda]) {
            $peticion = $this->ejecutar(['pulsado' => 'anularHojaConteo', 'id' => ':h'], $preparacion, $conSesion, [], $consultas);

            self::assertFalse($peticion['respuesta']['ok'] ?? false, $caso);
            self::assertSame($queda, $peticion['consultas']['estado'], $caso);
        }

        $deOtra = $this->ejecutar(['pulsado' => 'anularHojaConteo', 'id' => ':h'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', []), $otra, ...$this->hoja('En creación', []), ...$this->permisoAnular(1)], true, [], $consultas);
        self::assertTrue($deOtra['respuesta']['ok'] ?? null, $deOtra['errores'] . json_encode($deOtra['respuesta']));
        self::assertSame('Contado', $deOtra['consultas']['otra']);
    }

    /** @comportamiento Anular una hoja no cambia el stock del programa. */
    public function test_anularNoCambiaElStock(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'anularHojaConteo', 'id' => ':h'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 2, 'estado' => 'Contado']]), ...$this->permisoAnular(1)], true, [], [
                'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores']);
        self::assertSame(5.0, (float) $peticion['consultas']['stock']);
    }

    /**
     * @comportamiento La hoja en creación, en conteo o contada, y cada hoja de la lista, ofrecen anular; una hoja
     *   anulada se ve sin editar y sin botones de orden.
     */
    public function test_laHojaYLaListaOfrecenAnularYUnaAnuladaNoSeEdita(): void
    {
        foreach (['En creación', 'En conteo', 'Contada'] as $estado) {
            $hoja = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja($estado, [':p1']), ...$this->permisoAnular(1)], ['id' => ':h']);
            self::assertStringContainsString('anularHojaConteo(', $hoja, $estado);
        }
        $lista = $this->pintar('ListaArticulosRegularizacion.php', [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1']), ...$this->permisoAnular(1)]);
        $anulada = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('Anulada', [':p1'], [['estado' => 'Borrado']]), ...$this->permisoAnular(1)], ['id' => ':h']);

        self::assertStringContainsString('anularHojasConteoMarcadas(', $lista);
        self::assertStringContainsString('Anulada', $anulada);
        self::assertStringNotContainsString('anularHojaConteo(', $anulada);
        self::assertStringNotContainsString('name="contado[', $anulada);
        self::assertStringNotContainsString('Guardar (Alt+G)', $anulada);
    }

    /**
     * @comportamiento La lista tiene las zonas de la lista de albaranes: las opciones generales con su permiso, las
     *   hojas abiertas —en creación o en conteo— para seguir con ellas, buscar, filtrar y ordenar, y en cada fila la
     *   casilla, el lápiz si se puede editar y el ojo.
     */
    public function test_laListaTieneLasZonasDeLaListaDeAlbaranes(): void
    {
        // La base de pruebas puede tener hojas de otras revisiones: dentro de la transacción del caso, que se deshace
        // al terminar, se quitan, para que la lista enseñe solo las del caso.
        $sinHojas = ['DELETE FROM stocksRegularizacion WHERE idstocksRegularizaciont IS NOT NULL', 'DELETE FROM stocksRegularizaciont'];
        $preparacion = [...$sinHojas, ...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1']), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado']]),
            ...$this->permisoAnular(1)];
        $lista = $this->pintar('ListaArticulosRegularizacion.php', $preparacion);
        $sinPermisos = $this->pintar('ListaArticulosRegularizacion.php', [...$preparacion, $this->quitarPermiso('Crear'), $this->quitarPermiso('Contar'), ...$this->permisoAnular(0)]);

        self::assertStringContainsString('Opciones generales', $lista);
        self::assertStringContainsString('Añadir (Alt+A)', $lista);
        self::assertStringContainsString("verHojaConteoMarcada('ver')", $lista);
        self::assertStringContainsString("verHojaConteoMarcada('editar')", $lista);
        self::assertStringContainsString('anularHojasConteoMarcadas(', $lista);
        self::assertStringContainsString('Hojas abiertas', $lista);
        self::assertSame(1, substr_count($lista, 'class="hojaAbierta"'), 'Solo la hoja en creación está abierta');
        self::assertStringContainsString('name="buscar"', $lista);
        self::assertStringContainsString('name="filtro"', $lista);
        self::assertStringContainsString('orden=t.id', $lista);
        self::assertSame(2, substr_count($lista, 'class="check_hoja"'));
        self::assertSame(1, substr_count($lista, 'title="Editar hoja"'), 'El lápiz, solo en la hoja en creación');
        self::assertSame(2, substr_count($lista, 'title="Ver hoja"'));
        self::assertStringNotContainsString('Añadir (Alt+A)', $sinPermisos);
        self::assertStringNotContainsString("verHojaConteoMarcada('editar')", $sinPermisos);
        self::assertStringNotContainsString('anularHojasConteoMarcadas(', $sinPermisos);
        self::assertStringNotContainsString('title="Editar hoja"', $sinPermisos);
        self::assertStringContainsString("verHojaConteoMarcada('ver')", $sinPermisos);
    }

    /**
     * @comportamiento La hoja se abre como un albarán: sin `accion`, para ver; con `accion=editar`, para editar si
     *   su estado y el permiso lo dejan, y si no, para ver. El título lo dice.
     */
    public function test_laHojaSeAbreParaVerOParaEditarComoUnAlbaran(): void
    {
        $enCreacion = [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])];
        $ver = $this->pintar('hojaConteo.php', $enCreacion, ['id' => ':h']);
        $editar = $this->pintar('hojaConteo.php', $enCreacion, ['id' => ':h', 'accion' => 'editar']);
        $sinPermiso = $this->pintar('hojaConteo.php', [...$enCreacion, $this->quitarPermiso('Crear')], ['id' => ':h', 'accion' => 'editar']);
        $contada = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado']])], ['id' => ':h', 'accion' => 'editar']);

        self::assertMatchesRegularExpression('#Hoja de conteo nº \d+ - ver#', $ver);
        self::assertStringNotContainsString('id="Row0"', $ver);
        self::assertMatchesRegularExpression('#Hoja de conteo nº \d+ - editar#', $editar);
        self::assertStringContainsString('id="Row0"', $editar);
        self::assertMatchesRegularExpression('#Hoja de conteo nº \d+ - ver#', $sinPermiso);
        self::assertStringNotContainsString('id="Row0"', $sinPermiso);
        self::assertMatchesRegularExpression('#Hoja de conteo nº \d+ - ver#', $contada);
    }

    /**
     * @comportamiento La hoja tiene las zonas de un albarán —el enlace de volver, la cabecera con quién la creó y, dentro
     *   de ella, añadir en bloque; a su lado, el resumen; debajo, la fila de entrada y las líneas— y cada orden sale donde se pide:
     *   empezar al editar en creación; guardar y terminar al editar en conteo. El resumen cuenta productos, contados,
     *   sin contar, faltan y sobran.
     */
    public function test_laHojaTieneLasZonasDeUnAlbaranYSuResumen(): void
    {
        $enCreacion = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])], ['id' => ':h', 'accion' => 'editar']);
        $enConteo = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->producto('Higo', 2),
            ...$this->hoja('En conteo', [':p1', ':p2', ':p3'], [['stockActual' => 5, 'stockFinal' => 4], ['stockActual' => 3, 'stockFinal' => 6], ['stockActual' => 2]])], ['id' => ':h', 'accion' => 'editar']);
        $contada = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3),
            ...$this->hoja('Contada', [':p1', ':p2'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado'], ['stockActual' => 3, 'stockFinal' => 6, 'estado' => 'Contado']]),
            "UPDATE stocksRegularizacion SET stockModif = stockFinal - stockActual WHERE idstocksRegularizaciont = :h"], ['id' => ':h']);

        self::assertStringContainsString('Volver', $enCreacion, 'El enlace de volver de los documentos');
        self::assertStringContainsString('Volver', $contada);
        self::assertStringContainsString('Creado por', $enCreacion);
        self::assertStringContainsString('id="idsHojaConteo"', $enCreacion);
        self::assertLessThan(strpos($enCreacion, 'id="resumenHojaConteo"'), strpos($enCreacion, 'id="idsHojaConteo"'), 'Añadir en bloque, dentro de la cabecera, antes del resumen de su lado');
        self::assertLessThan(strpos($enCreacion, 'id="Row0"'), strpos($enCreacion, 'id="resumenHojaConteo"'), 'El resumen, arriba, antes de la fila de entrada');
        self::assertStringContainsString('placeholder="Contado"', $enConteo);
        // En creación, «Iniciar conteo» y no «Imprimir»; en conteo, «Imprimir» (TQB/CC-2026-053, antes TQB/CC-2026-049)
        self::assertStringContainsString('iniciarConteoHojaConteo(', $enCreacion);
        self::assertStringNotContainsString('imprimirHojaConteo(', $enCreacion);
        self::assertStringContainsString('imprimirHojaConteo(', $enConteo);
        self::assertStringNotContainsString('Dar por terminada', $enCreacion);
        self::assertStringContainsString('Guardar (Alt+G)', $enConteo);
        self::assertStringContainsString('Dar por terminada', $enConteo);
        self::assertStringNotContainsString('empezarHojaConteo(', $enConteo);
        self::assertStringContainsString('id="resumenHojaConteo"', $contada);
        self::assertMatchesRegularExpression('#Productos</td>\s*<td>2</td>#', $contada);
        self::assertMatchesRegularExpression('#Contados</td>\s*<td>2</td>#', $contada);
        self::assertMatchesRegularExpression('#Sin contar</td>\s*<td>0</td>#', $contada);
        self::assertMatchesRegularExpression('#Unidades que faltan</td>\s*<td>1</td>#', $contada);
        self::assertMatchesRegularExpression('#Unidades que sobran</td>\s*<td>3</td>#', $contada);
        self::assertStringNotContainsString('Guardar (Alt+G)', $contada);
    }

    /**
     * @comportamiento El motivo de la hoja se guarda, como texto, solo en una hoja en creación y con la acción Crear; en
     *   conteo, sin la acción o sin sesión, se rechaza y no cambia.
     */
    public function test_elMotivoSeGuardaSoloEnCreacion(): void
    {
        $consultas = ['motivo' => 'SELECT motivo FROM stocksRegularizaciont WHERE id = :h'];
        $texto = 'Merma del lunes <b> "fruta"';
        $bien = $this->ejecutar(['pulsado' => 'guardarMotivoHojaConteo', 'id' => ':h', 'motivo' => $texto],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])], true, [], $consultas);
        $enConteo = $this->ejecutar(['pulsado' => 'guardarMotivoHojaConteo', 'id' => ':h', 'motivo' => 'Otro'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'])], true, [], $consultas);
        $sinAccion = $this->ejecutar(['pulsado' => 'guardarMotivoHojaConteo', 'id' => ':h', 'motivo' => 'Otro'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1']), $this->quitarPermiso('Crear')], true, [], $consultas);
        $sinSesion = $this->ejecutar(['pulsado' => 'guardarMotivoHojaConteo', 'id' => ':h', 'motivo' => 'Otro'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])], false, [], $consultas);

        self::assertTrue($bien['respuesta']['ok'] ?? null, $bien['errores'] . json_encode($bien['respuesta']));
        self::assertSame($texto, $bien['consultas']['motivo']);
        foreach (['en conteo' => $enConteo, 'sin la acción' => $sinAccion, 'sin sesión' => $sinSesion] as $caso => $peticion) {
            self::assertFalse($peticion['respuesta']['ok'] ?? false, $caso);
            self::assertNull($peticion['consultas']['motivo'], $caso);
        }
    }

    /**
     * @comportamiento El motivo sale en la cabecera —editable al editar una hoja en creación, de solo lectura en los
     *   demás casos— y en la lista, escapado, y la búsqueda de la lista lo encuentra.
     */
    public function test_elMotivoSeVeEnLaHojaYEnLaLista(): void
    {
        $sinHojas = ['DELETE FROM stocksRegularizacion WHERE idstocksRegularizaciont IS NOT NULL', 'DELETE FROM stocksRegularizaciont'];
        $conMotivo = "UPDATE stocksRegularizaciont SET motivo = 'Merma <b>' WHERE id = :h";
        $preparacion = [...$sinHojas, ...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado']]),
            ...$this->hoja('En creación', [':p1']), $conMotivo];
        $editar = $this->pintar('hojaConteo.php', $preparacion, ['id' => ':h', 'accion' => 'editar']);
        $ver = $this->pintar('hojaConteo.php', $preparacion, ['id' => ':h']);
        $lista = $this->pintar('ListaArticulosRegularizacion.php', $preparacion);
        $buscada = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['buscar' => 'Merma']);

        self::assertMatchesRegularExpression('#<input type="text" id="motivoHojaConteo"[^>]*value="Merma &lt;b&gt;"[^>]*onchange="guardarMotivoHojaConteo\(#', $editar);
        self::assertMatchesRegularExpression('#<input type="text" id="motivoHojaConteo"[^>]*value="Merma &lt;b&gt;"[^>]*readonly#', $ver);
        self::assertStringContainsString('<td>Merma &lt;b&gt;</td>', $lista);
        self::assertStringNotContainsString('Merma <b>', $lista);
        self::assertSame(2, substr_count($lista, 'class="check_hoja"'));
        self::assertSame(1, substr_count($buscada, 'class="check_hoja"'), 'La búsqueda encuentra la hoja por su motivo');
    }

    /**
     * @comportamiento Desde un informe, la hoja se crea en creación, de tipo «POSStock», con cada producto una vez y
     *   el porqué de cada uno; sin productos, con otro tipo o sin la acción Crear, se rechaza.
     */
    public function test_laHojaSeCreaDesdeUnInformeConElPorqueDeCadaProducto(): void
    {
        $consultas = [
            'hoja' => "SELECT CONCAT(estado, '|', tipoConteo) FROM stocksRegularizaciont WHERE id = (SELECT MAX(id) FROM stocksRegularizaciont)",
            'lineas' => "SELECT GROUP_CONCAT(CONCAT(idArticulo, ':', IFNULL(porQue, '')) ORDER BY idArticulo SEPARATOR ',') FROM stocksRegularizacion WHERE idstocksRegularizaciont = (SELECT MAX(id) FROM stocksRegularizaciont)",
        ];
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3)];
        $bien = $this->ejecutar(['pulsado' => 'crearHojaConteoDesdeInforme', 'tipo' => 'POSStock', 'ids_articulos' => ':p1,:p2,:p1',
            'por_que' => '{":p1": "El stock está en negativo", ":p2": "Puede haberse quedado sin stock"}'], $preparacion, true, [], $consultas);
        $antes = $this->hojasAntes();
        $sinProductos = $this->ejecutar(['pulsado' => 'crearHojaConteoDesdeInforme', 'tipo' => 'POSStock', 'ids_articulos' => ''], $preparacion);
        $otroTipo = $this->ejecutar(['pulsado' => 'crearHojaConteoDesdeInforme', 'tipo' => 'Otro', 'ids_articulos' => ':p1'], $preparacion);
        $sinAccion = $this->ejecutar(['pulsado' => 'crearHojaConteoDesdeInforme', 'tipo' => 'POSStock', 'ids_articulos' => ':p1'], [...$preparacion, $this->quitarPermiso('Crear')]);

        self::assertTrue($bien['respuesta']['ok'] ?? null, $bien['errores'] . json_encode($bien['respuesta']));
        self::assertGreaterThan(0, (int) ($bien['respuesta']['id'] ?? 0));
        self::assertSame('En creación|POSStock', $bien['consultas']['hoja']);
        self::assertSame($bien['ids'][':p1'] . ':El stock está en negativo,' . $bien['ids'][':p2'] . ':Puede haberse quedado sin stock', $bien['consultas']['lineas']);
        foreach (['sin productos' => $sinProductos, 'otro tipo' => $otroTipo, 'sin la acción' => $sinAccion] as $caso => $peticion) {
            self::assertFalse($peticion['respuesta']['ok'] ?? false, $caso);
        }
        self::assertSame($antes, $this->hojasAntes(), 'Ningún rechazo deja una hoja');
    }

    /**
     * @comportamiento Aplicar un producto contado suma la diferencia del conteo al stock de hoy —no pone lo contado—, y
     *   deja un aplicado abierto, sin hoja, con su motivo y el conteo del que sale.
     */
    public function test_aplicarSumaLaDiferenciaDelConteoAlStockDeHoy(): void
    {
        // Se contaron 3 con 5 en el programa (faltan 2); desde entonces el stock subió a 8 por otras entradas.
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Investigación'],
            [...$this->producto('Kiwi', 8), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']])], true, [], [
                'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
                'aplicado' => "SELECT CONCAT(estado, '|', IFNULL(idstocksRegularizaciont, 'sin hoja'), '|', origen, '|', idConteo = :l1, '|', stockModif, '|', idUsuario) FROM stocksRegularizacion WHERE idArticulo = :p1 AND idConteo IS NOT NULL",
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame(6.0, (float) $peticion['consultas']['stock']);
        self::assertSame('Activo|sin hoja|Investigación|1|-2.000000|' . $this->idUsuario, $peticion['consultas']['aplicado']);
    }

    /**
     * @comportamiento No se aplica un conteo ya aplicado, el de un producto con un aplicado abierto, el de una hoja que no
     *   está contada ni el que no tiene diferencia; ni sin sesión o sin el permiso de regularizar. Nada cambia.
     */
    public function test_aplicarSeRechazaSinCambiarNada(): void
    {
        $contada = fn (float $final) => [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => $final, 'estado' => 'Contado']])];
        $consultas = ['stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1'];
        $casos = [
            'ya aplicado' => [[...$contada(3), "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado, origen, idConteo) VALUES (:p1, :tienda, NOW(), 5, -2, 3, :usuario, 'Borrado', 'Directo', :l1)"], true],
            'aplicado abierto del producto' => [[...$contada(3), $this->ajusteAntiguo()], true],
            'hoja en conteo' => [[...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Sin contar']])], true],
            'sin diferencia' => [$contada(5), true],
            'sin el permiso de regularizar' => [[...$contada(3), "UPDATE permisos SET permiso = 0 WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'ListaProductos.php' AND accion = 'regularizar'"], true],
            'sin sesión' => [$contada(3), false],
        ];
        foreach ($casos as $caso => [$preparacion, $conSesion]) {
            $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'], $preparacion, $conSesion, [], $consultas);

            self::assertFalse($peticion['respuesta']['ok'] ?? false, $caso);
            self::assertSame(5.0, (float) $peticion['consultas']['stock'], $caso);
        }
    }

    /**
     * @comportamiento Aplicar la hoja crea un aplicado por cada producto que se puede aplicar, y salta los que no tienen
     *   diferencia o ya tienen un aplicado abierto; dice cuántos aplica y cuántos salta.
     */
    public function test_aplicarLaHojaAplicaCadaProductoYSaltaLosQueNoSePueden(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarHojaConteo', 'id' => ':h', 'origen' => 'Validación'],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->producto('Higo', 2),
                "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado) VALUES (:p3, :tienda, NOW(), 2, 0, 2, :usuario, 'Activo')",
                ...$this->hoja('Contada', [':p1', ':p2', ':p3'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado'], ['stockActual' => 3, 'stockFinal' => 3, 'estado' => 'Contado'], ['stockActual' => 2, 'stockFinal' => 4, 'estado' => 'Contado']])], true, [], [
                'kiwi' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
                'higo' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p3',
                'aplicados' => 'SELECT COUNT(*) FROM stocksRegularizacion WHERE idConteo IN (:l1, :l2, :l3)',
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame([1, 2], [$peticion['respuesta']['aplicados'] ?? null, $peticion['respuesta']['saltados'] ?? null]);
        self::assertSame(3.0, (float) $peticion['consultas']['kiwi']);
        self::assertSame(2.0, (float) $peticion['consultas']['higo'], 'Con un aplicado abierto, se salta');
        self::assertSame('1', $peticion['consultas']['aplicados']);
    }

    /**
     * @comportamiento Aplicar la hoja dice por qué salta cada producto: los productos, agrupados por su motivo.
     */
    public function test_aplicarLaHojaDicePorQueSaltaCadaProducto(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarHojaConteo', 'id' => ':h', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->producto('Higo', 2),
                "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado) VALUES (:p3, :tienda, NOW(), 2, 0, 2, :usuario, 'Activo')",
                ...$this->hoja('Contada', [':p1', ':p2', ':p3'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado'], ['stockActual' => 3, 'stockFinal' => 3, 'estado' => 'Contado'], ['stockActual' => 2, 'stockFinal' => 4, 'estado' => 'Contado']])], true);

        self::assertSame([
            'El producto no tiene diferencia que aplicar.' => ['Pera'],
            'El producto tiene un aplicado abierto: hay que resolverlo antes de aplicar otro.' => ['Higo'],
        ], $peticion['respuesta']['saltadosPorMotivo'] ?? null, json_encode($peticion['respuesta']));
    }

    /**
     * @comportamiento Aplicar rechaza un producto con un ticket, un albarán de venta o un albarán de compra con fecha entre
     *   la hora de inicio y la de fin de la hoja: la diferencia contaría ese movimiento dos veces. El stock no cambia, no
     *   queda aplicado y el motivo lo dice.
     */
    public function test_aplicarSeRechazaSiElProductoTuvoUnMovimientoDuranteElConteo(): void
    {
        foreach (['un ticket' => 'ticket', 'un albarán de venta' => 'albaranVenta', 'un albarán de compra' => 'albaranCompra'] as $caso => $tipo) {
            $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
                [...$this->producto('Kiwi', 5), ...$this->hojaConHoras([':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]), ...$this->movimiento($tipo, '2026-11-27 09:30:00')], true, [], [
                    'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
                    'aplicados' => 'SELECT COUNT(*) FROM stocksRegularizacion WHERE idConteo = :l1',
                    'movimientos' => 'SELECT ' . $this->lineasDeMovimiento(),
                ]);

            self::assertSame('1', $peticion['consultas']['movimientos'], $caso . ': el movimiento se sembró');
            self::assertFalse($peticion['respuesta']['ok'] ?? true, $caso . ': ' . json_encode($peticion['respuesta']));
            self::assertStringContainsString('Durante el conteo hubo un movimiento', (string) ($peticion['respuesta']['motivo'] ?? ''), $caso);
            self::assertSame(5.0, (float) $peticion['consultas']['stock'], $caso);
            self::assertSame('0', $peticion['consultas']['aplicados'], $caso);
        }
    }

    /**
     * @comportamiento Un movimiento anterior al inicio o posterior al fin de la hoja no impide aplicar: el conteo ya estaba
     *   hecho, o aún no había empezado, y la diferencia se suma al stock de hoy como siempre.
     */
    public function test_aplicarSeAplicaSiElMovimientoEsAntesODespuesDelConteo(): void
    {
        foreach (['antes' => '2026-11-27 08:00:00', 'después' => '2026-11-27 11:00:00'] as $caso => $fecha) {
            $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
                [...$this->producto('Kiwi', 5), ...$this->hojaConHoras([':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]),
                    ...$this->movimiento('ticket', $fecha), ...$this->movimiento('albaranCompra', $fecha, 9002)], true, [], [
                    'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
                    'movimientos' => 'SELECT ' . $this->lineasDeMovimiento(),
                ]);

            self::assertSame('2', $peticion['consultas']['movimientos'], $caso . ': los dos movimientos se sembraron');
            self::assertTrue($peticion['respuesta']['ok'] ?? null, $caso . ': ' . $peticion['errores'] . json_encode($peticion['respuesta']));
            self::assertSame(3.0, (float) $peticion['consultas']['stock'], $caso);
        }
    }

    /**
     * @comportamiento La fecha de un albarán de compra la teclea quien lo guarda: si su fecha cae fuera de la ventana pero
     *   se guardó —`fechaModificacion`— durante el conteo, también cuenta.
     */
    public function test_unAlbaranDeCompraGuardadoDuranteElConteoTambienCuenta(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->hojaConHoras([':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]),
                ...$this->movimiento('albaranCompra', '2026-11-26 00:00:00', 9001, ['fechaModificacion' => '2026-11-27 09:30:00'])], true, [], [
                'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
                'movimientos' => 'SELECT ' . $this->lineasDeMovimiento(),
            ]);

        self::assertSame('1', $peticion['consultas']['movimientos'], 'El movimiento se sembró');
        self::assertFalse($peticion['respuesta']['ok'] ?? true, json_encode($peticion['respuesta']));
        self::assertSame(5.0, (float) $peticion['consultas']['stock']);
    }

    /**
     * @comportamiento No cuentan una línea de ticket que no está «Activo» ni un movimiento de otra tienda: se aplica.
     */
    public function test_lasLineasInactivasYLasDeOtraTiendaNoCuentan(): void
    {
        $consultas = ['stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1', 'movimientos' => 'SELECT ' . $this->lineasDeMovimiento()];
        $casos = [
            'línea de ticket no activa' => $this->movimiento('ticket', '2026-11-27 09:30:00', 9001, ['estadoLinea' => 'Borrada']),
            'ticket de otra tienda' => [...$this->otraTienda(), ...$this->movimiento('ticket', '2026-11-27 09:30:00', 9001, ['tienda' => '(SELECT MAX(idTienda) FROM tiendas)'])],
        ];
        foreach ($casos as $caso => $movimiento) {
            $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
                [...$this->producto('Kiwi', 5), ...$this->hojaConHoras([':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]), ...$movimiento], true, [], $consultas);

            self::assertSame('1', $peticion['consultas']['movimientos'], $caso . ': el movimiento se sembró');
            self::assertTrue($peticion['respuesta']['ok'] ?? null, $caso . ': ' . $peticion['errores'] . json_encode($peticion['respuesta']));
            self::assertSame(3.0, (float) $peticion['consultas']['stock'], $caso);
        }
    }

    /**
     * @comportamiento Una hoja sin hora de inicio o de fin no tiene ventana: no se comprueba nada y se aplica como siempre.
     */
    public function test_unaHojaSinHorasNoComprueba(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]), ...$this->movimiento('ticket', '2026-11-27 09:30:00')], true, [], [
                'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
                'movimientos' => 'SELECT ' . $this->lineasDeMovimiento(),
            ]);

        self::assertSame('1', $peticion['consultas']['movimientos'], 'El movimiento se sembró');
        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame(3.0, (float) $peticion['consultas']['stock']);
    }

    /**
     * TQB/CC-2026-046.
     *
     * @comportamiento Un producto contado con tarjeta se compara con el stock del momento de guardarlo: solo lo rechaza un
     *   movimiento mientras su tarjeta estaba abierta (de `cuentaDesde` a `fechaConteo`), no uno del resto de la hoja.
     */
    public function test_contadoConTarjetaSoloCuentaElMovimientoMientrasSeContaba(): void
    {
        $consultas = ['stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1', 'movimientos' => 'SELECT ' . $this->lineasDeMovimiento()];
        foreach (['antes de abrir la tarjeta' => ['2026-11-27 09:30:00', true], 'después de guardarla' => ['2026-11-27 09:50:00', true],
            'con la tarjeta abierta' => ['2026-11-27 09:42:00', false]] as $caso => [$fecha, $seAplica]) {
            $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
                [...$this->producto('Kiwi', 5), ...$this->hojaConHoras([':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]),
                    ...$this->contadoConTarjeta('2026-11-27 09:40:00', '2026-11-27 09:45:00'), ...$this->movimiento('ticket', $fecha)], true, [], $consultas);

            self::assertSame('1', $peticion['consultas']['movimientos'], $caso . ': el movimiento se sembró');
            if ($seAplica) {
                self::assertTrue($peticion['respuesta']['ok'] ?? null, $caso . ': ' . $peticion['errores'] . json_encode($peticion['respuesta']));
                self::assertSame(3.0, (float) $peticion['consultas']['stock'], $caso);
            } else {
                self::assertStringContainsString('Durante el conteo hubo un movimiento', (string) ($peticion['respuesta']['motivo'] ?? ''), $caso);
                self::assertSame(5.0, (float) $peticion['consultas']['stock'], $caso);
            }
        }
    }

    /**
     * TQB/CC-2026-046.
     *
     * @comportamiento Un conteo de tarjeta sin la hora en que se abrió (guardado antes del cambio) se mira en toda la hoja,
     *   como siempre.
     */
    public function test_contadoConTarjetaSinReservaSeMiraEnTodaLaHoja(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->hojaConHoras([':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]),
                ...$this->contadoConTarjeta(null, '2026-11-27 09:45:00'), ...$this->movimiento('ticket', '2026-11-27 09:30:00')], true, [], [
                'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
            ]);

        self::assertStringContainsString('Durante el conteo hubo un movimiento', (string) ($peticion['respuesta']['motivo'] ?? ''), json_encode($peticion['respuesta']));
        self::assertSame(5.0, (float) $peticion['consultas']['stock']);
    }

    /**
     * @comportamiento Aplicar la hoja aplica el producto sin movimientos y salta el que los tuvo durante el conteo, con el
     *   motivo y su nombre.
     */
    public function test_aplicarLaHojaSaltaElProductoConMovimientosYDiceElPorQue(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarHojaConteo', 'id' => ':h', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 4),
                ...$this->hojaConHoras([':p1', ':p2'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado'], ['stockActual' => 4, 'stockFinal' => 2, 'estado' => 'Contado']]),
                ...$this->movimiento('ticket', '2026-11-27 09:30:00', 9001, ['producto' => ':p1'])], true, [], [
                'kiwi' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
                'pera' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p2',
                'movimientos' => 'SELECT ' . $this->lineasDeMovimiento(),
            ]);

        self::assertSame('1', $peticion['consultas']['movimientos'], 'El movimiento se sembró');
        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame([1, 1], [$peticion['respuesta']['aplicados'] ?? null, $peticion['respuesta']['saltados'] ?? null]);
        self::assertSame(['Durante el conteo hubo un movimiento de este producto: cuéntalo otro día.' => ['Kiwi']], $peticion['respuesta']['saltadosPorMotivo'] ?? null);
        self::assertSame(5.0, (float) $peticion['consultas']['kiwi']);
        self::assertSame(2.0, (float) $peticion['consultas']['pera']);
    }

    /**
     * @comportamiento El modal de la ficha registra siempre el conteo, como una hoja «Ficha» contada; con el permiso de
     *   regularizar, además lo aplica, como Directo; sin él, o con un aplicado abierto del producto, no toca el stock.
     */
    public function test_elModalRegistraElConteoYConElPermisoLoAplica(): void
    {
        $consultas = [
            'hoja' => "SELECT CONCAT(h.tipoConteo, '|', h.estado, '|', r.estado, '|', r.stockActual, '|', r.stockFinal) FROM stocksRegularizaciont h JOIN stocksRegularizacion r ON r.idstocksRegularizaciont = h.id WHERE r.idArticulo = :p1 ORDER BY h.id DESC LIMIT 1",
            'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
            'aplicado' => "SELECT CONCAT(origen, '|', stockModif) FROM stocksRegularizacion WHERE idArticulo = :p1 AND idConteo IS NOT NULL",
        ];
        $conPermiso = $this->ejecutar(['pulsado' => 'grabarRegularizacion', 'idarticulo' => ':p1', 'stockReal' => '8'], $this->producto('Kiwi', 5), true, [], $consultas);
        $sinPermiso = $this->ejecutar(['pulsado' => 'grabarRegularizacion', 'idarticulo' => ':p1', 'stockReal' => '8'],
            [...$this->producto('Kiwi', 5), "UPDATE permisos SET permiso = 0 WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'ListaProductos.php' AND accion = 'regularizar'"], true, [], $consultas);
        $conAbierto = $this->ejecutar(['pulsado' => 'grabarRegularizacion', 'idarticulo' => ':p1', 'stockReal' => '8'], [...$this->producto('Kiwi', 5), $this->ajusteAntiguo()], true, [], $consultas);

        self::assertSame('Ficha|Contada|Contado|5.000000|8.000000', $conPermiso['consultas']['hoja'], $conPermiso['errores']);
        self::assertSame(8.0, (float) $conPermiso['consultas']['stock']);
        self::assertSame('Directo|3.000000', $conPermiso['consultas']['aplicado']);
        self::assertSame('Ficha|Contada|Contado|5.000000|8.000000', $sinPermiso['consultas']['hoja']);
        self::assertSame(5.0, (float) $sinPermiso['consultas']['stock']);
        self::assertNull($sinPermiso['consultas']['aplicado']);
        self::assertSame(5.0, (float) $conAbierto['consultas']['stock'], 'Con un aplicado abierto, no se aplica otro');
        self::assertNull($conAbierto['consultas']['aplicado']);
    }

    /**
     * @comportamiento Los aplicados abiertos se ven en su vista de la lista, con su motivo y sus días; y la hoja contada
     *   ofrece aplicar cada producto y la hoja entera.
     */
    public function test_losAplicadosAbiertosSeVenYLaHojaOfreceAplicar(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado, origen) VALUES (:pN, :tienda, DATE_SUB(NOW(), INTERVAL 3 DAY), 5, -1, 4, :usuario, 'Activo', 'Investigación')",
            ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']])];
        $lista = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1']);
        $hoja = $this->pintar('hojaConteo.php', $preparacion, ['id' => ':h']);

        self::assertStringContainsString('Aplicados abiertos', $lista);
        self::assertStringContainsString('<td>Investigación</td>', $lista);
        self::assertStringContainsString('<td>3</td>', $lista, 'Los días que lleva abierto');
        self::assertStringContainsString('aplicarConteoHoja(', $hoja);
        self::assertStringContainsString('aplicarHojaConteo(', $hoja);
    }

    /** @comportamiento Crear la hoja abre su incidencia «Contar la hoja nº N», sin asignar y con la hoja como documento; la hoja la guarda. */
    public function test_crearLaHojaAbreSuIncidenciaDelConteoSinAsignar(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'crearHojaConteo'], $this->producto('Kiwi', 5), true, [':p1'], [
            'incidencia' => "SELECT CONCAT(t.estado, '|', IFNULL(t.id_responsable, 'sin asignar'), '|', (SELECT mensaje FROM modulo_incidencia WHERE num_incidencia = t.id ORDER BY id LIMIT 1))"
                . ' FROM stocksRegularizaciont h JOIN modulo_incidenciat t ON t.id = h.idIncidencia WHERE h.id = (SELECT MAX(id) FROM stocksRegularizaciont)',
            'documentos' => "SELECT GROUP_CONCAT(DISTINCT CONCAT(a.vista, ':', a.id_documento)) FROM stocksRegularizaciont h JOIN modulo_incidencia a ON a.num_incidencia = h.idIncidencia WHERE h.id = (SELECT MAX(id) FROM stocksRegularizaciont) AND a.id_documento IS NOT NULL",
            'hoja' => 'SELECT MAX(id) FROM stocksRegularizaciont',
            'cuantas' => 'SELECT COUNT(*) FROM modulo_incidenciat',
        ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores']);
        self::assertSame('Abierta|sin asignar|Contar la hoja nº ' . $peticion['consultas']['hoja'], $peticion['consultas']['incidencia']);
        self::assertSame('hoja:' . $peticion['consultas']['hoja'], $peticion['consultas']['documentos']);
    }

    /** @comportamiento Dar la hoja por terminada o anularla resuelve su incidencia; el modal de la ficha, que nace contada, no abre ninguna. */
    public function test_terminarOAnularLaHojaResuelveSuIncidencia(): void
    {
        $abierta = $this->ejecutar(['pulsado' => 'crearHojaConteo'], $this->producto('Kiwi', 5), true, [':p1'], []);
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5, 'stockFinal' => 2]]),
            "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00', fechaFinal = '2026-11-27 09:30:00' WHERE id = :h"];
        $conIncidencia = array_merge($preparacion, [
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (900001, 'Abierta', NULL, :usuario, NOW(), 'mod_producto', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES (900001, NOW(), :usuario, 'mod_producto', 'hoja', :h, 'Contar', '{}', 'Abierta')",
            'UPDATE stocksRegularizaciont SET idIncidencia = 900001 WHERE id = :h',
        ]);
        $estado = ['estado' => 'SELECT estado FROM modulo_incidenciat WHERE id = 900001'];
        $terminar = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'], $conIncidencia, true, [], $estado);
        $anular = $this->ejecutar(['pulsado' => 'anularHojaConteo', 'id' => ':h'], $conIncidencia, true, [], $estado);
        $modal = $this->ejecutar(['pulsado' => 'grabarRegularizacion', 'idarticulo' => ':p1', 'stockReal' => '8'], $this->producto('Kiwi', 5), true, [], [
            'cuantas' => "SELECT COUNT(*) FROM modulo_incidencia WHERE dedonde = 'mod_producto' AND mensaje LIKE 'Contar la hoja%'",
        ]);

        self::assertTrue($abierta['respuesta']['ok'] ?? null, $abierta['errores']);
        self::assertSame('Resuelta', $terminar['consultas']['estado'], $terminar['errores']);
        self::assertSame('Resuelta', $anular['consultas']['estado'], $anular['errores']);
        self::assertSame('0', $modal['consultas']['cuantas'], 'El modal no abre la incidencia del conteo');
    }

    /**
     * TQB/CC-2026-048.
     *
     * @comportamiento Al terminar, el paso que resuelve la incidencia de la hoja dice el resultado, con las cuentas del
     *   «Resumen» de la hoja: productos, contados, cuántos con diferencia y lo que falta y sobra.
     */
    public function test_terminarResuelveLaIncidenciaConElResultado(): void
    {
        $casos = [
            'con faltas y sobras' => [[['stockActual' => 5, 'stockFinal' => 2], ['stockActual' => 3, 'stockFinal' => 4.5], ['stockActual' => 2, 'stockFinal' => 2], []],
                'La hoja se dio por terminada: 4 productos, 3 contados, 2 con diferencia (faltan 3, sobran 1,5).'],
            'sin diferencias' => [[['stockActual' => 5, 'stockFinal' => 5], []], 'La hoja se dio por terminada: 2 productos, 1 contado, ninguno con diferencia.'],
            'solo sobras' => [[['stockActual' => 1, 'stockFinal' => 1.25]], 'La hoja se dio por terminada: 1 producto, 1 contado, 1 con diferencia (sobran 0,25).'],
        ];
        foreach ($casos as $caso => [$lineas, $esperado]) {
            $productos = [];
            $siembra = [];
            foreach (array_keys($lineas) as $i) {
                $siembra = [...$siembra, ...$this->producto('Producto ' . $i, 5)];
                $productos[] = ':p' . ($i + 1);
            }
            $peticion = $this->ejecutar(['pulsado' => 'terminarHojaConteo', 'id' => ':h'], [...$siembra, ...$this->hoja('En conteo', $productos, $lineas),
                "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00', fechaFinal = '2026-11-27 09:30:00' WHERE id = :h",
                "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (900081, 'Abierta', NULL, :usuario, NOW(), 'mod_producto', NOW())",
                "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES (900081, NOW(), :usuario, 'mod_producto', 'hoja', :h, 'Contar', '{}', 'Abierta')",
                'UPDATE stocksRegularizaciont SET idIncidencia = 900081 WHERE id = :h'], true, [], [
                'estado' => 'SELECT estado FROM modulo_incidenciat WHERE id = 900081',
                'paso' => 'SELECT mensaje FROM modulo_incidencia WHERE num_incidencia = 900081 ORDER BY id DESC LIMIT 1',
            ]);

            self::assertTrue($peticion['respuesta']['ok'] ?? null, $caso . ': ' . $peticion['errores'] . json_encode($peticion['respuesta']));
            self::assertSame('Resuelta', $peticion['consultas']['estado'], $caso);
            self::assertSame($esperado, $peticion['consultas']['paso'], $caso);
        }
    }

    /** @comportamiento Aplicar abre una incidencia por producto aplicado, con quien aplica, y el aplicado, el producto y la hoja como documentos (el aplicado, desde `TQB/CC-2026-040`). */
    public function test_aplicarAbreUnaIncidenciaPorProducto(): void
    {
        $consultas = [
            'incidencia' => "SELECT CONCAT(t.estado, '|', t.id_responsable) FROM stocksRegularizacion r JOIN modulo_incidenciat t ON t.id = r.idIncidencia WHERE r.idArticulo = :p1 AND r.idConteo IS NOT NULL",
            'documentos' => "SELECT GROUP_CONCAT(DISTINCT CONCAT(a.vista, ':', a.id_documento) ORDER BY a.vista) FROM stocksRegularizacion r JOIN modulo_incidencia a ON a.num_incidencia = r.idIncidencia WHERE r.idArticulo = :p1 AND r.idConteo IS NOT NULL AND a.id_documento IS NOT NULL",
            'producto' => 'SELECT :p1',
            'hoja' => 'SELECT :h',
            'aplicado' => 'SELECT id FROM stocksRegularizacion WHERE idConteo = :l1',
        ];
        $preparacion = [...$this->producto('Kiwi', 8), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']])];
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Investigación'], $preparacion, true, [], $consultas);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('Abierta|' . $this->idUsuario, $peticion['consultas']['incidencia']);
        self::assertSame('aplicado:' . $peticion['consultas']['aplicado'] . ',hoja:' . $peticion['consultas']['hoja'] . ',producto:' . $peticion['consultas']['producto'], $peticion['consultas']['documentos']);
    }

    /** @comportamiento «Aplicar la hoja» abre una incidencia por cada producto que aplica y ninguna por el que salta; el modal, solo con el permiso. */
    public function test_aplicarLaHojaYElModalAbrenSoloLasQueAplican(): void
    {
        $uno = ['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado'];
        $igual = ['stockActual' => 4, 'stockFinal' => 4, 'estado' => 'Contado'];
        $consultas = ['incidencias' => 'SELECT COUNT(*) FROM stocksRegularizacion WHERE idIncidencia IS NOT NULL', 'nuevas' => 'SELECT COUNT(DISTINCT idIncidencia) FROM stocksRegularizacion WHERE idIncidencia IS NOT NULL'];
        $hoja = $this->ejecutar(['pulsado' => 'aplicarHojaConteo', 'id' => ':h', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 4), ...$this->hoja('Contada', [':p1', ':p2'], [$uno, $igual])], true, [], $consultas);
        $conPermiso = $this->ejecutar(['pulsado' => 'grabarRegularizacion', 'idarticulo' => ':p1', 'stockReal' => '8'], $this->producto('Kiwi', 5), true, [], $consultas);
        $sinPermiso = $this->ejecutar(['pulsado' => 'grabarRegularizacion', 'idarticulo' => ':p1', 'stockReal' => '8'],
            [...$this->producto('Kiwi', 5), "UPDATE permisos SET permiso = 0 WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'ListaProductos.php' AND accion = 'regularizar'"], true, [], $consultas);

        self::assertSame('1', $hoja['consultas']['incidencias'], $hoja['errores']);
        self::assertSame('1', $conPermiso['consultas']['incidencias'], $conPermiso['errores']);
        self::assertSame('0', $sinPermiso['consultas']['incidencias']);
    }

    /** @comportamiento La hoja enseña el botón de sus incidencias solo si tiene alguna, y la tarea las lista. */
    public function test_laHojaEnseñaSusIncidencias(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])];
        $conIncidencia = array_merge($preparacion, [
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (900002, 'Abierta', NULL, :usuario, NOW(), 'mod_producto', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES (900002, NOW(), :usuario, 'mod_producto', 'hoja', :h, 'Contar la hoja', '{}', '0')",
        ]);
        $sin = $this->pintar('hojaConteo.php', $preparacion, ['id' => ':h']);
        $con = $this->pintar('hojaConteo.php', $conIncidencia, ['id' => ':h']);
        $lista = $this->ejecutar(['pulsado' => 'abrirIncidenciasAdjuntas', 'id' => ':h'], $conIncidencia);

        self::assertStringNotContainsString('abrirIncidenciasHojaConteo', $sin);
        self::assertStringContainsString('abrirIncidenciasHojaConteo', $con);
        self::assertStringContainsString('900002', (string) ($lista['respuesta']['html'] ?? ''), $lista['errores']);
    }

    /** Un aplicado abierto de -5 con su incidencia, sobre un producto con stock 3, y el permiso de anular. */
    private function aplicadoAbierto(): array
    {
        return [...$this->producto('Kiwi', 3), ...$this->permisoAnular(1),
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (900003, 'Abierta', :usuario, :usuario, NOW(), 'mod_producto', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES (900003, NOW(), :usuario, 'mod_producto', 'producto', :p1, 'Averiguar', '{}', '0')",
            "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado, origen, idIncidencia) VALUES (:p1, :tienda, NOW(), 8, -5, 3, :usuario, 'Activo', 'Directo', 900003)"];
    }

    private function consultasAnular(): array
    {
        return ['estado' => 'SELECT estado FROM stocksRegularizacion WHERE idIncidencia = 900003', 'anulado' => 'SELECT anulado FROM stocksRegularizacion WHERE idIncidencia = 900003',
            'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1', 'incidencia' => 'SELECT estado FROM modulo_incidenciat WHERE id = 900003',
            'texto' => 'SELECT resolucion FROM stocksRegularizacion WHERE idIncidencia = 900003',
            'id' => 'SELECT id FROM stocksRegularizacion WHERE idIncidencia = 900003', 'suma' => 'SELECT COALESCE(SUM(stockModif - anulado), 0) FROM stocksRegularizacion WHERE idArticulo = :p1 AND estado = \'Activo\' AND idstocksRegularizaciont IS NULL'];
    }

    /** @comportamiento Anular un aplicado entero suma al stock lo que se había quitado, lo deja «Anulado» y resuelve su incidencia con lo escrito. */
    public function test_anularUnAplicadoEnteroDeshaceLaDiferencia(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'anularAplicado', 'idLinea' => ':l1', 'unidades' => '', 'texto' => 'Faltaba el albarán'], $this->aplicadoAbierto(), true, [], $this->consultasAnular());

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('Anulado', $peticion['consultas']['estado']);
        self::assertEquals(8.0, $peticion['consultas']['stock']);
        self::assertEquals(0.0, $peticion['consultas']['suma']);
        self::assertSame('Resuelta', $peticion['consultas']['incidencia']);
        self::assertStringContainsString('Faltaba el albarán', $peticion['consultas']['texto']);
    }

    /** @comportamiento Anular en parte deshace solo esas unidades: el aplicado sigue abierto con lo que queda, y su incidencia, abierta. */
    public function test_anularUnAplicadoEnParteDejaLoQueQueda(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'anularAplicado', 'idLinea' => ':l1', 'unidades' => '-2', 'texto' => 'Esas dos eran un albarán'], $this->aplicadoAbierto(), true, [], $this->consultasAnular());

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('Activo', $peticion['consultas']['estado']);
        self::assertEquals(-2.0, $peticion['consultas']['anulado']);
        self::assertEquals(5.0, $peticion['consultas']['stock']);
        self::assertEquals(-3.0, $peticion['consultas']['suma']);
        self::assertSame('Abierta', $peticion['consultas']['incidencia']);
    }

    /**
     * TQB/CC-2026-051.
     *
     * @comportamiento Anular en parte con la incidencia «En espera» la deja «En espera» y con su responsable: se sigue
     *   esperando el resto.
     */
    public function test_anularEnParteConservaElEnEspera(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'anularAplicado', 'idLinea' => ':l1', 'unidades' => '-2', 'texto' => 'El proveedor abona dos'],
            [...$this->aplicadoAbierto(), "UPDATE modulo_incidenciat SET estado = 'En espera' WHERE id = 900003"], true, [],
            $this->consultasAnular() + [
                'responsable' => 'SELECT id_responsable FROM modulo_incidenciat WHERE id = 900003',
                'paso' => 'SELECT mensaje FROM modulo_incidencia WHERE num_incidencia = 900003 ORDER BY id DESC LIMIT 1',
                'quien' => 'SELECT :usuario',
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('Activo', $peticion['consultas']['estado']);
        self::assertSame('En espera', $peticion['consultas']['incidencia']);
        self::assertSame($peticion['consultas']['quien'], $peticion['consultas']['responsable']);
        self::assertStringContainsString('El proveedor abona dos', $peticion['consultas']['paso']);
    }

    /** @comportamiento Anular se rechaza sin cambiar nada: sin texto, de más, con otro signo, sin permiso o sin sesión. */
    public function test_anularSeRechazaSinCambiarNada(): void
    {
        $casos = [
            'sin texto' => [['unidades' => '', 'texto' => ' '], $this->aplicadoAbierto(), true],
            'de más' => [['unidades' => '-6', 'texto' => 'x'], $this->aplicadoAbierto(), true],
            'otro signo' => [['unidades' => '2', 'texto' => 'x'], $this->aplicadoAbierto(), true],
            'sin número' => [['unidades' => 'dos', 'texto' => 'x'], $this->aplicadoAbierto(), true],
            'sin permiso' => [['unidades' => '', 'texto' => 'x'], [...$this->aplicadoAbierto(), ...$this->permisoAnular(0)], true],
            'sin sesión' => [['unidades' => '', 'texto' => 'x'], $this->aplicadoAbierto(), false],
        ];
        foreach ($casos as $nombre => [$formulario, $preparacion, $sesion]) {
            $peticion = $this->ejecutar(['pulsado' => 'anularAplicado', 'idLinea' => ':l1'] + $formulario, $preparacion, $sesion, [], $this->consultasAnular());
            self::assertNotTrue($peticion['respuesta']['ok'] ?? null, $nombre);
            self::assertSame('Activo', $peticion['consultas']['estado'] ?? 'Activo', $nombre);
            self::assertEquals(3.0, $peticion['consultas']['stock'] ?? 3.0, $nombre);
            self::assertSame('Abierta', $peticion['consultas']['incidencia'] ?? 'Abierta', $nombre);
        }
    }

    /** @comportamiento Un aplicado ya anulado no se anula otra vez: la doble pulsación no deshace dos veces la diferencia. */
    public function test_unAplicadoYaAnuladoNoSeAnulaOtraVez(): void
    {
        $yaAnulado = [...$this->aplicadoAbierto(), "UPDATE stocksRegularizacion SET estado = 'Anulado', anulado = -5 WHERE idIncidencia = 900003"];
        $peticion = $this->ejecutar(['pulsado' => 'anularAplicado', 'idLinea' => ':l1', 'unidades' => '', 'texto' => 'otra vez'], $yaAnulado, true, [], $this->consultasAnular());

        self::assertFalse($peticion['respuesta']['ok'] ?? null);
        self::assertEquals(3.0, $peticion['consultas']['stock']);
        self::assertSame('Abierta', $peticion['consultas']['incidencia']);
    }

    /** @comportamiento Si aplicar se rechaza no queda ninguna incidencia suelta. */
    public function test_unaAplicacionRechazadaNoDejaIncidencia(): void
    {
        $ajuste = ['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado'];
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 8), ...$this->hoja('Contada', [':p1'], [$ajuste]), $this->ajusteAntiguo()], true, [], ['cuantas' => 'SELECT COUNT(*) FROM modulo_incidencia WHERE dedonde = \'mod_producto\'']);

        self::assertFalse($peticion['respuesta']['ok'] ?? false);
        self::assertSame('0', $peticion['consultas']['cuantas']);
    }

    /** La acción Anular es nueva: la base la tiene tras «Reorganizar permisos»; aquí se da en la transacción. */
    private function permisoAnular(int $valor): array
    {
        return ["DELETE FROM permisos WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'hojaConteo.php' AND accion = 'Anular'",
            "INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (:usuario, 'mod_producto', 'hojaConteo.php', 'Anular', {$valor})"];
    }

    /** @comportamiento La lista de aplicados abiertos escribe el nombre del producto como texto, no como HTML (`TQB/CC-2026-015`). */
    public function test_laListaDeAplicadosEscapaElNombreDelProducto(): void
    {
        $lista = $this->pintar('ListaArticulosRegularizacion.php', [...$this->producto('<b>Kiwi</b>', 5), $this->ajusteAntiguo()], ['ajustes' => '1']);

        self::assertStringNotContainsString('<b>Kiwi</b>', $lista);
        self::assertStringContainsString('&lt;b&gt;Kiwi&lt;/b&gt;', $lista);
    }

    /** Un ajuste antiguo: una regularización activa del último producto, sin hoja. */
    /** Cuántas líneas de movimiento tiene el primer producto, para comprobar que la preparación las sembró. */
    private function lineasDeMovimiento(): string
    {
        return '(SELECT COUNT(*) FROM ticketslinea WHERE idArticulo = :p1) + (SELECT COUNT(*) FROM albclilinea WHERE idArticulo = :p1) + (SELECT COUNT(*) FROM albprolinea WHERE idArticulo = :p1)';
    }

    /** Una hoja contada, de las 09:00 a las 10:00 del 2026-11-27, con sus horas de inicio y de fin. */
    private function hojaConHoras(array $productos, array $lineas): array
    {
        return [...$this->hoja('Contada', $productos, $lineas),
            "UPDATE stocksRegularizaciont SET fechaInicio = '2026-11-27 09:00:00', fechaFinal = '2026-11-27 10:00:00' WHERE id = :h"];
    }

    /** TQB/CC-2026-046: la primera línea, contada con tarjeta: abierta a `$desde` (o sin reserva) y guardada a `$guardada`. */
    private function contadoConTarjeta(?string $desde, string $guardada): array
    {
        $cuentaDesde = $desde === null ? 'NULL' : "'{$desde}'";
        return ["UPDATE stocksRegularizacion SET idUsuarioCuenta = :usuario, cuentaDesde = {$cuentaDesde}, fechaConteo = '{$guardada}' WHERE id = :l1"];
    }

    /** Una segunda tienda, para un movimiento que no es de la de la sesión. */
    private function otraTienda(): array
    {
        return ["INSERT INTO tiendas (tipoTienda, razonsocial, nif, telefono, estado, NombreComercial, direccion, ano) VALUES ('principal', 'Otra tienda', 'X0000000Y', '000000000', 'Activo', 'Otra tienda', 'Sin direccion', '2026')"];
    }

    /**
     * Un movimiento del producto —un ticket, un albarán de venta o uno de compra—, con una línea, en la fecha indicada.
     * Opciones: `producto` (por defecto el último), `tienda`, `estadoLinea` y, en el de compra, `fechaModificacion`.
     */
    private function movimiento(string $tipo, string $fecha, int $numero = 9001, array $opciones = []): array
    {
        $producto = $opciones['producto'] ?? ':pN';
        $tienda = $opciones['tienda'] ?? ':tienda';
        $estadoLinea = $opciones['estadoLinea'] ?? 'Activo';
        $cliente = '(SELECT idClientes FROM clientes ORDER BY idClientes DESC LIMIT 1)';
        $alta = "INSERT INTO clientes (Nombre, estado) VALUES ('Cliente de pruebas', 'Activo')";
        if ($tipo === 'ticket') {
            return [$alta,
                "INSERT INTO ticketst (Numticket, Numtempticket, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES ({$numero}, {$numero}, '{$fecha}', {$tienda}, :usuario, {$cliente}, 'Cerrado', 'Efectivo', 0, 0)",
                "INSERT INTO ticketslinea (idticketst, Numticket, idArticulo, cref, ccodbar, cdetalle, ncant, nunidades, precioCiva, iva, nfila, estadoLinea) VALUES ((SELECT MAX(id) FROM ticketst), {$numero}, {$producto}, '', '', '', 1, 1, 1, 21, 1, '{$estadoLinea}')"];
        }
        if ($tipo === 'albaranVenta') {
            return [$alta,
                "INSERT INTO albclit (Numalbcli, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES ({$numero}, '{$fecha}', {$tienda}, :usuario, {$cliente}, 'Guardado', 'Efectivo', 0, 0)",
                "INSERT INTO albclilinea (idalbcli, Numalbcli, idArticulo, cdetalle, ncant, nunidades, estadoLinea, pvpSiva, precioCiva, iva, nfila) VALUES ((SELECT MAX(id) FROM albclit), {$numero}, {$producto}, 'Linea', 1, 1, '{$estadoLinea}', 1, 1, 21, 1)"];
        }
        $modificado = isset($opciones['fechaModificacion']) ? "'{$opciones['fechaModificacion']}'" : 'NULL';
        return ["INSERT INTO proveedores (nombrecomercial, razonsocial, nif, direccion, fecha_creado, estado) VALUES ('Proveedor mov', 'Proveedor mov SL', 'X8', 'Sin direccion', NOW(), 'Activo')",
            "INSERT INTO albprot (Numalbpro, Su_numero, Fecha, idTienda, idUsuario, idProveedor, estado, formaPago, entregado, total_siniva, total, fechaModificacion) VALUES ({$numero}, '', '{$fecha}', {$tienda}, :usuario, :v, 'Guardado', 'Efectivo', 0, 0, 0, {$modificado})",
            "INSERT INTO albprolinea (idalbpro, Numalbpro, idArticulo, ncant, nunidades, estadoLinea, ref_prov, costeSiva, iva, nfila) VALUES ((SELECT MAX(id) FROM albprot), {$numero}, {$producto}, 1, 1, '{$estadoLinea}', '', 1, 21, 1)"];
    }

    /** El máximo de aplicados abiertos por producto, guardado en la configuración del local (`TQB/CC-2026-032`). */
    private function maximoAplicados(int $maximo): array
    {
        return ["DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'",
            "INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'mod_producto_conteo', '{\"max_aplicados_abiertos\":\"{$maximo}\"}', NOW())"];
    }

    /**
     * Un aplicado sin hoja del primer producto. Opciones: `producto`, `tienda`, `estado` (Activo), `anulado` (0).
     * Se siembra después de la hoja, para que `:l1` siga siendo su primera línea.
     */
    private function aplicadoSinHoja(string $fecha, array $opciones = []): string
    {
        $producto = $opciones['producto'] ?? ':p1';
        $tienda = $opciones['tienda'] ?? ':tienda';
        $estado = $opciones['estado'] ?? 'Activo';
        $anulado = $opciones['anulado'] ?? 0;
        return "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado, origen, anulado) VALUES ({$producto}, {$tienda}, '{$fecha}', 8, -1, 7, :usuario, '{$estado}', 'Directo', {$anulado})";
    }

    /** Aplica el conteo de la línea de una hoja de las 09:00 a las 10:00 con lo sembrado antes; devuelve la respuesta y el stock. */
    private function aplicarConAplicados(array $antes, bool $conHoras = true): array
    {
        $hoja = $conHoras ? $this->hojaConHoras([':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']])
            : $this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]);
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5), ...$hoja, ...$antes], true, [],
            ['stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1']);

        return ['ok' => $peticion['respuesta']['ok'] ?? false, 'motivo' => (string) ($peticion['respuesta']['motivo'] ?? ''),
            'stock' => (float) $peticion['consultas']['stock'], 'detalle' => $peticion['errores'] . json_encode($peticion['respuesta'])];
    }

    /** @comportamiento Con el máximo por defecto (1, sin nada guardado) un aplicado abierto bloquea el producto, como siempre. */
    public function test_conElMaximoPorDefectoUnAplicadoAbiertoBloqueaElProducto(): void
    {
        $r = $this->aplicarConAplicados([$this->aplicadoSinHoja('2026-11-20 10:00:00')]);

        self::assertFalse($r['ok'], $r['detalle']);
        self::assertSame('El producto tiene un aplicado abierto: hay que resolverlo antes de aplicar otro.', $r['motivo']);
        self::assertSame(5.0, $r['stock']);
    }

    /** @comportamiento Con el máximo en 2 caben dos aplicados abiertos y el tercero se rechaza, con el número en el motivo. */
    public function test_conMaximoDosSeAdmitenDosAplicadosYElTerceroSeRechaza(): void
    {
        $uno = $this->aplicarConAplicados([...$this->maximoAplicados(2), $this->aplicadoSinHoja('2026-11-20 10:00:00')]);
        $dos = $this->aplicarConAplicados([...$this->maximoAplicados(2), $this->aplicadoSinHoja('2026-11-20 10:00:00'), $this->aplicadoSinHoja('2026-11-21 10:00:00')]);

        self::assertTrue($uno['ok'], $uno['detalle']);
        self::assertSame(3.0, $uno['stock']);
        self::assertFalse($dos['ok'], $dos['detalle']);
        self::assertStringContainsString('2 aplicados abiertos', $dos['motivo']);
        self::assertSame(5.0, $dos['stock']);
    }

    /** @comportamiento Con el máximo en 0 no hay tope. */
    public function test_conMaximoCeroNoHayTope(): void
    {
        $r = $this->aplicarConAplicados([...$this->maximoAplicados(0), ...array_map(fn (int $d) => $this->aplicadoSinHoja(sprintf('2026-11-%02d 10:00:00', $d)), [1, 2, 3, 4, 5])]);

        self::assertTrue($r['ok'], $r['detalle']);
        self::assertSame(3.0, $r['stock']);
    }

    /**
     * @comportamiento Con un máximo distinto de 1, un aplicado «Activo» o «Documentado», sin hoja, hecho desde el inicio de la
     *   hoja rechaza el conteo: esa corrección ya cuenta la misma diferencia.
     */
    public function test_conMasDeUnoUnAplicadoDesdeElInicioDeLaHojaRechaza(): void
    {
        foreach ([2, 0] as $maximo) {
            foreach (['Activo', 'Documentado'] as $estado) {
                $r = $this->aplicarConAplicados([...$this->maximoAplicados($maximo), $this->aplicadoSinHoja('2026-11-27 09:30:00', ['estado' => $estado])]);

                self::assertFalse($r['ok'], "máximo {$maximo}, {$estado}: " . $r['detalle']);
                self::assertStringContainsString('desde que empezó la hoja', $r['motivo'], "máximo {$maximo}, {$estado}");
                self::assertSame(5.0, $r['stock'], "máximo {$maximo}, {$estado}");
            }
        }
    }

    /**
     * @comportamiento No cuentan para el solape un aplicado anterior al inicio, uno anulado entero, uno de otra tienda ni uno de
     *   otro producto: el conteo se aplica.
     */
    public function test_conMasDeUnoLosAplicadosAnterioresAnuladosOAjenosNoCuentan(): void
    {
        $casos = [
            'anterior al inicio' => [$this->aplicadoSinHoja('2026-11-27 08:59:00', ['estado' => 'Documentado'])],
            'anulado entero' => [$this->aplicadoSinHoja('2026-11-27 09:30:00', ['estado' => 'Anulado', 'anulado' => -1])],
            'otra tienda' => [...$this->otraTienda(), $this->aplicadoSinHoja('2026-11-27 09:30:00', ['tienda' => '(SELECT MAX(idTienda) FROM tiendas)'])],
            'otro producto' => [$this->aplicadoSinHoja('2026-11-27 09:30:00', ['producto' => ':p2'])],
        ];
        foreach ($casos as $caso => $antes) {
            $r = $this->aplicarConAplicados([...$this->maximoAplicados(2), ...$antes]);

            self::assertTrue($r['ok'], $caso . ': ' . $r['detalle']);
            self::assertSame(3.0, $r['stock'], $caso);
        }
    }

    /** @comportamiento Una hoja sin hora de inicio no tiene desde cuándo comprobar: se aplica con un aplicado reciente. */
    public function test_conMasDeUnoUnaHojaSinInicioNoComprueba(): void
    {
        $r = $this->aplicarConAplicados([...$this->maximoAplicados(2), $this->aplicadoSinHoja('2026-11-27 09:30:00')], false);

        self::assertTrue($r['ok'], $r['detalle']);
        self::assertSame(3.0, $r['stock']);
    }

    /** @comportamiento Con dos aplicados abiertos del mismo producto, anular uno suma al stock solo lo suyo y deja el otro abierto. */
    public function test_conDosAplicadosAnularUnoDejaElOtro(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'anularAplicado', 'idLinea' => ':l1', 'unidades' => '', 'texto' => 'Faltaba el albarán'],
            [...$this->aplicadoAbierto(), $this->aplicadoSinHoja('2026-11-21 10:00:00')], true, [], $this->consultasAnular() + [
                'otro' => 'SELECT estado FROM stocksRegularizacion WHERE id = :l2',
                'abiertos' => "SELECT COUNT(*) FROM stocksRegularizacion WHERE idArticulo = :p1 AND estado = 'Activo' AND idstocksRegularizaciont IS NULL",
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('Anulado', $peticion['consultas']['estado']);
        self::assertEquals(8.0, $peticion['consultas']['stock']);
        self::assertSame('Activo', $peticion['consultas']['otro']);
        self::assertSame('1', $peticion['consultas']['abiertos']);
        self::assertEquals(-1.0, $peticion['consultas']['suma'], 'Queda la suma del otro');
    }

    /** Un proveedor Especial, los permisos de documentar y anular y dos «qué pasó» predefinidos —uno con ese proveedor como causa fija— en la configuración del local. */
    private function quePasoPredefinidos(): array
    {
        $json = str_replace("'", "''", json_encode(['que_paso' => [
            ['id' => 1, 'texto' => 'Diferencia de peso', 'causa' => 'proveedor::v'],
            ['id' => 2, 'texto' => 'Rotura en cámara', 'causa' => ''],
        ]], JSON_UNESCAPED_UNICODE));

        return ["INSERT INTO proveedores (nombrecomercial, razonsocial, nif, direccion, fecha_creado, estado) VALUES ('Mermas de peso', 'Mermas de peso SL', 'X9', 'Sin direccion', NOW(), 'Especial')",
            "DELETE FROM permisos WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'hojaConteo.php' AND accion IN ('Documentar', 'Anular')",
            "INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (:usuario, 'mod_producto', 'hojaConteo.php', 'Documentar', 1), (:usuario, 'mod_producto', 'hojaConteo.php', 'Anular', 1)",
            "DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'",
            "INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'mod_producto_conteo', '{$json}', NOW())"];
    }

    /** @comportamiento La lista de aplicados abiertos ofrece los «qué pasó» predefinidos y «Otro», con la causa fija de cada opción; sin opciones, como hoy (`TQB/CC-2026-033`). */
    public function test_laListaDeAbiertosOfreceLosQuePasoPredefinidos(): void
    {
        $con = $this->pintar('ListaArticulosRegularizacion.php', [...$this->aplicadoAbierto(), ...$this->quePasoPredefinidos()], ['ajustes' => '1']);
        $sin = $this->pintar('ListaArticulosRegularizacion.php', [...$this->aplicadoAbierto(), ...array_slice($this->quePasoPredefinidos(), 0, 3)], ['ajustes' => '1']);

        self::assertStringContainsString('id="quePasoDocumentar"', $con);
        self::assertStringContainsString('Diferencia de peso', $con);
        self::assertStringContainsString('Rotura en cámara', $con);
        self::assertMatchesRegularExpression('/<option value="1" data-causa="proveedor:\d+">Diferencia de peso/', $con);
        self::assertMatchesRegularExpression('/<option value="2" data-causa="">Rotura en cámara/', $con);
        self::assertMatchesRegularExpression('/<option value="0"[^>]*>Otro/', $con);
        self::assertStringContainsString('id="textoDocumentar"', $sin);
        self::assertStringNotContainsString('id="quePasoDocumentar"', $sin);
    }

    /** @comportamiento La orden `documentarAplicados` acepta la opción y el comentario: la causa es la de la opción y el texto, el de la opción y el comentario. */
    public function test_laOrdenDocumentarAplicadosAceptaUnaOpcionYSuComentario(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'documentarAplicados', 'ids' => ':l1', 'causa' => 'proveedor:0', 'opcion' => '1', 'texto' => 'Pesó menos'],
            [...$this->aplicadoAbierto(), ...$this->quePasoPredefinidos()], true, [], [
                'resolucion' => 'SELECT resolucion FROM stocksRegularizacion WHERE id = :l1',
                'causa' => 'SELECT t.idProveedor FROM albproltemporales t JOIN stocksRegularizacion r ON r.idTemporal = t.id WHERE r.id = :l1',
                'especial' => 'SELECT :v',
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame($peticion['consultas']['especial'], $peticion['consultas']['causa'], 'La causa es la de la opción, no la de la petición');
        self::assertSame('Diferencia de peso — Pesó menos', trim((string) $peticion['consultas']['resolucion']));
    }

    /** Una incidencia abierta con el número y el responsable dados (`NULL`, sin asignar). */
    private function incidenciaAbierta(int $numero, string $responsable): string
    {
        return "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES ({$numero}, 'Abierta', {$responsable}, :usuario, NOW(), 'mod_producto', NOW())";
    }

    /** Un aplicado del primer producto, con su conteo (`NULL`, sin conteo), su incidencia (`NULL`, sin ella) y su estado. */
    private function aplicadoDe(string $conteo, string $incidencia = 'NULL', string $estado = 'Activo', string $producto = ':p1'): string
    {
        return "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado, origen, idIncidencia, idConteo)"
            . " VALUES ({$producto}, :tienda, NOW(), 5, -1, 4, :usuario, '{$estado}', 'Directo', {$incidencia}, {$conteo})";
    }

    /** Sin los aplicados abiertos de la base, para que la lista enseñe solo los del caso; la transacción lo deshace. */
    private function sinAplicados(): string
    {
        return "DELETE FROM stocksRegularizacion WHERE estado = 'Activo' AND idstocksRegularizaciont IS NULL";
    }

    /** @return list<string> Las filas de los aplicados de la lista: las que llevan el botón del mayor. */
    private function filasDeAplicados(string $lista): array
    {
        preg_match_all('#<tr>.*?</tr>#s', $lista, $filas);
        return array_values(array_filter($filas[0], fn (string $fila) => str_contains($fila, 'boton-mayor')));
    }

    /**
     * @comportamiento La lista de aplicados enseña de cada uno su incidencia —número con enlace, responsable o «Sin
     *   asignar»— y su hoja de origen con enlace, «(anulada)» si lo está, o que es un ajuste antiguo; dos aplicados
     *   del mismo producto no se cruzan; ya no enseña el usuario ni el albarán; el nombre, como texto (`TQB/CC-2026-040`).
     */
    public function test_laListaDeAplicadosEnsenaSuIncidenciaYSuHoja(): void
    {
        $preparacion = [$this->sinAplicados(), ...$this->producto('Kiwi <b>', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado']]),
            $this->incidenciaAbierta(900011, ':usuario'), $this->incidenciaAbierta(900012, 'NULL'), $this->aplicadoDe(':l1', '900011'), $this->aplicadoDe('NULL', '900012')];
        $lista = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1']);
        $anulada = $this->pintar('ListaArticulosRegularizacion.php', [...$preparacion, "UPDATE stocksRegularizaciont SET estado = 'Anulada' WHERE id = :h"], ['ajustes' => '1']);
        $filas = $this->filasDeAplicados($lista);
        $deLaHoja = array_values(array_filter($filas, fn (string $fila) => str_contains($fila, 'hojaConteo.php?id=')));
        $sinHoja = array_values(array_filter($filas, fn (string $fila) => !str_contains($fila, 'hojaConteo.php?id=')));

        self::assertCount(2, $filas, $lista);
        self::assertCount(1, $deLaHoja);
        self::assertStringContainsString('incidencia.php?id=900011', $deLaHoja[0]);
        self::assertStringNotContainsString('900012', $deLaHoja[0]);
        self::assertStringContainsString('incidencia.php?id=900012', $sinHoja[0]);
        self::assertStringContainsString('Sin asignar', $sinHoja[0]);
        self::assertStringContainsString('Ajuste antiguo', $sinHoja[0]);
        self::assertStringContainsString('Kiwi &lt;b&gt;', $lista);
        self::assertStringNotContainsString('Kiwi <b>', $lista);
        self::assertStringNotContainsString('<th>idUsuario</th>', $lista);
        self::assertStringNotContainsString('<th>idAlbaran</th>', $lista);
        self::assertStringContainsString('(anulada)', $anulada);
    }

    /**
     * @comportamiento El enlace de un aplicado (`?id=N`, el documento «Aplicado» de su incidencia) enseña su fila si
     *   está abierto y, si ya no lo está, dice que está documentado o anulado y enlaza a su incidencia (`TQB/CC-2026-040`).
     */
    public function test_elEnlaceDeUnAplicadoDiceSuEstadoSiYaNoEstaAbierto(): void
    {
        $preparacion = [$this->sinAplicados(), ...$this->producto('Kiwi', 5), $this->incidenciaAbierta(900032, ':usuario'),
            $this->aplicadoDe('NULL'), $this->aplicadoDe('NULL', '900032', 'Documentado'), $this->aplicadoDe('NULL', 'NULL', 'Anulado')];

        $abierto = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['id' => ':l1']);
        $documentado = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['id' => ':l2']);
        $anulado = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['id' => ':l3']);

        self::assertCount(1, $this->filasDeAplicados($abierto), $abierto);
        self::assertStringNotContainsString('Este aplicado ya está', $abierto);
        self::assertStringContainsString('Este aplicado ya está documentado', $documentado);
        self::assertStringContainsString('incidencia.php?id=900032', $documentado, 'Su incidencia guarda el albarán y qué pasó');
        self::assertStringContainsString('Este aplicado ya está anulado', $anulado);
    }

    /** @comportamiento La incidencia de un aplicado nuevo lleva el propio aplicado como documento (`TQB/CC-2026-040`). */
    public function test_laIncidenciaDeUnAplicadoNuevoLlevaElAplicado(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']])], true, [],
            ['documento' => "SELECT COUNT(*) FROM stocksRegularizacion a JOIN modulo_incidencia i ON i.num_incidencia = a.idIncidencia AND i.vista = 'aplicado' AND i.id_documento = a.id WHERE a.idConteo = :l1"]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('1', $peticion['consultas']['documento']);
    }

    /** @comportamiento La lista de aplicados pagina de 40 en 40, como los listados, y busca por producto (`TQB/CC-2026-040`). */
    public function test_laListaDeAplicadosPaginaYBuscaPorProducto(): void
    {
        $preparacion = [$this->sinAplicados(), ...$this->producto('Kiwi', 5), ...array_fill(0, 41, $this->ajusteAntiguo()), ...$this->producto('Pera', 5), $this->ajusteAntiguo()];

        $primera = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1']);
        $pera = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1', 'buscar' => 'Pera']);

        self::assertCount(40, $this->filasDeAplicados($primera));
        self::assertStringContainsString('pagina=2', $primera);
        self::assertCount(1, $this->filasDeAplicados($pera));
        self::assertStringContainsString('<td>Pera</td>', $pera);
    }

    /**
     * @comportamiento El filtro por hoja es exacto: la hoja 99012 no trae los aplicados de la 990120, y el enlace de su
     *   resumen cuenta los mismos (`TQB/CC-2026-040`).
     */
    public function test_elFiltroPorHojaEsExacto(): void
    {
        $hoja = fn (int $id) => "INSERT INTO stocksRegularizaciont (id, Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES ({$id}, '2026-11-27 09:00:00', :tienda, :usuario, 'A mano', 'Contada')";
        $linea = fn (int $id, string $producto) => "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, estado) VALUES ({$id}, {$producto}, :tienda, 5, 4, 'Contado')";
        $preparacion = [$this->sinAplicados(), 'DELETE FROM stocksRegularizacion WHERE idstocksRegularizaciont IN (99012, 990120)', 'DELETE FROM stocksRegularizaciont WHERE id IN (99012, 990120)',
            ...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5), $hoja(99012), $hoja(990120), $linea(99012, ':p1'), $linea(990120, ':p2'),
            $this->aplicadoDe(':l1'), $this->aplicadoDe(':l2', 'NULL', 'Activo', ':p2')];

        $lista = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1', 'hoja' => '99012']);
        $laHoja = $this->pintar('hojaConteo.php', $preparacion, ['id' => '99012']);

        self::assertStringContainsString('Aplicados de la hoja nº 99012', $lista);
        self::assertCount(1, $this->filasDeAplicados($lista), $lista);
        self::assertStringContainsString('<td>Kiwi</td>', $lista);
        self::assertStringNotContainsString('<td>Pera</td>', $lista);
        self::assertStringContainsString('Ver sus aplicados abiertos (1)', $laHoja);
    }

    /**
     * @comportamiento Una hoja con un aplicado abierto o documentado no se anula: se rechaza con su número y no cambia,
     *   y la hoja no ofrece Anular; con el aplicado ya anulado, sí se anula (`TQB/CC-2026-040`).
     */
    public function test_unaHojaConAplicadosNoSeAnula(): void
    {
        foreach (['Activo' => false, 'Documentado' => false, 'Anulado' => true] as $estado => $seAnula) {
            $preparacion = [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado']]),
                $this->aplicadoDe(':l1', 'NULL', $estado), ...$this->permisoAnular(1)];
            $peticion = $this->ejecutar(['pulsado' => 'anularHojaConteo', 'id' => ':h'], $preparacion, true, [], ['estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h']);
            $hoja = $this->pintar('hojaConteo.php', $preparacion, ['id' => ':h']);

            self::assertSame($seAnula, $peticion['respuesta']['ok'] ?? null, $estado . ' ' . $peticion['errores'] . json_encode($peticion['respuesta']));
            self::assertSame($seAnula ? 'Anulada' : 'Contada', $peticion['consultas']['estado'], $estado);
            if (!$seAnula) {
                self::assertStringContainsString('La hoja nº ' . $peticion['ids'][':h'] . ' tiene aplicados', (string) ($peticion['respuesta']['motivo'] ?? ''), $estado);
                self::assertStringNotContainsString('anularHojaConteo(', $hoja, $estado);
            } else {
                self::assertStringContainsString('anularHojaConteo(', $hoja, $estado);
            }
        }
    }

    /**
     * @comportamiento En la hoja contada, la línea aplicada dice el estado de su aplicado y enlaza a él si está abierto, o
     *   a su incidencia si ya se documentó o se anuló; el resumen
     *   enlaza a los aplicados abiertos de la hoja con su número; «Aplicar la hoja» solo sale si queda algo que aplicar
     *   (`TQB/CC-2026-040`).
     */
    public function test_laHojaContadaEnlazaASusAplicadosYSoloOfreceAplicarConAlgoQueAplicar(): void
    {
        $contada = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3),
            ...$this->hoja('Contada', [':p1', ':p2'], [['stockActual' => 5, 'stockFinal' => 4, 'estado' => 'Contado'], ['stockActual' => 3, 'stockFinal' => 2, 'estado' => 'Contado']])];

        $aMedias = $this->pintar('hojaConteo.php', [...$contada, $this->aplicadoDe(':l1')], ['id' => ':h']);
        $aplicada = $this->pintar('hojaConteo.php', [...$contada, $this->aplicadoDe(':l1'), $this->incidenciaAbierta(900031, ':usuario'),
            $this->aplicadoDe(':l2', '900031', 'Documentado', ':p2')], ['id' => ':h']);

        self::assertStringContainsString('aplicarHojaConteo(', $aMedias);
        self::assertStringContainsString('Aplicado: abierto', $aMedias);
        self::assertStringContainsString('ListaArticulosRegularizacion.php?id=', $aMedias);
        self::assertStringContainsString('Ver sus aplicados abiertos (1)', $aMedias);
        self::assertStringContainsString('ListaArticulosRegularizacion.php?ajustes=1&amp;hoja=', $aMedias);
        self::assertStringNotContainsString('aplicarHojaConteo(', $aplicada);
        self::assertStringContainsString('Aplicado: documentado', $aplicada);
        // Uno documentado ya no está en la lista: enlaza a su incidencia, donde quedan el albarán y qué pasó
        self::assertMatchesRegularExpression('#<a href="\.\./mod_incidencias/incidencia\.php\?id=900031">Aplicado: documentado</a>#', $aplicada);
        self::assertStringContainsString('Ver sus aplicados abiertos (1)', $aplicada);
    }

    /**
     * @comportamiento Cada hoja abierta lleva «Abrir» en lugar de la papelera de anular, con sus columnas de siempre:
     *   número, tipo y estado (`TQB/CC-2026-040`).
     */
    public function test_lasHojasAbiertasLlevanAbrirSinAnular(): void
    {
        $preparacion = ['DELETE FROM stocksRegularizacion WHERE idstocksRegularizaciont IS NOT NULL', 'DELETE FROM stocksRegularizaciont',
            ...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1']), ...$this->hoja('En conteo', [':p1']), ...$this->permisoAnular(1)];

        $lista = $this->pintar('ListaArticulosRegularizacion.php', $preparacion);
        preg_match_all('#<tr class="hojaAbierta">.*?</tr>#s', $lista, $abiertas);
        $abiertas = implode("\n", $abiertas[0]);

        self::assertSame(2, substr_count($abiertas, 'title="Abrir la hoja"'), $lista);
        self::assertStringContainsString('A mano', $abiertas);
        self::assertStringNotContainsString('anularHojaConteo(', $abiertas);
        self::assertStringNotContainsString('<th>Responsable</th>', $lista, 'Las columnas de siempre, sin las que no caben');
    }

    /**
     * @comportamiento La vista de aplicados no ofrece las opciones que obran sobre una hoja marcada —Añadir, Ver,
     *   Modificar, Anular—; sí volver a las hojas y la configuración. La de hojas, sí las ofrece (`TQB/CC-2026-040`).
     */
    public function test_laVistaDeAplicadosNoOfreceLasOpcionesDeLasHojas(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->permisoAnular(1)];

        $aplicados = $this->pintar('ListaArticulosRegularizacion.php', $preparacion, ['ajustes' => '1']);
        $hojas = $this->pintar('ListaArticulosRegularizacion.php', $preparacion);

        foreach (['Añadir (Alt+A)', "verHojaConteoMarcada('ver')", "verHojaConteoMarcada('editar')", 'anularHojasConteoMarcadas('] as $opcion) {
            self::assertStringNotContainsString($opcion, $aplicados, $opcion);
            self::assertStringContainsString($opcion, $hojas, $opcion);
        }
        self::assertStringContainsString('href="ListaArticulosRegularizacion.php">Hojas de conteo</a>', $aplicados);
    }

    /**
     * @comportamiento Con la hoja en conteo, al editarla, la hora de fin lleva el botón «Ahora», con la hora del servidor
     *   para el JavaScript; sin poder contarla (sin el permiso Contar) o con la hoja contada, no (`TQB/CC-2026-040`).
     *   Con el permiso, la hoja en conteo se abre siempre para contar (`TQB/CC-2026-053`).
     */
    public function test_laHoraDeFinLlevaAhoraSoloAlContar(): void
    {
        $enConteo = [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'])];

        $contando = $this->pintar('hojaConteo.php', $enConteo, ['id' => ':h', 'accion' => 'editar']);
        $viendo = $this->pintar('hojaConteo.php', [...$enConteo, $this->quitarPermiso('Contar')], ['id' => ':h']);
        $contada = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'])], ['id' => ':h', 'accion' => 'editar']);

        self::assertStringContainsString('ponerAhoraHojaConteo()', $contando);
        self::assertMatchesRegularExpression("/horaServidorHojaConteo = '\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}'/", $contando);
        self::assertStringNotContainsString('ponerAhoraHojaConteo()', $viendo);
        self::assertStringNotContainsString('ponerAhoraHojaConteo()', $contada);
    }

    /**
     * Una hoja contada con sus productos: cada uno con su diferencia (null, sin contar) y la hora de su conteo, una
     * expresión SQL (`TQB/CC-2026-043`).
     */
    private function contadaCon(array $lineas): array
    {
        $sql = ["INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado, fechaInicio, fechaFinal) VALUES (NOW(), :tienda, :usuario, 'A mano', 'Contada', NOW(), NOW())"];
        foreach ($lineas as [$producto, $diferencia, $cuando]) {
            $sql[] = $diferencia === null
                ? "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, estado) VALUES (:h, {$producto}, :tienda, 5, 'Sin contar')"
                : "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, stockModif, fechaRegularizacion, estado) VALUES (:h, {$producto}, :tienda, 5, " . (5 + $diferencia) . ", {$diferencia}, {$cuando}, 'Contado')";
        }
        return $sql;
    }

    /** Lo que se pregunta de la hoja que crea el reconteo: la última. */
    private function consultasDelReconteo(array $productos = []): array
    {
        $ultima = '(SELECT MAX(id) FROM stocksRegularizaciont)';
        $consultas = [
            'hojas' => 'SELECT COUNT(*) FROM stocksRegularizaciont',
            'estado' => "SELECT estado FROM stocksRegularizaciont WHERE id = {$ultima}",
            'tipo' => "SELECT tipoConteo FROM stocksRegularizaciont WHERE id = {$ultima}",
            'productos' => "SELECT GROUP_CONCAT(idArticulo ORDER BY id) FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$ultima}",
        ];
        foreach ($productos as $producto) {
            $consultas['porQue' . $producto] = "SELECT porQue FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$ultima} AND idArticulo = {$producto}";
        }
        return $consultas;
    }

    /** Los identificadores de los productos indicados, en orden, como los da `productos`. */
    private function idsDe(array $peticion, array $productos): string
    {
        return implode(',', array_map(fn ($p) => $peticion['ids'][$p], $productos));
    }

    /**
     * @comportamiento Sin hojas marcadas, el reconteo crea una hoja «Reconteo» en creación con los productos cuyo
     *   último conteo de los X días no coincide, los más recientes primero, con su diferencia y su hoja en el porqué;
     *   no entran el que coincidió, el que coincidió después de su diferencia ni el contado antes de los X días
     *   (`TQB/CC-2026-043`).
     */
    public function test_reconteoSinHojasEntranLasDiferenciasRecientes(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5), ...$this->producto('Higo', 5),
            ...$this->producto('Lima', 5), ...$this->producto('Mango', 5),
            ...$this->contadaCon([[':p4', -1, 'NOW() - INTERVAL 3 DAY'], [':p5', -4, 'NOW() - INTERVAL 10 DAY']]),
            ...$this->contadaCon([[':p1', -2, 'NOW() - INTERVAL 2 HOUR'], [':p2', 1.5, 'NOW() - INTERVAL 1 HOUR'],
                [':p3', 0, 'NOW() - INTERVAL 1 HOUR'], [':p4', 0, 'NOW() - INTERVAL 1 DAY']])];

        $peticion = $this->ejecutar(['pulsado' => 'reconteoHojaConteo', 'modo' => 'diferencias', 'dias' => '7', 'productos' => '30'],
            $preparacion, true, [], $this->consultasDelReconteo([':p1', ':p2']));

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('En creación', $peticion['consultas']['estado']);
        self::assertSame('Reconteo', $peticion['consultas']['tipo']);
        self::assertSame($this->idsDe($peticion, [':p2', ':p1']), $peticion['consultas']['productos']);
        self::assertSame('Faltan 2, hoja nº ' . $peticion['ids'][':h2'], $peticion['consultas']['porQue:p1']);
        self::assertSame('Sobran 1,5, hoja nº ' . $peticion['ids'][':h2'], $peticion['consultas']['porQue:p2']);
    }

    /** @comportamiento Sin hojas marcadas, entran como mucho los N productos pedidos, los más recientes (`TQB/CC-2026-043`). */
    public function test_reconteoSinHojasHastaNProductos(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5), ...$this->producto('Higo', 5),
            ...$this->contadaCon([[':p1', -1, 'NOW() - INTERVAL 3 MINUTE'], [':p2', -1, 'NOW() - INTERVAL 1 MINUTE'], [':p3', -1, 'NOW() - INTERVAL 2 MINUTE']])];

        $peticion = $this->ejecutar(['pulsado' => 'reconteoHojaConteo', 'modo' => 'diferencias', 'dias' => '7', 'productos' => '2'],
            $preparacion, true, [], $this->consultasDelReconteo());

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame($this->idsDe($peticion, [':p2', ':p3']), $peticion['consultas']['productos']);
    }

    /**
     * @comportamiento Con hojas marcadas, «solo las diferencias» crea una hoja con sus productos que no coinciden,
     *   cada uno una vez y sin el límite de productos (`TQB/CC-2026-043`).
     */
    public function test_reconteoDeLasDiferenciasDeLasHojasMarcadas(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5), ...$this->producto('Higo', 5),
            ...$this->contadaCon([[':p1', -2, 'NOW() - INTERVAL 40 DAY'], [':p2', 0, 'NOW() - INTERVAL 40 DAY']]),
            ...$this->contadaCon([[':p1', -1, 'NOW() - INTERVAL 30 DAY'], [':p3', 3, 'NOW() - INTERVAL 30 DAY']])];

        $peticion = $this->ejecutar(['pulsado' => 'reconteoHojaConteo', 'modo' => 'diferencias', 'hojas' => ':h1,:h2', 'dias' => '7', 'productos' => '1'],
            $preparacion, true, [], $this->consultasDelReconteo([':p1', ':p3']));

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('Reconteo', $peticion['consultas']['tipo']);
        $productos = explode(',', (string) $peticion['consultas']['productos']);
        sort($productos);
        $esperados = [$peticion['ids'][':p1'], $peticion['ids'][':p3']];
        sort($esperados);
        self::assertSame($esperados, $productos);
        self::assertSame('Sobran 3, hoja nº ' . $peticion['ids'][':h2'], $peticion['consultas']['porQue:p3']);
    }

    /**
     * @comportamiento Con hojas marcadas, «las hojas enteras» crea una hoja con todos sus productos, contados o no,
     *   cada uno una vez, con «Reconteo completo» y su hoja en el porqué (`TQB/CC-2026-043`).
     */
    public function test_reconteoCompletoDeLasHojasMarcadas(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5), ...$this->producto('Higo', 5), ...$this->producto('Lima', 5),
            ...$this->contadaCon([[':p1', -2, 'NOW()'], [':p2', 0, 'NOW()'], [':p4', null, '']]),
            ...$this->contadaCon([[':p2', 0, 'NOW()'], [':p3', 0, 'NOW()']])];

        $peticion = $this->ejecutar(['pulsado' => 'reconteoHojaConteo', 'modo' => 'completo', 'hojas' => ':h1,:h2'],
            $preparacion, true, [], $this->consultasDelReconteo([':p1', ':p3']));

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        $productos = explode(',', (string) $peticion['consultas']['productos']);
        sort($productos);
        $esperados = array_map(fn ($p) => $peticion['ids'][$p], [':p1', ':p2', ':p3', ':p4']);
        sort($esperados);
        self::assertSame($esperados, $productos);
        self::assertSame('Reconteo completo, hoja nº ' . $peticion['ids'][':h1'], $peticion['consultas']['porQue:p1']);
        self::assertSame('Reconteo completo, hoja nº ' . $peticion['ids'][':h2'], $peticion['consultas']['porQue:p3']);
    }

    /** La incidencia resuelta, con el número dado, de la última hoja creada en la preparación. */
    private function conIncidenciaResuelta(int $numero): array
    {
        return [
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES ({$numero}, 'Resuelta', NULL, :usuario, NOW(), 'mod_producto', NOW())",
            "UPDATE stocksRegularizaciont SET idIncidencia = {$numero} WHERE id = :h",
        ];
    }

    /** Los pasos de una incidencia que empiezan por el texto dado, con su documento, separados por «#». */
    private function pasos(string $incidencia, string $empieza): string
    {
        return "SELECT GROUP_CONCAT(CONCAT(a.mensaje, '|', IFNULL(a.vista, ''), ':', IFNULL(a.id_documento, '')) ORDER BY a.id SEPARATOR '#')"
            . " FROM modulo_incidencia a WHERE a.num_incidencia = {$incidencia} AND a.mensaje LIKE '{$empieza}%'";
    }

    /**
     * @comportamiento Un reconteo de las diferencias de hojas marcadas deja en su incidencia un paso por hoja de origen,
     *   con la hoja como documento; y en la de cada hoja, «Se recuenta(n) en la hoja nº N por desajustado(s): …» con sus
     *   productos y el reconteo como documento, que sigue «Resuelta» (`TQB/CC-2026-052`).
     */
    public function test_elReconteoDeDesajustadosLoAnotaEnLasIncidenciasDeLasDosHojas(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5), ...$this->producto('Higo', 5), ...$this->producto('Lima', 5),
            ...$this->contadaCon([[':p1', -2, 'NOW() - INTERVAL 3 DAY'], [':p2', 0, 'NOW() - INTERVAL 3 DAY']]), ...$this->conIncidenciaResuelta(900521),
            ...$this->contadaCon([[':p3', 3, 'NOW() - INTERVAL 1 DAY'], [':p4', -1, 'NOW() - INTERVAL 2 DAY']]), ...$this->conIncidenciaResuelta(900522)];
        $reconteo = '(SELECT idIncidencia FROM stocksRegularizaciont WHERE id = (SELECT MAX(id) FROM stocksRegularizaciont))';

        $peticion = $this->ejecutar(['pulsado' => 'reconteoHojaConteo', 'modo' => 'diferencias', 'hojas' => ':h1,:h2', 'dias' => '7', 'productos' => '30'],
            $preparacion, true, [], [
                'hoja' => 'SELECT MAX(id) FROM stocksRegularizaciont',
                'enElReconteo' => $this->pasos($reconteo, 'Reconteo'),
                'enLa1' => $this->pasos('900521', 'Se recuent'),
                'enLa2' => $this->pasos('900522', 'Se recuent'),
                'estados' => "SELECT GROUP_CONCAT(estado ORDER BY id) FROM modulo_incidenciat WHERE id IN (900521, 900522)",
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        $hoja = $peticion['consultas']['hoja'];
        [$h1, $h2] = [$peticion['ids'][':h1'], $peticion['ids'][':h2']];
        self::assertSame("Reconteo de productos desajustados de la hoja nº {$h1}.|hoja:{$h1}#Reconteo de productos desajustados de la hoja nº {$h2}.|hoja:{$h2}",
            $peticion['consultas']['enElReconteo']);
        self::assertSame("Se recuenta en la hoja nº {$hoja} por desajustado: Kiwi.|hoja:{$hoja}", $peticion['consultas']['enLa1']);
        self::assertSame("Se recuentan en la hoja nº {$hoja} por desajustados: Higo y Lima.|hoja:{$hoja}", $peticion['consultas']['enLa2']);
        self::assertSame('Resuelta,Resuelta', $peticion['consultas']['estados']);
    }

    /**
     * @comportamiento Sin hojas marcadas, el reconteo enlaza cada hoja de la que viene algún producto una sola vez, y una
     *   hoja de origen sin incidencia no lo impide (`TQB/CC-2026-052`).
     */
    public function test_elReconteoSinHojasEnlazaCadaHojaUnaVez(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5), ...$this->producto('Higo', 5),
            ...$this->contadaCon([[':p1', -1, 'NOW() - INTERVAL 1 HOUR'], [':p2', 2, 'NOW() - INTERVAL 2 HOUR'], [':p3', 1, 'NOW() - INTERVAL 3 HOUR']]),
            ...$this->conIncidenciaResuelta(900523),
            ...$this->contadaCon([[':p3', -1, 'NOW() - INTERVAL 1 DAY']])];
        $reconteo = '(SELECT idIncidencia FROM stocksRegularizaciont WHERE id = (SELECT MAX(id) FROM stocksRegularizaciont))';

        $peticion = $this->ejecutar(['pulsado' => 'reconteoHojaConteo', 'modo' => 'diferencias', 'dias' => '7', 'productos' => '30'],
            $preparacion, true, [], [
                'hoja' => 'SELECT MAX(id) FROM stocksRegularizaciont',
                'enElReconteo' => $this->pasos($reconteo, 'Reconteo'),
                'enLa1' => $this->pasos('900523', 'Se recuent'),
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        $hoja = $peticion['consultas']['hoja'];
        $h1 = $peticion['ids'][':h1'];
        self::assertSame("Reconteo de productos desajustados de la hoja nº {$h1}.|hoja:{$h1}", $peticion['consultas']['enElReconteo'],
            'La hoja nº 2 no aporta: Higo se recuenta por su último conteo, el de la nº 1');
        self::assertSame("Se recuentan en la hoja nº {$hoja} por desajustados: Kiwi, Pera y Higo.|hoja:{$hoja}", $peticion['consultas']['enLa1']);
    }

    /**
     * @comportamiento Un reconteo de las hojas enteras deja «Reconteo completo de la hoja nº N.» en su incidencia y
     *   «Se recuenta entera en la hoja nº M.» en la de cada hoja, sin productos; una hoja sin incidencia solo se enlaza
     *   (`TQB/CC-2026-052`).
     */
    public function test_elReconteoCompletoLoAnotaSinProductos(): void
    {
        $preparacion = [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 5),
            ...$this->contadaCon([[':p1', -2, 'NOW()']]), ...$this->conIncidenciaResuelta(900524),
            ...$this->contadaCon([[':p2', 0, 'NOW()']])];
        $reconteo = '(SELECT idIncidencia FROM stocksRegularizaciont WHERE id = (SELECT MAX(id) FROM stocksRegularizaciont))';

        $peticion = $this->ejecutar(['pulsado' => 'reconteoHojaConteo', 'modo' => 'completo', 'hojas' => ':h1,:h2'],
            $preparacion, true, [], [
                'hoja' => 'SELECT MAX(id) FROM stocksRegularizaciont',
                'enElReconteo' => $this->pasos($reconteo, 'Reconteo'),
                'enLa1' => $this->pasos('900524', 'Se recuent'),
                'estado' => 'SELECT estado FROM modulo_incidenciat WHERE id = 900524',
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        $hoja = $peticion['consultas']['hoja'];
        [$h1, $h2] = [$peticion['ids'][':h1'], $peticion['ids'][':h2']];
        self::assertSame("Reconteo completo de la hoja nº {$h1}.|hoja:{$h1}#Reconteo completo de la hoja nº {$h2}.|hoja:{$h2}", $peticion['consultas']['enElReconteo']);
        self::assertSame("Se recuenta entera en la hoja nº {$hoja}.|hoja:{$hoja}", $peticion['consultas']['enLa1']);
        self::assertSame('Resuelta', $peticion['consultas']['estado']);
    }

    /**
     * @comportamiento El reconteo no crea nada con una hoja marcada que no está contada, sin nada que recontar, con
     *   días o productos fuera de rango, con un modo que no existe o sin el permiso Crear (`TQB/CC-2026-043`).
     */
    public function test_reconteoRechazado(): void
    {
        $producto = $this->producto('Kiwi', 5);
        $casos = [
            'una hoja en conteo' => [['modo' => 'completo', 'hojas' => ':h1,:h2'], [...$producto, ...$this->contadaCon([[':p1', -1, 'NOW()']]), ...$this->hoja('En conteo', [':p1'])]],
            'todo coincide' => [['modo' => 'diferencias', 'hojas' => ':h1'], [...$producto, ...$this->contadaCon([[':p1', 0, 'NOW()']])]],
            '0 días' => [['modo' => 'diferencias', 'dias' => '0', 'productos' => '30'], [...$producto, ...$this->contadaCon([[':p1', -1, 'NOW()']])]],
            '91 días' => [['modo' => 'diferencias', 'dias' => '91', 'productos' => '30'], [...$producto, ...$this->contadaCon([[':p1', -1, 'NOW()']])]],
            '201 productos' => [['modo' => 'diferencias', 'dias' => '7', 'productos' => '201'], [...$producto, ...$this->contadaCon([[':p1', -1, 'NOW()']])]],
            'sin modo' => [['modo' => 'otro', 'hojas' => ':h1'], [...$producto, ...$this->contadaCon([[':p1', -1, 'NOW()']])]],
            'sin permiso Crear' => [['modo' => 'diferencias', 'dias' => '7', 'productos' => '30'], [...$producto, ...$this->contadaCon([[':p1', -1, 'NOW()']]), $this->quitarPermiso('Crear')]],
        ];
        foreach ($casos as $nombre => [$formulario, $preparacion]) {
            $peticion = $this->ejecutar(['pulsado' => 'reconteoHojaConteo'] + $formulario, $preparacion, true, [],
                ['hojas' => 'SELECT COUNT(*) FROM stocksRegularizaciont', 'reconteos' => "SELECT COUNT(*) FROM stocksRegularizaciont WHERE tipoConteo = 'Reconteo'"]);
            self::assertFalse($peticion['respuesta']['ok'] ?? null, $nombre);
            self::assertNotSame('', (string) ($peticion['respuesta']['motivo'] ?? ''), $nombre);
            self::assertSame('0', $peticion['consultas']['reconteos'], $nombre);
        }
    }

    /**
     * @comportamiento La lista de hojas ofrece «Reconteo» con los días y productos de la configuración, solo con el
     *   permiso Crear (`TQB/CC-2026-043`).
     */
    public function test_laListaOfreceElReconteoConLaConfiguracion(): void
    {
        $con = $this->pintar('ListaArticulosRegularizacion.php', [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'])]);
        $sin = $this->pintar('ListaArticulosRegularizacion.php', [...$this->producto('Kiwi', 5), $this->quitarPermiso('Crear')]);

        self::assertStringContainsString('onclick="reconteoHojasConteo()"', $con);
        self::assertMatchesRegularExpression('/reconteoHojaConteo = \{dias: 7, productos: 30\}/', $con);
        self::assertStringNotContainsString('reconteoHojasConteo()', $sin);
    }

    /**
     * Una hoja anulada con su incidencia resuelta (número `$incidencia`): sus productos en el estado indicado y, si se
     * pide, con hora de inicio y el pedido como documento de la incidencia (`TQB/CC-2026-044`).
     */
    private function anuladaCon(int $incidencia, array $estadosLineas, bool $conInicio, int $pedido = 0, string $estadoHoja = 'Anulada'): array
    {
        $inicio = $conInicio ? "'2026-11-27 09:00:00'" : 'NULL';
        $tipo = $pedido > 0 ? 'De un pedido' : 'A mano';
        $sql = [
            "INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado, fechaInicio) VALUES ('2026-11-27 08:00:00', :tienda, :usuario, '{$tipo}', '{$estadoHoja}', {$inicio})",
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES ({$incidencia}, 'Resuelta', NULL, :usuario, NOW(), 'mod_producto', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES ({$incidencia}, NOW(), :usuario, 'mod_producto', 'hoja', :h, 'Contar', '{}', 'Resuelta')",
            "UPDATE stocksRegularizaciont SET idIncidencia = {$incidencia} WHERE id = :h",
        ];
        if ($pedido > 0) {
            $sql[] = "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES ({$incidencia}, NOW(), :usuario, 'mod_compras', 'pedido', {$pedido}, 'Pedido', '{}', 'Resuelta')";
        }
        foreach ($estadosLineas as $estadoLinea) {
            $final = $estadoLinea === 'Contado' ? '4' : 'NULL';
            $sql[] = "INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, estado) VALUES (:h, :pN, :tienda, 5, {$final}, '{$estadoLinea}')";
        }
        return $sql;
    }

    /**
     * @comportamiento Deshacer la anulación devuelve la hoja al estado que dicen sus datos —con un producto contado,
     *   «Contada»; con hora de inicio, «En conteo»; si no, «En creación»— y reabre su incidencia con la razón
     *   (`TQB/CC-2026-044`).
     */
    public function test_deshacerLaAnulacionDevuelveLaHojaASuEstado(): void
    {
        $casos = [
            'Contada' => [['Contado', 'Sin contar', 'Borrado'], true],
            'En conteo' => [['Sin contar', 'Borrado'], true],
            'En creación' => [['Sin contar'], false],
        ];
        foreach ($casos as $esperado => [$lineas, $conInicio]) {
            $peticion = $this->ejecutar(['pulsado' => 'deshacerAnulacionHojaConteo', 'id' => ':h', 'razon' => 'Se anuló la del otro pedido por error'],
                [...$this->producto('Kiwi', 5), ...$this->anuladaCon(900021, $lineas, $conInicio)], true, [], [
                    'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
                    'lineas' => 'SELECT GROUP_CONCAT(estado ORDER BY id) FROM stocksRegularizacion WHERE idstocksRegularizaciont = :h',
                    'incidencia' => 'SELECT estado FROM modulo_incidenciat WHERE id = 900021',
                    'paso' => 'SELECT mensaje FROM modulo_incidencia WHERE num_incidencia = 900021 ORDER BY id DESC LIMIT 1',
                ]);

            self::assertTrue($peticion['respuesta']['ok'] ?? null, $esperado . ' ' . $peticion['errores'] . json_encode($peticion['respuesta']));
            self::assertSame($esperado, $peticion['consultas']['estado'], $esperado);
            self::assertSame(implode(',', $lineas), $peticion['consultas']['lineas'], $esperado);
            self::assertSame('Abierta', $peticion['consultas']['incidencia'], $esperado);
            self::assertStringContainsString('Se anuló la del otro pedido por error', (string) $peticion['consultas']['paso'], $esperado);
        }
    }

    /**
     * @comportamiento La anulación no se deshace sin razón, con una hoja que no está anulada, con una anulada antes del
     *   cambio (sus productos en «Borrado»), con otra hoja abierta del mismo pedido ni sin el permiso Anular; nada
     *   cambia (`TQB/CC-2026-044`).
     */
    public function test_deshacerLaAnulacionRechazada(): void
    {
        $producto = $this->producto('Kiwi', 5);
        $casos = [
            'sin razón' => [['razon' => '  '], [...$producto, ...$this->anuladaCon(900031, ['Sin contar'], true)], 'Anulada'],
            'no anulada' => [['razon' => 'Por error'], [...$producto, ...$this->anuladaCon(900032, ['Sin contar'], true, 0, 'En conteo')], 'En conteo'],
            'anulada antes' => [['razon' => 'Por error'], [...$producto, ...$this->anuladaCon(900033, ['Borrado', 'Borrado'], true)], 'Anulada'],
            'otra hoja del pedido' => [['razon' => 'Por error'], [...$producto, ...$this->anuladaCon(900035, ['Sin contar'], false, 777001, 'En creación'),
                ...$this->anuladaCon(900034, ['Sin contar'], true, 777001)], 'Anulada'],
            'sin permiso Anular' => [['razon' => 'Por error'], [...$producto, ...$this->anuladaCon(900036, ['Sin contar'], true), ...$this->permisoAnular(0)], 'Anulada'],
        ];
        foreach ($casos as $nombre => [$formulario, $preparacion, $estado]) {
            $peticion = $this->ejecutar(['pulsado' => 'deshacerAnulacionHojaConteo', 'id' => ':h'] + $formulario, $preparacion, true, [], [
                'estado' => 'SELECT estado FROM stocksRegularizaciont WHERE id = :h',
                'incidencia' => 'SELECT estado FROM modulo_incidenciat WHERE id = (SELECT idIncidencia FROM stocksRegularizaciont WHERE id = :h)',
            ]);

            self::assertFalse($peticion['respuesta']['ok'] ?? null, $nombre);
            self::assertNotSame('', (string) ($peticion['respuesta']['motivo'] ?? ''), $nombre);
            self::assertSame($estado, $peticion['consultas']['estado'], $nombre);
            self::assertSame('Resuelta', $peticion['consultas']['incidencia'], $nombre);
        }
    }

    /** @comportamiento Una hoja anulada ofrece «Deshacer la anulación» solo con el permiso Anular; una contada, no (`TQB/CC-2026-044`). */
    public function test_laHojaAnuladaOfreceDeshacerLaAnulacion(): void
    {
        $con = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->anuladaCon(900041, ['Contado'], true), ...$this->permisoAnular(1)], ['id' => ':h']);
        $sin = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->anuladaCon(900042, ['Contado'], true), ...$this->permisoAnular(0)], ['id' => ':h']);
        $contada = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1']), ...$this->permisoAnular(1)], ['id' => ':h']);

        self::assertMatchesRegularExpression('/onclick="deshacerAnulacionHojaConteo\(\d+\)">Deshacer la anulación</', $con);
        self::assertStringNotContainsString('deshacerAnulacionHojaConteo(', $sin);
        self::assertStringNotContainsString('deshacerAnulacionHojaConteo(', $contada);
    }

    /** Un aplicado del conteo `:l1` en el estado indicado, con su diferencia de -2 (`TQB/CC-2026-045`). */
    private function aplicadoDelConteo(string $estado): string
    {
        $anulado = $estado === 'Anulado' ? -2 : 0;
        return "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, anulado, idUsuario, estado, origen, idConteo) VALUES (:p1, :tienda, NOW(), 5, -2, 3, {$anulado}, :usuario, '{$estado}', 'Directo', :l1)";
    }

    /**
     * @comportamiento Un conteo cuyo aplicado se anuló entero se vuelve a aplicar: suma otra vez su diferencia al stock
     *   de hoy y deja un aplicado nuevo; con su aplicado documentado, no (`TQB/CC-2026-045`).
     */
    public function test_unConteoConSuAplicadoAnuladoSeVuelveAAplicar(): void
    {
        $contada = [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']])];
        $consultas = [
            'stock' => 'SELECT stockOn FROM articulosStocks WHERE idArticulo = :p1',
            'aplicados' => "SELECT GROUP_CONCAT(estado ORDER BY id) FROM stocksRegularizacion WHERE idConteo = :l1",
        ];

        $anulado = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'], [...$contada, $this->aplicadoDelConteo('Anulado')], true, [], $consultas);
        $documentado = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'], [...$contada, $this->aplicadoDelConteo('Documentado')], true, [], $consultas);

        self::assertTrue($anulado['respuesta']['ok'] ?? null, $anulado['errores'] . json_encode($anulado['respuesta']));
        self::assertSame(3.0, (float) $anulado['consultas']['stock']);
        self::assertSame('Anulado,Activo', $anulado['consultas']['aplicados']);
        self::assertFalse($documentado['respuesta']['ok'] ?? null);
        self::assertSame(5.0, (float) $documentado['consultas']['stock']);
        self::assertSame('Documentado', $documentado['consultas']['aplicados']);
    }

    /**
     * TQB/CC-2026-047.
     *
     * @comportamiento Volver a aplicar un conteo cuyo aplicado anulado tiene incidencia sigue en esa incidencia, esté abierta
     *   (lo anuló la tarea) o resuelta (lo anuló una persona): no abre otra; la deja «Abierta», con un paso que lleva el
     *   aplicado nuevo como documento, y su responsable pasa a ser quien aplica.
     */
    public function test_volverAAplicarSigueEnLaIncidenciaDelAplicadoAnulado(): void
    {
        foreach (['anulado por la tarea' => 'Abierta', 'anulado a mano' => 'Resuelta'] as $caso => $estado) {
            $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'], [
                ...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]),
                "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (900071, '{$estado}', NULL, :usuario, NOW() - INTERVAL 40 DAY, 'mod_producto', NOW())",
                "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado) VALUES (900071, NOW() - INTERVAL 40 DAY, :usuario, 'mod_producto', 'Averiguar la diferencia', '{}', '{$estado}')",
                $this->aplicadoDelConteo('Anulado'),
                'UPDATE stocksRegularizacion SET idIncidencia = 900071 WHERE idConteo = :l1',
            ], true, [], [
                'incidencias' => "SELECT COUNT(*) FROM modulo_incidencia WHERE mensaje LIKE 'Averiguar la diferencia de Kiwi%'",
                'nuevo' => "SELECT CONCAT(id, '|', IFNULL(idIncidencia, '-')) FROM stocksRegularizacion WHERE idConteo = :l1 AND estado = 'Activo'",
                'cabecera' => "SELECT CONCAT(estado, '|', IFNULL(id_responsable, '-')) FROM modulo_incidenciat WHERE id = 900071",
                'paso' => "SELECT CONCAT(mensaje, '|', IFNULL(vista, '-'), '|', IFNULL(id_documento, '-')) FROM modulo_incidencia WHERE num_incidencia = 900071 ORDER BY id DESC LIMIT 1",
                'quien' => 'SELECT :usuario',
                'hoja' => 'SELECT :h',
            ]);

            self::assertTrue($peticion['respuesta']['ok'] ?? null, $caso . ': ' . $peticion['errores'] . json_encode($peticion['respuesta']));
            self::assertSame('0', $peticion['consultas']['incidencias'], $caso . ': no se abre otra');
            [$nuevo, $suIncidencia] = explode('|', (string) $peticion['consultas']['nuevo']);
            self::assertSame('900071', $suIncidencia, $caso);
            self::assertSame('Abierta|' . $peticion['consultas']['quien'], $peticion['consultas']['cabecera'], $caso);
            self::assertSame('Se volvió a aplicar el conteo de la hoja nº ' . $peticion['consultas']['hoja'] . ': aplicado nº ' . $nuevo . ' (-2)|aplicado|' . $nuevo,
                $peticion['consultas']['paso'], $caso);
        }
    }

    /**
     * TQB/CC-2026-047.
     *
     * @comportamiento Con un aplicado anulado sin incidencia (de antes de las incidencias), volver a aplicar abre una nueva.
     */
    public function test_volverAAplicarSinIncidenciaAnteriorAbreUnaNueva(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarConteoHoja', 'idLinea' => ':l1', 'origen' => 'Directo'], [
            ...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']]),
            $this->aplicadoDelConteo('Anulado'),
        ], true, [], [
            'nueva' => "SELECT COUNT(*) FROM stocksRegularizacion r JOIN modulo_incidenciat t ON t.id = r.idIncidencia WHERE r.idConteo = :l1 AND r.estado = 'Activo' AND t.estado = 'Abierta'",
        ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame('1', $peticion['consultas']['nueva']);
    }

    /**
     * @comportamiento En la hoja contada, un producto con su aplicado anulado enlaza al aplicado anulado y vuelve a
     *   ofrecer «Aplicar» y «Aplicar la hoja»; con su aplicado documentado, solo el enlace (`TQB/CC-2026-045`).
     */
    public function test_laHojaOfreceAplicarOtraVezUnConteoConSuAplicadoAnulado(): void
    {
        $contada = [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado']])];

        $anulado = $this->pintar('hojaConteo.php', [...$contada, $this->aplicadoDelConteo('Anulado')], ['id' => ':h']);
        $documentado = $this->pintar('hojaConteo.php', [...$contada, $this->aplicadoDelConteo('Documentado')], ['id' => ':h']);

        self::assertStringContainsString('Aplicado: anulado', $anulado);
        self::assertMatchesRegularExpression('/onclick="aplicarConteoHoja\(\d+\)">Aplicar</', $anulado);
        self::assertStringContainsString('Aplicar la hoja', $anulado);
        self::assertStringContainsString('Aplicado: documentado', $documentado);
        self::assertDoesNotMatchRegularExpression('/onclick="aplicarConteoHoja\(\d+\)">Aplicar</', $documentado);
    }

    /**
     * @comportamiento Si la base no deja leer la hoja, la pantalla enseña el aviso fijo, y no dice que la hoja no
     *   existe (`TQB/CC-2026-059`).
     */
    public function test_unaHojaQueNoSePuedeLeerEnsenaElAvisoFijo(): void
    {
        // Una tabla temporal con el nombre de la de las hojas, sin sus columnas, tapa la de verdad en esta conexión
        $pantalla = $this->pintar('hojaConteo.php', [
            ...$this->producto('Kiwi', 5),
            ...$this->hoja('En creación', [':p1']),
            'CREATE TEMPORARY TABLE stocksRegularizaciont (id INT)',
        ], ['id' => ':h']);

        self::assertStringContainsString('No se pudieron leer las hojas de conteo.', $pantalla);
        self::assertStringContainsString('alert-danger', $pantalla);
        self::assertStringNotContainsString('No existe esa hoja de conteo.', $pantalla);
    }

    /** @comportamiento El rechazo de una orden de la hoja trae, además de su motivo, el aviso ya compuesto para la pantalla. */
    public function test_unRechazoDeUnaOrdenDeLaHojaTraeSuAvisoCompuesto(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'quitarProductoHojaConteo', 'id' => ':h', 'idLinea' => ':l1'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1']), $this->quitarPermiso('Crear')]);

        self::assertFalse($peticion['respuesta']['ok'] ?? null, $peticion['errores']);
        self::assertSame('No tiene permiso para esta acción de la hoja de conteo.', $peticion['respuesta']['motivo'] ?? null);
        self::assertSame('<div class="alert alert-warning"><strong>warning </strong><br/> No tiene permiso para esta acción de la hoja de conteo.</div>',
            $peticion['respuesta']['error'] ?? null);
    }

    /**
     * @comportamiento Guardar la hoja con un producto que otra persona está contando desde el móvil no guarda el suyo y
     *   trae el aviso con el nombre de ese producto; los demás se guardan.
     */
    public function test_guardarConUnProductoReservadoTraeElAvisoConSuNombre(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'guardarHojaConteo', 'id' => ':h', 'fechaFinal' => '', 'contado' => [':l1' => '4', ':l2' => '3']],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->hoja('En conteo', [':p1', ':p2'], [['stockActual' => 5], ['stockActual' => 3]]),
                'UPDATE stocksRegularizacion SET idUsuarioCuenta = :usuario + 1, cuentaDesde = NOW() WHERE id = :l2'], true, [], [
                'kiwi' => 'SELECT stockFinal FROM stocksRegularizacion WHERE id = :l1',
                'pera' => 'SELECT stockFinal FROM stocksRegularizacion WHERE id = :l2',
            ]);

        self::assertTrue($peticion['respuesta']['ok'] ?? null, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertSame([(int) $peticion['ids'][':l2']], $peticion['respuesta']['reservadas'] ?? null);
        self::assertStringContainsString('alert-warning', $peticion['respuesta']['aviso'] ?? '');
        self::assertStringContainsString('Pera', $peticion['respuesta']['aviso'] ?? '');
        self::assertStringNotContainsString('Kiwi', $peticion['respuesta']['aviso'] ?? '');
        self::assertSame(4.0, (float) $peticion['consultas']['kiwi']);
        self::assertNull($peticion['consultas']['pera']);
    }

    /** @comportamiento Aplicar la hoja trae el aviso de cuántos aplicó y cuántos saltó, con cada motivo y sus productos. */
    public function test_aplicarLaHojaTraeElAvisoDeLoAplicadoYLoSaltado(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'aplicarHojaConteo', 'id' => ':h', 'origen' => 'Directo'],
            [...$this->producto('Kiwi', 5), ...$this->producto('Pera', 3), ...$this->producto('Higo', 2),
                "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado) VALUES (:p3, :tienda, NOW(), 2, 0, 2, :usuario, 'Activo')",
                ...$this->hoja('Contada', [':p1', ':p2', ':p3'], [['stockActual' => 5, 'stockFinal' => 3, 'estado' => 'Contado'], ['stockActual' => 3, 'stockFinal' => 3, 'estado' => 'Contado'], ['stockActual' => 2, 'stockFinal' => 4, 'estado' => 'Contado']])], true);

        $aviso = $peticion['respuesta']['aviso'] ?? '';
        self::assertStringContainsString('alert-info', $aviso, $peticion['errores'] . json_encode($peticion['respuesta']));
        self::assertStringContainsString('Aplicados: 1. Saltados: 2.', $aviso);
        self::assertStringContainsString('El producto no tiene diferencia que aplicar.', $aviso);
        self::assertStringContainsString('Pera', $aviso);
        self::assertStringContainsString('Higo', $aviso);
    }

    /** @comportamiento Si no se pueden leer las incidencias de la hoja, la respuesta trae el aviso fijo y no la consulta. */
    public function test_lasIncidenciasQueNoSePuedenLeerTraenElAvisoSinLaConsulta(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'abrirIncidenciasAdjuntas', 'id' => ':h'],
            [...$this->producto('Kiwi', 5), ...$this->hoja('Contada', [':p1']), 'CREATE TEMPORARY TABLE modulo_incidencia (id INT)']);

        self::assertArrayNotHasKey('consulta', $peticion['respuesta'] ?? [], $peticion['errores']);
        self::assertSame('<div class="alert alert-danger"><strong>danger </strong><br/> No se pudieron leer las incidencias de la hoja.</div>',
            $peticion['respuesta']['error'] ?? null);
    }

    /**
     * @comportamiento La hoja lleva en la vista sus avisos y preguntas compuestos, «Dar por terminada» pregunta antes, y
     *   una hoja que no existe lo dice con el aviso compuesto.
     */
    public function test_laHojaLlevaSusAvisosYPreguntasEnLaVista(): void
    {
        $hoja = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])], ['id' => ':h', 'accion' => 'editar']);
        $noExiste = $this->pintar('hojaConteo.php', [], ['id' => '999999']);

        foreach (['<template id="preguntaTerminarHoja">', '<template id="preguntaAnularHoja">', '<template id="resultadoHojaConteo">',
            '<strong>danger </strong><br/> Respuesta no válida del servidor.', 'onclick="darPorTerminadaHojaConteo('] as $esperado) {
            self::assertStringContainsString($esperado, $hoja);
        }
        self::assertStringContainsString('<strong>warning </strong><br/> No existe esa hoja de conteo.', $noExiste);
    }

    /** @comportamiento La lista de hojas lleva en la vista sus ventanas: anular un aplicado y el reconteo. */
    public function test_laListaLlevaSusVentanasEnLaVista(): void
    {
        $lista = $this->pintar('ListaArticulosRegularizacion.php', []);
        $ajustes = $this->pintar('ListaArticulosRegularizacion.php', [], ['ajustes' => '1', 'id' => '999999']);

        foreach (['<template id="formAnularAplicado">', '<template id="formReconteoDiferencias">', '<template id="preguntaAnularMarcadas">'] as $esperado) {
            self::assertStringContainsString($esperado, $lista);
        }
        self::assertStringContainsString('<strong>info </strong><br/> No existe ese aplicado.', $ajustes);
    }

    /**
     * @comportamiento La hoja —en creación, para añadir, y en conteo, para contar— y la lista —de hojas y de aplicados—
     *   cargan sus scripts y la hoja de estilos del módulo con su versión, sin estilos en línea en lo que pinta la página.
     */
    public function test_laHojaYLaListaCarganSusScriptsYEstilosConVersion(): void
    {
        $paginas = [
            'creación' => $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('En creación', [':p1'])], ['id' => ':h', 'accion' => 'editar']),
            'conteo' => $this->pintar('hojaConteo.php', [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])], ['id' => ':h', 'accion' => 'editar']),
            'lista' => $this->pintar('ListaArticulosRegularizacion.php', [...$this->producto('Kiwi', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])]),
            'aplicados' => $this->pintar('ListaArticulosRegularizacion.php', [...$this->producto('Kiwi', 5), $this->ajusteAntiguo()], ['ajustes' => '1']),
        ];

        foreach ($paginas as $nombre => $html) {
            $ficheros = ['controllers/global.js', 'plugins/modal/func_modal.js', 'mod_producto/funciones.js', 'mod_producto/css/mod_producto.css'];
            if ($nombre === 'creación' || $nombre === 'conteo') {
                $ficheros[] = 'lib/js/teclado.js';
            }
            foreach ($ficheros as $fichero) {
                self::assertMatchesRegularExpression('#' . preg_quote($fichero, '#') . '\\?v=\\d+#', $html, $nombre . ': ' . $fichero);
            }
            $pintado = explode('plugins/modal/func_modal.js', explode('<div class="container">', $html)[1] ?? '')[0];
            self::assertStringNotContainsString('style="', $pintado, $nombre);
        }
    }

    private function ajusteAntiguo(): string
    {
        return "INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado) VALUES (:pN, :tienda, '2026-11-01 10:00:00', 5, -1, 4, :usuario, 'Activo')";
    }

    private function hojasAntes(): string
    {
        return (string) $this->db->query('SELECT COUNT(*) FROM stocksRegularizaciont')->fetch_row()[0];
    }

    private function quitarPermiso(string $accion): string
    {
        return "UPDATE permisos SET permiso = 0 WHERE idUsuario = :usuario AND modulo = 'mod_producto' AND vista = 'hojaConteo.php' AND accion = '{$accion}'";
    }

    /**
     * El guion común: la sesión, la conexión en una transacción, los permisos del módulo dados y la
     * preparación con sus identificadores. `:pN` es el último producto; `:h`, la última hoja, y `:h1`, `:h2`…
     * cada hoja en orden; `:l1`, `:l2`…
     * los productos de la hoja, en orden.
     */
    private function guion(array $preparacion, bool $conSesion, array $seleccion, array $consultas): string
    {
        $sesion = $conSesion ? [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => $this->idTienda, 'razonsocial' => 'Tienda de pruebas'],
        ] : [];
        return '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_producto/tareas.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_producto', true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ($conSesion ? ' new ClasePermisos($Usuario, $BDTpv);' : '')
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_producto\'");'
            . ' $ids = [":usuario" => "' . $this->idUsuario . '", ":tienda" => "' . $this->idTienda . '"]; $productos = 0; $lineas = 0; $hojas = 0;'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(strtr($sql, $ids));'
            . ' if (str_starts_with($sql, "INSERT INTO articulos ")) { $ids[":p" . ++$productos] = $ids[":pN"] = (string) $BDTpv->insert_id; }'
            . ' if (str_starts_with($sql, "INSERT INTO stocksRegularizaciont ")) { $ids[":h" . ++$hojas] = $ids[":h"] = (string) $BDTpv->insert_id; }'
            . ' if (str_starts_with($sql, "INSERT INTO familias ")) { $ids[":f"] = (string) $BDTpv->insert_id; }'
            . ' if (str_starts_with($sql, "INSERT INTO proveedores ")) { $ids[":v"] = (string) $BDTpv->insert_id; }'
            . ' if (str_starts_with($sql, "INSERT INTO stocksRegularizacion ")) { $ids[":l" . ++$lineas] = (string) $BDTpv->insert_id; } }'
            . ' if (' . var_export($seleccion !== [], true) . ') { $_SESSION["productos_seleccionados"] = array_map(fn ($v) => strtr($v, $ids), ' . var_export($seleccion, true) . '); }'
            . ($conSesion ? ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);' : '')
            . ' register_shutdown_function(function () use ($BDTpv, &$ids) { $resultados = [];'
            . ' foreach (' . var_export($consultas, true) . ' as $nombre => $sql) { $fila = $BDTpv->query(strtr($sql, $ids))->fetch_row(); $resultados[$nombre] = $fila === null ? null : ($fila[0] === null ? null : (string) $fila[0]); }'
            . ' echo "\n@@ESTADO@@" . json_encode(["ids" => $ids, "consultas" => $resultados]); });';
    }

    /**
     * Lanza la petición de fondo y devuelve su respuesta, sus avisos y lo que responden las consultas.
     *
     * @return array{respuesta:mixed, errores:string, ids:array<string, string>, consultas:array<string, ?string>}
     */
    private function ejecutar(array $formulario, array $preparacion = [], bool $conSesion = true, array $seleccion = [], array $consultas = []): array
    {
        $guion = $this->guion($preparacion, $conSesion, $seleccion, $consultas)
            . ' $_POST = ' . var_export($formulario, true) . ';'
            . ' $post = []; foreach ($_POST as $clave => $valor) { if (is_array($valor)) { $dentro = []; foreach ($valor as $k => $v) { $dentro[strtr((string) $k, $ids)] = strtr((string) $v, $ids); } $post[$clave] = $dentro; } else { $post[$clave] = strtr((string) $valor, $ids); } } $_POST = $post;'
            . ' include "tareas.php";';
        [$escrito, $estado, $errores] = $this->lanzar($guion);
        return ['respuesta' => json_decode(trim($escrito), true), 'errores' => $errores] + $estado;
    }

    /** Pinta una pantalla del módulo con la preparación y devuelve su HTML. */
    private function pintar(string $pantalla, array $preparacion, array $get = []): string
    {
        $guion = $this->guion($preparacion, true, [], [])
            . ' $_GET = array_map(fn ($v) => strtr((string) $v, $ids), ' . var_export($get, true) . ');'
            . ' $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_producto/' . $pantalla . '";'
            . ' include "' . $pantalla . '";';
        [$escrito, , $errores] = $this->lanzar($guion);
        self::assertStringNotContainsString('Fatal error', $errores, $errores);
        return $escrito;
    }

    /** @return array{0:string, 1:array, 2:string} */
    private function lanzar(string $guion): array
    {
        $errores = (string) tempnam(sys_get_temp_dir(), 'hojaConteo');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        [$escrito, $estado] = array_pad(explode('@@ESTADO@@', implode("\n", $salida), 2), 2, 'null');
        $estado = json_decode($estado, true) ?? ['ids' => [], 'consultas' => []];
        $texto = (string) file_get_contents($errores);
        unlink($errores);
        return [$escrito, $estado, $texto];
    }
}
