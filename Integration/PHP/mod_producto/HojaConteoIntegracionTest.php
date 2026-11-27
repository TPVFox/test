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

    /** @comportamiento La lista enseña las hojas, con su estado y sus productos, y debajo los ajustes antiguos. */
    public function test_laListaEnsenaLasHojasYDebajoLosAjustesAntiguos(): void
    {
        $pantalla = $this->pintar('ListaArticulosRegularizacion.php', [...$this->producto('Kiwi <b>', 5), ...$this->hoja('En conteo', [':p1'])]);

        self::assertStringContainsString('Hojas de conteo', $pantalla);
        self::assertStringContainsString('<td>En conteo</td>', $pantalla);
        self::assertStringContainsString('hojaConteo.php?id=', $pantalla);
        self::assertStringContainsString('Ajustes antiguos', $pantalla);
        self::assertLessThan(strpos($pantalla, 'Ajustes antiguos'), strpos($pantalla, '<td>En conteo</td>'));
    }

    /** @comportamiento La hoja enseña sus productos, con el nombre escrito como texto, y en conteo la caja de lo contado. */
    public function test_laHojaEnsenaSusProductosComoTexto(): void
    {
        $pantalla = $this->pintar('hojaConteo.php', [...$this->producto('Kiwi <b>', 5), ...$this->hoja('En conteo', [':p1'], [['stockActual' => 5]])], ['id' => ':h']);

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
     * preparación con sus identificadores. `:pN` es el último producto; `:h`, la última hoja; `:l1`, `:l2`…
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
            . ' $ids = [":usuario" => "' . $this->idUsuario . '", ":tienda" => "' . $this->idTienda . '"]; $productos = 0; $lineas = 0;'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(strtr($sql, $ids));'
            . ' if (str_starts_with($sql, "INSERT INTO articulos ")) { $ids[":p" . ++$productos] = $ids[":pN"] = (string) $BDTpv->insert_id; }'
            . ' if (str_starts_with($sql, "INSERT INTO stocksRegularizaciont ")) { $ids[":h"] = (string) $BDTpv->insert_id; }'
            . ' if (str_starts_with($sql, "INSERT INTO familias ")) { $ids[":f"] = (string) $BDTpv->insert_id; }'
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
