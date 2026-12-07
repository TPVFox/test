<?php

/**
 * Contar desde un pedido de compras (`TQB/CC-2026-012`): la hoja «De un pedido» con todos sus productos, su enlace
 * al pedido por la incidencia —también cuando el pedido está en preparación y aún no tiene número—, «Actualizar
 * conteo» a mano y la segunda hoja de los productos de peso que han llegado a 0, contada y terminada, aplicada con el
 * permiso de regularizar. En cada pausa, el stock es lo que dan los documentos más los aplicados abiertos.
 *
 * Cada caso corre dentro de una transacción que se deshace al terminar.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class HojaDePedidoIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private \PedidosCompras $pedidos;
    private \ClaseHojasConteo $hojas;
    private int $tienda;
    private int $usuario;
    private int $proveedor;

    protected function setUp(): void
    {
        parent::setUp();
        $cwd = (string) getcwd();
        chdir(RUTA_TPVFOX . '/modulos/mod_compras');
        try {
            $this->incluirTPVFox('/modulos/mod_compras/clases/pedidosCompras.php');
        } finally {
            chdir($cwd);
        }
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseArticulosStocks.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
        $this->proveedor = $this->siembra->proveedor('Proveedor del pedido');
        $this->pedidos = new \PedidosCompras($this->db);
        $this->hojas = new \ClaseHojasConteo();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        parent::tearDown();
    }

    /** Un producto con su stock en la tienda; de peso o por unidades. */
    private function producto(string $nombre, float $stock, string $tipo = 'unidad'): int
    {
        $id = $this->siembra->articulo($nombre, ['iva' => 10, 'tipo' => $tipo]);
        $this->siembra->existenciaRegistrada($id, $stock);

        return $id;
    }

    /** @param int[] $productos */
    private function lineas(array $productos): array
    {
        $lineas = [];
        foreach ($productos as $n => $idArticulo) {
            $lineas[] = ['idArticulo' => $idArticulo, 'cref' => 'R' . $idArticulo, 'ccodbar' => '', 'cdetalle' => 'Producto ' . $idArticulo, 'ref_prov' => '', 'ncant' => 1, 'nunidades' => 1,
                'ultimoCoste' => 1, 'iva' => 10, 'nfila' => $n + 1, 'estado' => 'Activo'];
        }

        return $lineas;
    }

    /** Un pedido en preparación: su temporal, sin número. @param int[] $productos */
    private function pedidoEnPreparacion(array $productos): int
    {
        return (int) $this->pedidos->insertarDatosPedidoTemporal($this->usuario, $this->tienda, 'Nuevo', '2026-12-04', $this->lineas($productos), $this->proveedor)['id'];
    }

    /** Un pedido ya guardado, por el guardado real. @param int[] $productos */
    private function pedidoGuardado(array $productos): int
    {
        $temporal = $this->pedidoEnPreparacion($productos);
        $_SESSION = ['tiendaTpv' => ['idTienda' => $this->tienda], 'usuarioTpv' => ['id' => $this->usuario]];
        $_POST = ['fecha' => '04-12-2026', 'estado' => 'Nuevo', 'idTemporal' => (string) $temporal];
        $respuesta = $this->pedidos->guardarPedido();
        $_POST = [];

        return (int) $respuesta['id_guardo'];
    }

    private function hojasDeUnPedido(): array
    {
        $filas = $this->db->query("SELECT * FROM stocksRegularizaciont WHERE tipoConteo = 'De un pedido' ORDER BY id")->fetch_all(MYSQLI_ASSOC);

        return $filas;
    }

    private function productosDeLaHoja(int $hoja): array
    {
        return array_map('intval', array_column($this->db->query("SELECT idArticulo FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja} AND estado <> 'Borrado' ORDER BY idArticulo")->fetch_all(MYSQLI_ASSOC), 'idArticulo'));
    }

    /** Lo que la incidencia de la hoja lleva como documentos: [[dedonde, vista, id], ...]. */
    private function documentos(int $hoja): array
    {
        $incidencia = (int) $this->db->query("SELECT idIncidencia FROM stocksRegularizaciont WHERE id = {$hoja}")->fetch_row()[0];

        return $this->db->query("SELECT dedonde, vista, id_documento FROM modulo_incidencia WHERE num_incidencia = {$incidencia} ORDER BY id")->fetch_all(MYSQLI_NUM);
    }

    private function incidencia(int $hoja): array
    {
        return $this->db->query("SELECT i.estado, i.id_responsable FROM stocksRegularizaciont h JOIN modulo_incidenciat i ON i.id = h.idIncidencia WHERE h.id = {$hoja}")->fetch_assoc();
    }

    private function stock(int $idArticulo): float
    {
        return (float) $this->db->query("SELECT stockOn FROM articulosStocks WHERE idArticulo = {$idArticulo} AND idTienda = {$this->tienda}")->fetch_row()[0];
    }

    private function aplicadosAbiertos(int $idArticulo): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idArticulo = {$idArticulo} AND idstocksRegularizaciont IS NULL OR (idArticulo = {$idArticulo} AND estado = 'Activo')")->fetch_row()[0];
    }

    /** Una persona para elegir como responsable: con su estado y con o sin el permiso de contar las hojas. */
    private function persona(string $nombre, string $estado, bool $puedeContar): int
    {
        $this->db->query("INSERT INTO usuarios (username, password, fecha, group_id, estado, nombre) VALUES ('" . strtolower($nombre) . "', 'sin-uso', '2020-01-01', 1, '{$estado}', '{$nombre}')");
        $id = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES ({$id}, 'mod_producto', 'hojaConteo.php', 'Contar', " . ($puedeContar ? 1 : 0) . ')');

        return $id;
    }

    /** @comportamiento Una persona activa que puede contar es la responsable de la incidencia de la hoja del pedido (`TQB/CC-2026-039`). */
    public function test_contarPedidoConResponsableLoDejaEnLaIncidencia(): void
    {
        $pedido = $this->pedidoGuardado([$this->producto('Manzana', 5, 'peso')]);
        $marta = $this->persona('Marta', 'Activo', true);

        $respuesta = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario, $marta);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame((string) $marta, (string) $this->incidencia((int) $respuesta['id'])['id_responsable']);
    }

    /** @comportamiento Un responsable que no existe, está inactivo o no puede contar se rechaza y no se crea nada. */
    public function test_unResponsableQueNoPuedeContarSeRechazaYNoCreaNada(): void
    {
        $pedido = $this->pedidoGuardado([$this->producto('Manzana', 5, 'peso')]);
        $inactiva = $this->persona('Irene', 'Inactivo', true);
        $sinPermiso = $this->persona('Pedro', 'Activo', false);

        foreach ([99999999, $inactiva, $sinPermiso] as $responsable) {
            $respuesta = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario, $responsable);

            self::assertFalse($respuesta['ok'] ?? true, (string) $responsable);
            self::assertNotSame('', (string) ($respuesta['motivo'] ?? ''));
        }
        self::assertCount(0, $this->hojasDeUnPedido());
    }

    /** @comportamiento Las personas que se pueden elegir son las activas con la acción de contar las hojas. */
    public function test_lasPersonasParaContarSonLasActivasConPermiso(): void
    {
        $marta = $this->persona('Marta', 'Activo', true);
        $inactiva = $this->persona('Irene', 'Inactivo', true);
        $sinPermiso = $this->persona('Pedro', 'Activo', false);

        $ids = array_map('intval', array_column($this->hojas->personasParaContar(), 'id'));

        self::assertContains($marta, $ids);
        self::assertNotContains($inactiva, $ids);
        self::assertNotContains($sinPermiso, $ids);
        self::assertSame('Marta', $this->hojas->personasParaContar()[array_search($marta, $ids, true)]['nombre']);
    }

    /** @comportamiento El estado del pedido dice si hay hoja abierta y lo que cambiaría actualizarla; un pedido que no existe se rechaza como hoy. */
    public function test_elEstadoDelPedidoDiceSiHayHojaYLoQueCambiaria(): void
    {
        $pedido = $this->pedidoGuardado([$this->producto('Manzana', 5, 'peso'), $this->producto('Pera', 7)]);

        $sin = $this->hojas->estadoDelPedido($pedido, 0, $this->tienda);
        $hoja = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);
        $con = $this->hojas->estadoDelPedido($pedido, 0, $this->tienda);
        $noExiste = $this->hojas->estadoDelPedido(99999999, 0, $this->tienda);

        self::assertTrue($sin['ok'] ?? false, json_encode($sin));
        self::assertNull($sin['hoja']);
        self::assertSame(['id' => (int) $hoja['id'], 'anadidos' => 0, 'quitados' => 0], $con['hoja']);
        self::assertFalse($noExiste['ok'] ?? true);
        self::assertSame('No existe el pedido.', $noExiste['motivo']);
        self::assertCount(1, $this->hojasDeUnPedido(), 'Consultar el estado no crea nada');
    }

    /** @comportamiento Contar otra vez con otro responsable no crea otra hoja ni cambia el responsable de la primera. */
    public function test_contarOtraVezConOtroResponsableNoCreaOtraNiLoCambia(): void
    {
        $pedido = $this->pedidoGuardado([$this->producto('Manzana', 5, 'peso')]);
        $marta = $this->persona('Marta', 'Activo', true);
        $laura = $this->persona('Laura', 'Activo', true);

        $primera = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario, $marta);
        $segunda = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario, $laura);

        self::assertFalse($segunda['creada']);
        self::assertSame($primera['id'], $segunda['id']);
        self::assertCount(1, $this->hojasDeUnPedido());
        self::assertSame((string) $marta, (string) $this->incidencia((int) $primera['id'])['id_responsable']);
    }

    /** @comportamiento Contar un pedido guardado crea la hoja «De un pedido» con todos sus productos, y su incidencia sin asignar lleva el pedido y la hoja. */
    public function test_contarUnPedidoGuardadoCreaLaHojaConTodosSusProductos(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $b = $this->producto('Pera', 7);
        $pedido = $this->pedidoGuardado([$a, $b]);

        $respuesta = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $hojas = $this->hojasDeUnPedido();
        self::assertCount(1, $hojas);
        self::assertSame('En creación', $hojas[0]['estado']);
        self::assertSame([min($a, $b), max($a, $b)], $this->productosDeLaHoja((int) $hojas[0]['id']));
        self::assertSame('Abierta', $this->incidencia((int) $hojas[0]['id'])['estado']);
        self::assertNull($this->incidencia((int) $hojas[0]['id'])['id_responsable'], 'Sin asignar');
        $documentos = $this->documentos((int) $hojas[0]['id']);
        self::assertContains(['mod_compras', 'pedido', (string) $pedido], $documentos);
        self::assertContains(['mod_producto', 'hoja', $hojas[0]['id']], $documentos);
    }

    /** @comportamiento Contar un pedido en preparación marca la hoja con su temporal: aún no hay pedido que enlazar. */
    public function test_contarUnPedidoEnPreparacionMarcaLaHojaConSuTemporal(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $temporal = $this->pedidoEnPreparacion([$a]);

        $respuesta = $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $hoja = $this->hojasDeUnPedido()[0];
        self::assertSame((string) $temporal, $hoja['idPedidoTemporal']);
        self::assertSame([$a], $this->productosDeLaHoja((int) $hoja['id']));
        self::assertNotContains('pedido', array_column($this->documentos((int) $hoja['id']), 1));
    }

    /** @comportamiento Al guardar el pedido en preparación, el enlace pasa al pedido guardado y la marca del temporal se vacía. */
    public function test_alEnlazarElPedidoGuardadoLaHojaLoLleva(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $temporal = $this->pedidoEnPreparacion([$a]);
        $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario);
        $hoja = (int) $this->hojasDeUnPedido()[0]['id'];

        $enlace = $this->hojas->enlazarConPedido($temporal, 777, $this->usuario);

        self::assertTrue($enlace['ok'] ?? false, json_encode($enlace));
        self::assertContains(['mod_compras', 'pedido', '777'], $this->documentos($hoja));
        self::assertNull($this->db->query("SELECT idPedidoTemporal FROM stocksRegularizaciont WHERE id = {$hoja}")->fetch_row()[0]);
        $otra = $this->hojas->enlazarConPedido($temporal, 777, $this->usuario);
        self::assertTrue($otra['ok'] ?? false, 'Sin hoja marcada, no hay nada que enlazar y no falla');
        self::assertCount(1, array_filter($this->documentos($hoja), fn ($d) => $d[1] === 'pedido'));
    }

    /**
     * TQB/CC-2026-051.
     *
     * @comportamiento Añadir el pedido guardado a la incidencia «En espera» de su hoja la deja «En espera»: solo anota el
     *   pedido, como documento.
     */
    public function test_alEnlazarElPedidoLaIncidenciaConservaSuEstado(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $temporal = $this->pedidoEnPreparacion([$a]);
        $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario);
        $hoja = (int) $this->hojasDeUnPedido()[0]['id'];
        $incidencia = (int) $this->db->query("SELECT idIncidencia FROM stocksRegularizaciont WHERE id = {$hoja}")->fetch_row()[0];
        $this->db->query("UPDATE modulo_incidenciat SET estado = 'En espera' WHERE id = {$incidencia}");

        $enlace = $this->hojas->enlazarConPedido($temporal, 777, $this->usuario);

        self::assertTrue($enlace['ok'] ?? false, json_encode($enlace));
        self::assertContains(['mod_compras', 'pedido', '777'], $this->documentos($hoja));
        self::assertSame('En espera', $this->db->query("SELECT estado FROM modulo_incidenciat WHERE id = {$incidencia}")->fetch_row()[0]);
    }

    /** @comportamiento Con una hoja abierta del pedido —en creación o en conteo— no se crea otra. */
    public function test_conUnaHojaAbiertaNoSeCreaOtra(): void
    {
        $a = $this->producto('Manzana', 5);
        $pedido = $this->pedidoGuardado([$a]);
        $primera = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);
        $this->hojas->empezar((int) $primera['id'], $this->tienda, $this->usuario);

        $segunda = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);

        self::assertTrue($segunda['ok'] ?? false);
        self::assertFalse($segunda['creada'] ?? true);
        self::assertSame($primera['id'], $segunda['id']);
        self::assertCount(1, $this->hojasDeUnPedido());
    }

    /** @comportamiento La doble pulsación de «Contar» no duplica la hoja. */
    public function test_laDoblePulsacionNoDuplicaLaHoja(): void
    {
        $pedido = $this->pedidoGuardado([$this->producto('Manzana', 5)]);

        $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);
        $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);

        self::assertCount(1, $this->hojasDeUnPedido());
        self::assertCount(1, array_filter($this->documentos((int) $this->hojasDeUnPedido()[0]['id']), fn ($d) => $d[1] === 'pedido'));
    }

    /** @comportamiento Con la hoja terminada o anulada, «Contar» crea otra. */
    public function test_conLaHojaTerminadaOAnuladaSeCreaOtra(): void
    {
        $pedido = $this->pedidoGuardado([$this->producto('Manzana', 5)]);
        $primera = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);
        $this->db->query("UPDATE stocksRegularizaciont SET estado = 'Contada' WHERE id = {$primera['id']}");
        $segunda = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);
        $this->hojas->anular((int) $segunda['id'], $this->usuario);
        $tercera = $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);

        self::assertTrue($segunda['creada'] && $tercera['creada']);
        self::assertCount(3, $this->hojasDeUnPedido());
    }

    /** @comportamiento «Actualizar conteo» añade los productos que el pedido tiene de más y quita los sin contar que ya no tiene. */
    public function test_actualizarConteoAnadeYQuita(): void
    {
        $a = $this->producto('Manzana', 5);
        $b = $this->producto('Pera', 7);
        $c = $this->producto('Kiwi', 2);
        $temporal = $this->pedidoEnPreparacion([$a, $b]);
        $hoja = (int) $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario)['id'];
        $this->pedidos->modificarDatosPedidoTemporal($this->usuario, $this->tienda, 'Nuevo', '2026-12-04', $temporal, $this->lineas([$a, $c]));

        $resumen = $this->hojas->diferenciaConElPedido(0, $temporal, $this->tienda);
        $respuesta = $this->hojas->actualizarConteoPedido(0, $temporal, $this->tienda, $this->usuario);

        self::assertSame([1, 1], [$resumen['anadidos'], $resumen['quitados']], 'Enseña antes lo que hará');
        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $esperados = [$a, $c];
        sort($esperados);
        self::assertSame($esperados, $this->productosDeLaHoja($hoja));
    }

    /** @comportamiento «Actualizar conteo» no quita lo ya contado, aunque el pedido ya no lo lleve. */
    public function test_actualizarConteoNoQuitaLoYaContado(): void
    {
        $a = $this->producto('Manzana', 5);
        $b = $this->producto('Pera', 7);
        $temporal = $this->pedidoEnPreparacion([$a, $b]);
        $hoja = (int) $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario)['id'];
        $this->hojas->empezar($hoja, $this->tienda, $this->usuario);
        $this->db->query("UPDATE stocksRegularizacion SET stockFinal = 4 WHERE idstocksRegularizaciont = {$hoja} AND idArticulo = {$b}");
        $this->pedidos->modificarDatosPedidoTemporal($this->usuario, $this->tienda, 'Nuevo', '2026-12-04', $temporal, $this->lineas([$a]));

        $this->hojas->actualizarConteoPedido(0, $temporal, $this->tienda, $this->usuario);

        self::assertContains($b, $this->productosDeLaHoja($hoja), 'El producto contado se conserva');
        self::assertEquals(4.0, (float) $this->db->query("SELECT stockFinal FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja} AND idArticulo = {$b}")->fetch_row()[0]);
    }

    /** @comportamiento La hoja no cambia sola cuando cambia el pedido: solo con «Actualizar conteo». */
    public function test_laHojaNoCambiaSolaCuandoCambiaElPedido(): void
    {
        $a = $this->producto('Manzana', 5);
        $c = $this->producto('Kiwi', 2);
        $temporal = $this->pedidoEnPreparacion([$a]);
        $hoja = (int) $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario)['id'];

        $this->pedidos->modificarDatosPedidoTemporal($this->usuario, $this->tienda, 'Nuevo', '2026-12-04', $temporal, $this->lineas([$a, $c]));

        self::assertSame([$a], $this->productosDeLaHoja($hoja));
    }

    /** @comportamiento Sin pedido, o sin productos, no se cuenta y no queda nada. */
    public function test_contarSeRechazaSinCambiarNada(): void
    {
        $vacio = $this->pedidoEnPreparacion([]);

        $sinPedido = $this->hojas->contarPedido(0, 0, $this->tienda, $this->usuario);
        $inexistente = $this->hojas->contarPedido(987654, 0, $this->tienda, $this->usuario);
        $sinProductos = $this->hojas->contarPedido(0, $vacio, $this->tienda, $this->usuario);

        self::assertFalse($sinPedido['ok'] ?? true);
        self::assertFalse($inexistente['ok'] ?? true);
        self::assertFalse($sinProductos['ok'] ?? true);
        self::assertSame([], $this->hojasDeUnPedido());
    }

    /** @comportamiento Un fallo a mitad al contar —un producto que no existe en el pedido— no deja hoja, incidencia ni marca. */
    public function test_unFalloAlContarNoDejaNadaAMedias(): void
    {
        $a = $this->producto('Manzana', 5);
        $temporal = $this->pedidoEnPreparacion([$a, 987654321]);
        $incidencias = (int) $this->db->query('SELECT COUNT(*) FROM modulo_incidenciat')->fetch_row()[0];
        ini_set('error_log', sys_get_temp_dir() . '/hoja-de-pedido.log');

        $respuesta = $this->hojas->contarPedido(0, $temporal, $this->tienda, $this->usuario);

        self::assertFalse($respuesta['ok'] ?? true);
        self::assertSame([], $this->hojasDeUnPedido());
        self::assertSame($incidencias, (int) $this->db->query('SELECT COUNT(*) FROM modulo_incidenciat')->fetch_row()[0]);
    }

    /** @comportamiento La hoja de los 0 nace contada y terminada, con su incidencia resuelta; con el permiso aplica y deja los aplicados abiertos con su incidencia. */
    public function test_laHojaDeCerosAplicaConPermiso(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $b = $this->producto('Naranja', 3, 'peso');
        $pedido = $this->pedidoGuardado([$a, $b]);

        $respuesta = $this->hojas->hojaDeCeros($pedido, [$a, $b], $this->usuario, $this->tienda, true);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $hoja = $this->hojasDeUnPedido()[0];
        self::assertSame('Contada', $hoja['estado']);
        self::assertSame('Resuelta', $this->incidencia((int) $hoja['id'])['estado']);
        self::assertContains(['mod_compras', 'pedido', (string) $pedido], $this->documentos((int) $hoja['id']));
        self::assertEquals(0.0, $this->stock($a));
        self::assertEquals(0.0, $this->stock($b));
        $aplicados = $this->db->query("SELECT idArticulo, stockModif, estado, idIncidencia FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja['id']}")->fetch_all(MYSQLI_ASSOC);
        self::assertCount(2, $aplicados);
        foreach ($aplicados as $linea) {
            self::assertEquals(0.0, (float) $this->db->query("SELECT stockFinal FROM stocksRegularizacion WHERE idArticulo = {$linea['idArticulo']} AND idstocksRegularizaciont = {$hoja['id']}")->fetch_row()[0]);
        }
        $abiertos = $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idstocksRegularizaciont IS NULL AND estado = 'Activo' AND idArticulo IN ({$a},{$b})")->fetch_row()[0];
        self::assertSame('2', (string) $abiertos);
    }

    /** @comportamiento Sin el permiso de regularizar la hoja de los 0 queda registrada y el stock no cambia. */
    public function test_laHojaDeCerosSinPermisoNoTocaElStock(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $pedido = $this->pedidoGuardado([$a]);

        $respuesta = $this->hojas->hojaDeCeros($pedido, [$a], $this->usuario, $this->tienda, false);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame('Contada', $this->hojasDeUnPedido()[0]['estado']);
        self::assertEquals(5.0, $this->stock($a));
        self::assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idArticulo = {$a} AND idstocksRegularizaciont IS NULL AND estado = 'Activo'")->fetch_row()[0]);
    }

    /** @comportamiento Cada producto de la hoja de los 0 dice por qué se cuenta: el pedido en que llegó a 0 (`TQB/CC-2026-014`). */
    public function test_laHojaDeCerosDicePorQueSeCuentaCadaProducto(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $b = $this->producto('Naranja', 3, 'peso');
        $pedido = $this->pedidoGuardado([$a, $b]);

        $this->hojas->hojaDeCeros($pedido, [$a, $b], $this->usuario, $this->tienda, false);

        $hoja = $this->hojasDeUnPedido()[0];
        $motivos = $this->db->query("SELECT DISTINCT porQue FROM stocksRegularizacion WHERE idstocksRegularizaciont = {$hoja['id']}")->fetch_all();
        self::assertSame([["Llegó a 0 al hacer el pedido nº {$pedido}"]], $motivos);
    }

    /** @comportamiento Un producto que ya está a 0 queda contado y no abre aplicado. */
    public function test_unProductoYaA0QuedaContadoSinAplicado(): void
    {
        $a = $this->producto('Manzana', 0, 'peso');
        $pedido = $this->pedidoGuardado([$a]);

        $respuesta = $this->hojas->hojaDeCeros($pedido, [$a], $this->usuario, $this->tienda, true);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame('Contada', $this->hojasDeUnPedido()[0]['estado']);
        self::assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idArticulo = {$a} AND idstocksRegularizaciont IS NULL AND estado = 'Activo'")->fetch_row()[0]);
    }

    /** @comportamiento No se ofrece ni se vuelve a aplicar un producto con una hoja de 0 de ese pedido o con un aplicado abierto. */
    public function test_noSeOfreceNiSeAplicaDosVeces(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $b = $this->producto('Naranja', 3, 'peso');
        $pedido = $this->pedidoGuardado([$a, $b]);
        $this->hojas->hojaDeCeros($pedido, [$a], $this->usuario, $this->tienda, true);

        $ofrecidos = array_map('intval', array_column($this->hojas->productosDePesoDelPedido($pedido, $this->tienda), 'idArticulo'));
        $otra = $this->hojas->hojaDeCeros($pedido, [$a, $b], $this->usuario, $this->tienda, true);

        self::assertSame([$b], $ofrecidos);
        self::assertTrue($otra['ok'] ?? false, json_encode($otra));
        self::assertEquals(0.0, $this->stock($a));
        self::assertSame('1', (string) $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idArticulo = {$a} AND idstocksRegularizaciont IS NULL AND estado = 'Activo'")->fetch_row()[0]);
    }

    /** @comportamiento Solo los productos de peso del pedido se ofrecen, con su stock del programa. */
    public function test_seOfrecenSoloLosDePesoConSuStock(): void
    {
        $peso = $this->producto('Manzana', 5.5, 'peso');
        $unidad = $this->producto('Pera', 7);
        $pedido = $this->pedidoGuardado([$peso, $unidad]);

        $ofrecidos = $this->hojas->productosDePesoDelPedido($pedido, $this->tienda);

        self::assertCount(1, $ofrecidos);
        self::assertSame($peso, (int) $ofrecidos[0]['idArticulo']);
        self::assertEquals(5.5, (float) $ofrecidos[0]['stock']);
    }

    /** @comportamiento Un fallo a mitad en la hoja de los 0 —un producto que no existe— no deja hoja, incidencia ni aplicado. */
    public function test_unFalloEnLaHojaDeCerosNoDejaNadaAMedias(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $pedido = $this->pedidoGuardado([$a]);
        ini_set('error_log', sys_get_temp_dir() . '/hoja-de-pedido.log');

        $respuesta = $this->hojas->hojaDeCeros($pedido, [$a, 987654321], $this->usuario, $this->tienda, true);

        self::assertFalse($respuesta['ok'] ?? true);
        self::assertSame([], $this->hojasDeUnPedido());
        self::assertEquals(5.0, $this->stock($a));
        self::assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idArticulo = {$a} AND estado = 'Activo' AND idstocksRegularizaciont IS NULL")->fetch_row()[0]);
    }

    /** @comportamiento Un cero marcado por error se anula: el stock vuelve a lo que daban los documentos. */
    public function test_unCeroPorErrorSeAnula(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $pedido = $this->pedidoGuardado([$a]);
        $this->hojas->hojaDeCeros($pedido, [$a], $this->usuario, $this->tienda, true);
        $aplicado = (int) $this->db->query("SELECT id FROM stocksRegularizacion WHERE idArticulo = {$a} AND idstocksRegularizaciont IS NULL AND estado = 'Activo'")->fetch_row()[0];

        $anulado = $this->hojas->anularAplicado($aplicado, '', 'Marcado por error', $this->usuario);

        self::assertTrue($anulado['ok'] ?? false, json_encode($anulado));
        self::assertEquals(5.0, $this->stock($a));
    }

    /** @comportamiento En cada pausa, el stock es lo que dan los documentos más los aplicados abiertos, también si se regenera. */
    public function test_elStockCuadraEnCadaPausa(): void
    {
        $a = $this->producto('Manzana', 5, 'peso');
        $pedido = $this->pedidoGuardado([$a]);
        $suma = fn () => $this->hojas->sumaAplicadosAbiertos($a, $this->tienda);

        $this->hojas->contarPedido($pedido, 0, $this->tienda, $this->usuario);
        self::assertEquals(5.0, $this->stock($a));
        $this->hojas->hojaDeCeros($pedido, [$a], $this->usuario, $this->tienda, true);
        self::assertEquals(0.0, $this->stock($a));
        self::assertEquals(-5.0, (float) $suma(), 'El aplicado abierto es lo que explica el 0');
        // Los documentos dan 5 (la existencia sembrada); documentos + aplicados abiertos = 0 = el stock
        self::assertEquals(5.0 + (float) $suma(), $this->stock($a));
    }
}
