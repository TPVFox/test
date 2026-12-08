<?php
/**
 * Documentar un aplicado abierto con el albarán Especial del día del conteo (TQB/CC-2026-011).
 *
 * En cada pausa, el stock del programa es lo que dan los documentos más los aplicados abiertos: documentar lleva las
 * líneas al temporal sin tocar el stock, y guardar el albarán documenta el aplicado en una sola operación sin moverlo.
 * Cada caso corre en un proceso aparte, dentro de una transacción que se deshace.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DocumentarAplicadosIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private int $tienda;
    private int $usuario;
    private int $especial;
    private int $articulo;
    private \ClaseHojasConteo $hojas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_compras/clases/ClaseCompras.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseArticulosStocks.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        // El albarán de compras se incluye con rutas relativas a su módulo, como al cargarlo la pantalla
        chdir(RUTA_TPVFOX . '/modulos/mod_compras');
        $GLOBALS['URLCom'] = RUTA_TPVFOX;
        $this->incluirTPVFox('/modulos/mod_compras/clases/albaranesCompras.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
        $this->especial = $this->siembra->proveedor('Mermas del obrador');
        $this->db->query("UPDATE proveedores SET estado = 'Especial' WHERE idProveedor = {$this->especial}");
        $this->articulo = $this->siembra->articulo('Costilla', ['iva' => 10]);
        $this->siembra->existenciaRegistrada($this->articulo, 10.0);
        // Una compra anterior al conteo: su coste es el de las líneas del albarán Especial
        $this->siembra->entradaProveedor($this->articulo, 5.0, '2026-11-01', ['coste' => 3.5]);
        $this->db->query("UPDATE articulosStocks SET stockOn = 10 WHERE idArticulo = {$this->articulo}");
        $this->hojas = new \ClaseHojasConteo();
    }

    /** Un aplicado abierto del producto, de una fecha de conteo, con su incidencia sin resolver. */
    private function aplicado(float $diferencia, string $dia = '2026-11-27', ?int $articulo = null): int
    {
        $articulo ??= $this->articulo;
        $numero = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) + 1 FROM modulo_incidenciat')->fetch_row()[0] + 1000;
        $this->db->query("INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES ({$numero}, 'Abierta', {$this->usuario}, {$this->usuario}, NOW(), 'mod_producto', NOW())");
        $this->db->query("INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, vista, id_documento, mensaje, datos, estado) VALUES ({$numero}, NOW(), {$this->usuario}, 'mod_producto', 'producto', {$articulo}, 'Averiguar', '{}', '0')");
        $this->db->query("INSERT INTO stocksRegularizacion (idArticulo, idTienda, fechaRegularizacion, stockActual, stockModif, stockFinal, idUsuario, estado, origen, idIncidencia) VALUES ({$articulo}, {$this->tienda}, '{$dia} 10:00:00', 0, {$diferencia}, {$diferencia}, {$this->usuario}, 'Activo', 'Directo', {$numero})");

        return (int) $this->db->insert_id;
    }

    private function fila(int $id): array
    {
        return $this->db->query("SELECT r.*, i.estado AS estadoIncidencia FROM stocksRegularizacion r LEFT JOIN modulo_incidenciat i ON i.id = r.idIncidencia WHERE r.id = {$id}")->fetch_assoc();
    }

    private function stock(?int $articulo = null): float
    {
        return (float) $this->db->query('SELECT stockOn FROM articulosStocks WHERE idArticulo = ' . ($articulo ?? $this->articulo) . " AND idTienda = {$this->tienda}")->fetch_row()[0];
    }

    private function lineasDelTemporal(int $id): array
    {
        return json_decode((string) $this->db->query("SELECT Productos FROM albproltemporales WHERE id = {$id}")->fetch_row()[0], true);
    }

    private function guardar(int $idTemporal): array
    {
        $_SESSION['tiendaTpv'] = ['idTienda' => $this->tienda];
        $_SESSION['usuarioTpv'] = ['id' => $this->usuario];
        $_POST = ['idTemporal' => $idTemporal, 'estado' => 'Nuevo', 'suNumero' => '', 'formaVenci' => '', 'fechaVenci' => '', 'fecha' => '27-11-2026', 'hora' => ''];
        $errores = @(new \AlbaranesCompras($this->db))->guardarAlbaran();
        $_POST = [];

        return $errores;
    }

    /**
     * TQB/CC-2026-050.
     *
     * @comportamiento Documentar deja en la incidencia del aplicado el paso del temporal, con su número, de compras, y lo
     *   que pasó, firmado por quien documenta; no cambia su estado ni su responsable.
     */
    public function test_documentarLoAnotaEnLaIncidenciaDelAplicado(): void
    {
        $id = $this->aplicado(-2.0);
        $numero = (int) $this->fila($id)['idIncidencia'];
        $this->db->query("UPDATE modulo_incidenciat SET estado = 'En espera' WHERE id = {$numero}");

        $respuesta = $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Se rompió en cámara', $this->usuario, $this->tienda);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $temporal = (int) $this->fila($id)['idTemporal'];
        $paso = $this->db->query("SELECT mensaje, id_usuario FROM modulo_incidencia WHERE num_incidencia = {$numero} ORDER BY id DESC LIMIT 1")->fetch_row();
        self::assertSame(['Preparado el albarán temporal nº ' . $temporal . ' de compras, sin guardar: «Se rompió en cámara». El aplicado sigue abierto hasta que se guarde el albarán.', (string) $this->usuario], $paso);
        self::assertSame(['En espera', (string) $this->usuario], $this->db->query("SELECT estado, id_responsable FROM modulo_incidenciat WHERE id = {$numero}")->fetch_row());
    }

    /** @comportamiento Documentar lleva una línea al temporal del Especial, con el signo, el coste anterior al conteo y la fecha del conteo; el stock no cambia. */
    public function test_documentarLlevaLaLineaAlTemporalSinMoverElStock(): void
    {
        $id = $this->aplicado(-2.0);

        $respuesta = $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Se rompió en cámara', $this->usuario, $this->tienda);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $fila = $this->fila($id);
        self::assertSame('Activo', $fila['estado']);
        self::assertSame('C', $fila['tipoTemporal']);
        $lineas = $this->lineasDelTemporal((int) $fila['idTemporal']);
        self::assertCount(1, $lineas);
        self::assertEquals(-2.0, $lineas[0]['ncant']);
        self::assertEquals(3.5, $lineas[0]['ultimoCoste']);
        self::assertSame('2026-11-27 00:00:00', $this->db->query("SELECT Fecha FROM albproltemporales WHERE id = {$fila['idTemporal']}")->fetch_row()[0]);
        self::assertEquals(10.0, $this->stock());
        self::assertEquals(-2.0, $this->hojas->sumaAplicadosAbiertos($this->articulo, $this->tienda), 'Mientras es temporal, la regeneración sigue sumándolo');
    }

    /** @comportamiento Con dos aplicados abiertos del mismo producto (`TQB/CC-2026-032`), documentar uno lleva solo ese al temporal y deja el otro sin tocar. */
    public function test_conDosAplicadosDelMismoProductoDocumentarUnoDejaElOtro(): void
    {
        $uno = $this->aplicado(-2.0, '2026-11-20');
        $otro = $this->aplicado(-1.0, '2026-11-21');

        $respuesta = $this->hojas->documentar([$uno], 'proveedor', $this->especial, 'Se rompió en cámara', $this->usuario, $this->tienda);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $filaUno = $this->fila($uno);
        $filaOtro = $this->fila($otro);
        self::assertSame('C', $filaUno['tipoTemporal']);
        self::assertCount(1, $this->lineasDelTemporal((int) $filaUno['idTemporal']));
        self::assertEquals(-2.0, $this->lineasDelTemporal((int) $filaUno['idTemporal'])[0]['ncant']);
        self::assertNull($filaOtro['tipoTemporal']);
        self::assertSame('Activo', $filaOtro['estado']);
        self::assertEquals(10.0, $this->stock());
        self::assertEquals(-3.0, $this->hojas->sumaAplicadosAbiertos($this->articulo, $this->tienda));
    }

    /** Un proveedor Especial más, con su causa en el formato de la configuración. */
    private function otroEspecial(string $nombre): int
    {
        $id = $this->siembra->proveedor($nombre);
        $this->db->query("UPDATE proveedores SET estado = 'Especial' WHERE idProveedor = {$id}");

        return $id;
    }

    /** Deja guardados, en la configuración del local, los «qué pasó» predefinidos: id => [texto, causa]. */
    private function quePaso(array $opciones): void
    {
        $lista = [];
        foreach ($opciones as $id => [$texto, $causa]) {
            $lista[] = ['id' => $id, 'texto' => $texto, 'causa' => $causa];
        }
        $json = $this->db->real_escape_string(json_encode(['que_paso' => $lista]));
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'");
        $this->db->query("INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'mod_producto_conteo', '{$json}', NOW())");
    }

    private function proveedorDelTemporal(int $id): int
    {
        return (int) $this->db->query('SELECT idProveedor FROM albproltemporales WHERE id = ' . (int) $this->fila($id)['idTemporal'])->fetch_row()[0];
    }

    /** @comportamiento Una opción con causa fija documenta con esa causa y con su texto (`TQB/CC-2026-033`). */
    public function test_unaOpcionConCausaFijaDocumentaConSuCausaYSuTexto(): void
    {
        $merma = $this->otroEspecial('Diferencias de peso');
        $this->quePaso([1 => ['Diferencia de peso, sin causa conocida', 'proveedor:' . $merma]]);
        $id = $this->aplicado(-2.0);

        $respuesta = $this->hojas->documentar([$id], '', 0, '', $this->usuario, $this->tienda, 1);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame($merma, $this->proveedorDelTemporal($id));
        self::assertStringContainsString('Diferencia de peso, sin causa conocida', $this->fila($id)['resolucion']);
    }

    /** @comportamiento La causa que trae la petición se ignora cuando la opción tiene la suya. */
    public function test_laCausaDeUnaOpcionFijaNoLaCambiaLaPeticion(): void
    {
        $merma = $this->otroEspecial('Diferencias de peso');
        $this->quePaso([1 => ['Diferencia de peso', 'proveedor:' . $merma]]);
        $id = $this->aplicado(-2.0);

        $respuesta = $this->hojas->documentar([$id], 'proveedor', $this->especial, '', $this->usuario, $this->tienda, 1);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        self::assertSame($merma, $this->proveedorDelTemporal($id));
    }

    /** @comportamiento Una opción sin causa usa la elegida; con comentario, el texto es el de la opción, « — » y el comentario. */
    public function test_unaOpcionSinCausaUsaLaElegidaYSuComentarioSeAnade(): void
    {
        $this->quePaso([2 => ['Rotura en cámara', '']]);
        $solo = $this->aplicado(-2.0);
        $con = $this->aplicado(-1.0, '2026-11-26');

        $this->hojas->documentar([$solo], 'proveedor', $this->especial, '', $this->usuario, $this->tienda, 2);
        $this->hojas->documentar([$con], 'proveedor', $this->especial, 'Se cayó la caja', $this->usuario, $this->tienda, 2);

        self::assertSame($this->especial, $this->proveedorDelTemporal($solo));
        self::assertSame('Rotura en cámara', trim($this->fila($solo)['resolucion']));
        self::assertSame('Rotura en cámara — Se cayó la caja', trim($this->fila($con)['resolucion']));
    }

    /** @comportamiento «Otro» (sin opción) sin comentario se rechaza en el servidor; con comentario se documenta como siempre. */
    public function test_otroSinComentarioSeRechazaYConComentarioSeDocumenta(): void
    {
        $this->quePaso([2 => ['Rotura en cámara', '']]);
        $id = $this->aplicado(-2.0);

        $sin = $this->hojas->documentar([$id], 'proveedor', $this->especial, '   ', $this->usuario, $this->tienda, 0);
        self::assertFalse($sin['ok'] ?? true, json_encode($sin));
        self::assertNull($this->fila($id)['tipoTemporal']);

        $con = $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Algo pasó', $this->usuario, $this->tienda, 0);
        self::assertTrue($con['ok'] ?? false, json_encode($con));
    }

    /** @comportamiento Una opción que ya no está en la configuración se rechaza, sin documentar nada. */
    public function test_unaOpcionQueYaNoExisteSeRechaza(): void
    {
        $id = $this->aplicado(-2.0);

        $respuesta = $this->hojas->documentar([$id], 'proveedor', $this->especial, '', $this->usuario, $this->tienda, 7);

        self::assertFalse($respuesta['ok'] ?? true, json_encode($respuesta));
        self::assertStringContainsString('opción', (string) ($respuesta['motivo'] ?? ''));
        self::assertNull($this->fila($id)['tipoTemporal']);
    }

    /** @comportamiento Una opción con causa fija que dejó de ser Especial se rechaza con su motivo: no se documenta contra ella. */
    public function test_unaOpcionConCausaQueYaNoValeSeRechaza(): void
    {
        $merma = $this->otroEspecial('Diferencias de peso');
        $this->quePaso([1 => ['Diferencia de peso', 'proveedor:' . $merma]]);
        $this->db->query("UPDATE proveedores SET estado = 'Activo' WHERE idProveedor = {$merma}");
        $id = $this->aplicado(-2.0);

        $respuesta = $this->hojas->documentar([$id], '', 0, '', $this->usuario, $this->tienda, 1);

        self::assertFalse($respuesta['ok'] ?? true, json_encode($respuesta));
        self::assertNull($this->fila($id)['tipoTemporal']);
    }

    /** @comportamiento Cambiar o borrar la opción después no cambia el texto de lo ya documentado: se copió, no se enlazó. */
    public function test_cambiarOBorrarLaOpcionNoCambiaLoYaDocumentado(): void
    {
        $this->quePaso([1 => ['Rotura en cámara', '']]);
        $id = $this->aplicado(-2.0);
        $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Caja caída', $this->usuario, $this->tienda, 1);

        $this->quePaso([1 => ['Otro texto distinto', '']]);
        self::assertSame('Rotura en cámara — Caja caída', trim($this->fila($id)['resolucion']));
        $this->quePaso([]);
        self::assertSame('Rotura en cámara — Caja caída', trim($this->fila($id)['resolucion']));
    }

    /** @comportamiento Guardar el albarán documenta el aplicado en una sola operación: el stock no se mueve y su incidencia se resuelve con el albarán. */
    public function test_guardarElAlbaranDocumentaYDejaElStockIgual(): void
    {
        $id = $this->aplicado(-2.0);
        $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Se rompió en cámara', $this->usuario, $this->tienda);
        $temporal = (int) $this->fila($id)['idTemporal'];

        $errores = $this->guardar($temporal);

        self::assertSame([], $errores, json_encode($errores));
        $fila = $this->fila($id);
        self::assertSame('Documentado', $fila['estado']);
        self::assertSame('Resuelta', $fila['estadoIncidencia']);
        self::assertEquals(10.0, $this->stock(), 'El albarán resta 2 y se quita el ajuste de -2');
        self::assertEquals(0.0, $this->hojas->sumaAplicadosAbiertos($this->articulo, $this->tienda), 'La regeneración lo cuenta ya por el albarán');
        $albaran = $this->db->query("SELECT t.Fecha, l.ncant FROM albprot t JOIN albprolinea l ON l.idalbpro = t.id WHERE t.idProveedor = {$this->especial}")->fetch_assoc();
        self::assertStringStartsWith('2026-11-27', $albaran['Fecha']);
        self::assertEquals(-2.0, $albaran['ncant']);
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM albproltemporales WHERE id = {$temporal}")->fetch_row()[0]);
    }

    /** @comportamiento Dos aplicados del mismo día y causa van al mismo temporal; de otro día, a otro. */
    public function test_unAlbaranPorCausaYDia(): void
    {
        $otro = $this->siembra->articulo('Chuleta', ['iva' => 10]);
        $this->siembra->existenciaRegistrada($otro, 4.0);
        $a = $this->aplicado(-1.0);
        $b = $this->aplicado(2.0, '2026-11-27', $otro);
        $c = $this->aplicado(-1.0, '2026-11-28');

        $this->hojas->documentar([$a, $b, $c], 'proveedor', $this->especial, 'Mermas', $this->usuario, $this->tienda);

        self::assertSame($this->fila($a)['idTemporal'], $this->fila($b)['idTemporal']);
        self::assertNotSame($this->fila($a)['idTemporal'], $this->fila($c)['idTemporal']);
        self::assertCount(2, $this->lineasDelTemporal((int) $this->fila($a)['idTemporal']));
    }

    /** @comportamiento Las líneas del temporal llevan su número de fila, consecutivo, y las de compras no llevan un pedido a 0: así la pantalla del albarán las abre sin avisos. */
    public function test_laLineaDelTemporalLlevaSuNumeroDeFila(): void
    {
        $otro = $this->siembra->articulo('Chuleta', ['iva' => 10]);
        $this->siembra->existenciaRegistrada($otro, 4.0);
        $a = $this->aplicado(-1.0);
        $b = $this->aplicado(2.0, '2026-11-27', $otro);

        $this->hojas->documentar([$a], 'proveedor', $this->especial, 'Mermas', $this->usuario, $this->tienda);
        $this->hojas->documentar([$b], 'proveedor', $this->especial, 'Mermas', $this->usuario, $this->tienda);

        $lineas = $this->lineasDelTemporal((int) $this->fila($a)['idTemporal']);
        self::assertSame($this->fila($a)['idTemporal'], $this->fila($b)['idTemporal']);
        self::assertSame([1, 2], array_column($lineas, 'nfila'), 'Al añadir a un temporal con líneas, sigue la cuenta');
        self::assertArrayNotHasKey('idpedpro', $lineas[0], 'Sin pedido, la línea no lleva uno a 0');
    }

    /** @comportamiento Lo mismo en ventas: la línea del temporal del cliente Especial lleva su número de fila. */
    public function test_laLineaDelTemporalDeVentasLlevaSuNumeroDeFila(): void
    {
        $especial = $this->siembra->cliente('Merma de cliente');
        $this->db->query("UPDATE clientes SET estado = 'Especial' WHERE idClientes = {$especial}");
        $id = $this->aplicado(3.0);

        $this->hojas->documentar([$id], 'cliente', $especial, 'Sobraba', $this->usuario, $this->tienda);

        $temporal = (int) $this->fila($id)['idTemporal'];
        $lineas = json_decode((string) $this->db->query("SELECT Productos FROM albcliltemporales WHERE id = {$temporal}")->fetch_row()[0], true);
        self::assertSame([1], array_column($lineas, 'nfila'));
    }

    /** @comportamiento Con un albarán del Especial ya guardado ese día, se abre su temporal y se le añade la línea. */
    public function test_conUnAlbaranDelDiaSeAbreSuTemporal(): void
    {
        $guardado = $this->siembra->entradaProveedor($this->articulo, 1.0, '2026-11-27', ['idProveedor' => $this->especial, 'coste' => 2.0]);
        $id = $this->aplicado(-2.0);

        $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Faltaba', $this->usuario, $this->tienda);

        $temporal = (int) $this->fila($id)['idTemporal'];
        self::assertSame($guardado, (int) $this->db->query("SELECT Numalbpro FROM albproltemporales WHERE id = {$temporal}")->fetch_row()[0]);
        self::assertCount(2, $this->lineasDelTemporal($temporal));
    }

    /**
     * @comportamiento Abrir el temporal de un albarán guardado del día lo pasa a «Sin Guardar» en compras y a «Sin guardar»
     *   en ventas, como al modificarlo desde su pantalla: si no, la pantalla avisa de que el temporal y su albarán no
     *   cuadran. Primero se comprueba que no está facturado, después se cambia el estado y al final se crea el temporal.
     */
    public function test_abrirElTemporalDeUnAlbaranGuardadoLoPasaASinGuardar(): void
    {
        $compra = $this->siembra->entradaProveedor($this->articulo, 1.0, '2026-11-27', ['idProveedor' => $this->especial, 'coste' => 2.0]);
        $cliente = $this->siembra->cliente('Merma de cliente');
        $this->db->query("UPDATE clientes SET estado = 'Especial' WHERE idClientes = {$cliente}");
        $venta = $this->siembra->ventaAlbaranCliente($this->articulo, 1.0, '2026-11-27', ['idCliente' => $cliente]);
        $deCompra = $this->aplicado(-2.0);
        $deVenta = $this->aplicado(-1.0);

        $this->hojas->documentar([$deCompra], 'proveedor', $this->especial, 'Faltaba', $this->usuario, $this->tienda);
        $this->hojas->documentar([$deVenta], 'cliente', $cliente, 'Faltaba', $this->usuario, $this->tienda);

        self::assertSame('Sin Guardar', $this->db->query("SELECT estado FROM albprot WHERE id = {$compra}")->fetch_row()[0]);
        self::assertSame('Sin guardar', $this->db->query("SELECT estado FROM albclit WHERE id = {$venta}")->fetch_row()[0]);
        $temporalVenta = (int) $this->fila($deVenta)['idTemporal'];
        self::assertSame($venta, (int) $this->db->query("SELECT Numalbcli FROM albcliltemporales WHERE id = {$temporalVenta}")->fetch_row()[0]);
    }

    /** @comportamiento Con el albarán del Especial de ese día ya facturado no se toca: se crea un temporal nuevo, sin albarán, del mismo día. */
    public function test_conElAlbaranDelDiaFacturadoSeCreaOtro(): void
    {
        $facturado = $this->siembra->entradaProveedor($this->articulo, 1.0, '2026-11-27', ['idProveedor' => $this->especial, 'coste' => 2.0]);
        $this->db->query("UPDATE albprot SET estado = 'Facturado' WHERE id = {$facturado}");
        $id = $this->aplicado(-2.0);

        $respuesta = $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Faltaba', $this->usuario, $this->tienda);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $temporal = (int) $this->fila($id)['idTemporal'];
        $fila = $this->db->query("SELECT Numalbpro, DATE(Fecha) FROM albproltemporales WHERE id = {$temporal}")->fetch_row();
        self::assertSame(0, (int) $fila[0], 'No abre el albarán facturado');
        self::assertSame('2026-11-27', $fila[1], 'Con la fecha del conteo');
        self::assertCount(1, $this->lineasDelTemporal($temporal), 'Solo la línea del aplicado, no las del facturado');
        self::assertSame('Facturado', $this->db->query("SELECT estado FROM albprot WHERE id = {$facturado}")->fetch_row()[0]);
    }

    /** @comportamiento Quitar la línea del temporal deja el aplicado abierto y se puede anular; guardar sin ella no lo documenta. */
    public function test_quitarLaLineaDejaElAplicadoComoEstaba(): void
    {
        $id = $this->aplicado(-2.0);
        $this->hojas->documentar([$id], 'proveedor', $this->especial, 'x', $this->usuario, $this->tienda);
        $temporal = (int) $this->fila($id)['idTemporal'];
        $rechazado = $this->hojas->anularAplicado($id, '', 'No', $this->usuario);
        $this->db->query("UPDATE albproltemporales SET Productos = '[]' WHERE id = {$temporal}");
        $anulado = $this->hojas->anularAplicado($id, '', 'Era un error', $this->usuario);

        self::assertFalse($rechazado['ok'] ?? true, 'En un temporal no se anula');
        self::assertTrue($anulado['ok'] ?? false, json_encode($anulado));
        self::assertSame('Anulado', $this->fila($id)['estado']);
        self::assertEquals(12.0, $this->stock());
    }

    /** @comportamiento Un aplicado en un temporal dice cuál es y su enlace; al quitarle la línea, ya no está en ninguno. */
    public function test_elAplicadoDiceEnQueTemporalEsta(): void
    {
        $id = $this->aplicado(-2.0);
        $this->hojas->documentar([$id], 'proveedor', $this->especial, 'x', $this->usuario, $this->tienda);
        $temporal = (int) $this->fila($id)['idTemporal'];

        self::assertSame(
            ['tipo' => 'compras', 'id' => $temporal, 'enlace' => '../mod_compras/albaran.php?tActual=' . $temporal],
            $this->hojas->temporalDelAplicado($id)
        );

        $this->db->query("UPDATE albproltemporales SET Productos = '[]' WHERE id = {$temporal}");
        self::assertNull($this->hojas->temporalDelAplicado($id));
    }

    /** @comportamiento Se rechaza sin cambiar nada: sin texto, causa que no es Especial, consumo interno sin definir, ya documentado o en un temporal. */
    public function test_documentarSeRechazaSinCambiarNada(): void
    {
        $id = $this->aplicado(-2.0);
        $habitual = $this->siembra->proveedor('Habitual');
        $this->db->query("UPDATE proveedores SET estado = 'Activo' WHERE idProveedor = {$habitual}");
        $clienteNormal = $this->siembra->cliente('Cliente normal');
        $this->db->query("UPDATE clientes SET estado = 'Activo' WHERE idClientes = {$clienteNormal}");

        $temporalesAntes = (int) $this->db->query('SELECT COUNT(*) FROM albproltemporales')->fetch_row()[0];
        $casos = [
            'sin texto' => $this->hojas->documentar([$id], 'proveedor', $this->especial, ' ', $this->usuario, $this->tienda),
            'proveedor normal' => $this->hojas->documentar([$id], 'proveedor', $habitual, 'x', $this->usuario, $this->tienda),
            'cliente normal' => $this->hojas->documentar([$id], 'cliente', $clienteNormal, 'x', $this->usuario, $this->tienda),
            'consumo sin definir' => $this->hojas->documentar([$id], 'consumo', 0, 'x', $this->usuario, $this->tienda),
            'sin causa' => $this->hojas->documentar([$id], 'proveedor', 0, 'x', $this->usuario, $this->tienda),
            'sin aplicados' => $this->hojas->documentar([], 'proveedor', $this->especial, 'x', $this->usuario, $this->tienda),
        ];
        foreach ($casos as $nombre => $respuesta) {
            self::assertFalse($respuesta['ok'] ?? true, $nombre);
        }
        self::assertNull($this->fila($id)['idTemporal']);
        self::assertSame($temporalesAntes, (int) $this->db->query('SELECT COUNT(*) FROM albproltemporales')->fetch_row()[0]);
        self::assertEquals(10.0, $this->stock());

        $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Primera', $this->usuario, $this->tienda);
        $otra = $this->hojas->documentar([$id], 'proveedor', $this->especial, 'Otra vez', $this->usuario, $this->tienda);
        self::assertFalse($otra['ok'] ?? true, 'El mismo aplicado en dos temporales');
    }

    /** @comportamiento Un cliente Especial: lo que falta sale con el signo de cliente; el consumo interno, un cliente que no es Especial, va a coste 0. */
    public function test_documentarEnUnClienteEspecialYElConsumoInterno(): void
    {
        $especial = $this->siembra->cliente('Merma de cliente');
        $this->db->query("UPDATE clientes SET estado = 'Especial' WHERE idClientes = {$especial}");
        $sobra = $this->aplicado(3.0);

        $respuesta = $this->hojas->documentar([$sobra], 'cliente', $especial, 'Sobraba', $this->usuario, $this->tienda);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $fila = $this->fila($sobra);
        self::assertSame('V', $fila['tipoTemporal']);
        $lineas = json_decode((string) $this->db->query("SELECT Productos FROM albcliltemporales WHERE id = {$fila['idTemporal']}")->fetch_row()[0], true);
        self::assertEquals(-3.0, $lineas[0]['ncant'], 'Lo que sobra, en un cliente, resta');
        self::assertEquals(3.5, $lineas[0]['pvpSiva']);
        self::assertEquals(10.0, $this->stock());
    }

    /** @comportamiento Lo que no se puede completar no deja nada a medias: si el albarán se guarda con un error, ni el estado ni el stock ni la incidencia cambian. */
    public function test_unGuardadoQueFallaNoDejaNadaAMedias(): void
    {
        $id = $this->aplicado(-2.0);
        $this->hojas->documentar([$id], 'proveedor', $this->especial, 'x', $this->usuario, $this->tienda);
        $temporal = (int) $this->fila($id)['idTemporal'];
        // El temporal sin su línea de conteo y sin más productos: guardar se rechaza
        $this->db->query("UPDATE albproltemporales SET Productos = '[]' WHERE id = {$temporal}");

        // El fallo se apunta en el registro del servidor: aquí, en un fichero aparte
        ini_set('error_log', sys_get_temp_dir() . '/documentar-aplicados.log');
        $errores = $this->guardar($temporal);

        self::assertNotSame([], $errores);
        self::assertSame('Activo', $this->fila($id)['estado']);
        self::assertSame('Abierta', $this->fila($id)['estadoIncidencia']);
        self::assertEquals(10.0, $this->stock());
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM albprot WHERE idProveedor = {$this->especial}")->fetch_row()[0]);
    }

    /** Un temporal de compras de un proveedor normal con una línea de un producto, para guardarlo como un albarán cualquiera. */
    private function temporalNormalCon(int $articulo): int
    {
        $proveedor = $this->siembra->proveedor('Proveedor normal');
        $linea = [['idArticulo' => $articulo, 'cref' => 'x', 'ccodbar' => '', 'cdetalle' => 'Producto', 'ncant' => 1, 'nunidades' => 1, 'ultimoCoste' => 2.0,
            'importe' => 2.0, 'iva' => 10, 'estado' => 'Activo', 'ref_prov' => '', 'idpedpro' => 0]];
        $this->db->query("INSERT INTO albproltemporales (Su_numero, estadoAlbPro, idTienda, idUsuario, Fecha, idProveedor, Productos, Pedidos) VALUES ('', 'Nuevo', {$this->tienda}, {$this->usuario}, '2026-11-30 00:00:00', {$proveedor}, '"
            . $this->db->real_escape_string(json_encode($linea)) . "', '[]')");

        return (int) $this->db->insert_id;
    }

    /** @comportamiento Guardado un albarán con un producto que tiene un aplicado abierto, la lectura lo dice para avisar; sin aplicado, no; el guardado no escribe en la sesión y el stock sigue lo que dice el albarán. */
    public function test_guardarUnAlbaranConUnAplicadoAbiertoAvisa(): void
    {
        $this->aplicado(-2.0);
        $sinAplicado = $this->siembra->articulo('Sin aplicado', ['iva' => 10]);
        $this->siembra->existenciaRegistrada($sinAplicado, 1.0);

        unset($_SESSION['avisoAplicados']);
        $this->guardar($this->temporalNormalCon($sinAplicado));
        $sinAviso = $this->hojas->productosConAplicadosAbiertos([['idArticulo' => $sinAplicado, 'estado' => 'Activo']], $this->tienda);
        $this->guardar($this->temporalNormalCon($this->articulo));
        $conAviso = $this->hojas->productosConAplicadosAbiertos([['idArticulo' => $this->articulo, 'estado' => 'Activo']], $this->tienda);

        self::assertSame('', $sinAviso);
        self::assertStringContainsString('Costilla', $conAviso);
        self::assertArrayNotHasKey('avisoAplicados', $_SESSION, 'Lo apunta la pantalla que guarda, no la clase');
        self::assertEquals(11.0, $this->stock(), 'El albarán suma 1 y el aplicado sigue abierto: el aviso es para anularlo');
    }

    /** @comportamiento La lectura de aplicados abiertos da los nombres de las líneas activas con uno abierto, sin las anuladas, y no escribe en la sesión. */
    public function test_laLecturaDeAplicadosAbiertosNoEscribeEnLaSesion(): void
    {
        $this->aplicado(-2.0);
        unset($_SESSION['avisoAplicados']);

        $activa = $this->hojas->productosConAplicadosAbiertos([(object) ['idArticulo' => $this->articulo, 'estado' => 'Activo']], $this->tienda);
        $anulada = $this->hojas->productosConAplicadosAbiertos([['idArticulo' => $this->articulo, 'estadoLinea' => 'Eliminado']], $this->tienda);
        $vacia = $this->hojas->productosConAplicadosAbiertos([], $this->tienda);

        self::assertStringContainsString('Costilla', $activa);
        self::assertSame('', $anulada);
        self::assertSame('', $vacia);
        self::assertArrayNotHasKey('avisoAplicados', $_SESSION);
    }

    /** @comportamiento En ventas, documentar por el temporal deja el aplicado documentado, quita su ajuste y el stock no se mueve. */
    public function test_documentarPorElTemporalDeVentas(): void
    {
        $especial = $this->siembra->cliente('Merma de cliente');
        $this->db->query("UPDATE clientes SET estado = 'Especial' WHERE idClientes = {$especial}");
        $id = $this->aplicado(3.0);
        $this->hojas->documentar([$id], 'cliente', $especial, 'Sobraba', $this->usuario, $this->tienda);
        $temporal = (int) $this->fila($id)['idTemporal'];
        // El albarán de ventas, al guardarse, resta lo vendido: lo que sobra va como una venta de -3
        $this->db->query("UPDATE articulosStocks SET stockOn = stockOn + 3 WHERE idArticulo = {$this->articulo}");

        $hecho = $this->hojas->documentarPorTemporal('V', $temporal, 777, $this->usuario);

        self::assertTrue($hecho);
        self::assertSame('Documentado', $this->fila($id)['estado']);
        self::assertSame('Resuelta', $this->fila($id)['estadoIncidencia']);
        self::assertEquals(10.0, $this->stock());
    }

    /** @comportamiento En ventas, el paso del albarán va con el origen de ventas: la incidencia nombra y enlaza el albarán de cliente, y el albarán la enseña (TQB/CC-2026-041). */
    public function test_elPasoDelAlbaranDeClienteEnlazaAlAlbaran(): void
    {
        $especial = $this->siembra->cliente('Merma de cliente');
        $this->db->query("UPDATE clientes SET estado = 'Especial' WHERE idClientes = {$especial}");
        $this->db->query("INSERT INTO albclit (Numalbcli, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES (999041, NOW(), {$this->tienda}, {$this->usuario}, {$especial}, 'Guardado', 'Efectivo', 0, 0)");
        $albaran = (int) $this->db->insert_id;
        $id = $this->aplicado(3.0);
        $this->hojas->documentar([$id], 'cliente', $especial, 'Sobraba', $this->usuario, $this->tienda);
        $temporal = (int) $this->fila($id)['idTemporal'];

        self::assertTrue($this->hojas->documentarPorTemporal('V', $temporal, $albaran, $this->usuario));

        $numero = (int) $this->fila($id)['idIncidencia'];
        $paso = $this->db->query("SELECT dedonde, vista, id_documento FROM modulo_incidencia WHERE num_incidencia = {$numero} AND mensaje LIKE 'Documentado en el albarán%'")->fetch_assoc();
        self::assertSame('mod_ventas', $paso['dedonde']);
        $incidencias = new \ClaseIncidencia($this->db);
        $documento = $incidencias->nombreDocumento($paso['dedonde'], $paso['vista'], $paso['id_documento']);
        self::assertStringStartsWith('Albarán de cliente nº 999041', $documento['nombre']);
        self::assertSame('modulos/mod_venta/albaran.php?id=' . $albaran, $documento['enlace']);
        $delAlbaran = $incidencias->incidenciasAdjuntas($albaran, 'mod_ventas', 'albaran');
        self::assertContains($numero, array_map('intval', array_column($delAlbaran, 'num_incidencia')), 'El panel del albarán de cliente la enseña');
    }

    /** @comportamiento Anular tras ventas y compras entre medias deshace solo la diferencia: el stock de hoy menos lo anulado, no el del conteo. */
    public function test_anularConMovimientosEntreMediasDeshaceSoloLaDiferencia(): void
    {
        $id = $this->aplicado(-2.0);
        $this->db->query("UPDATE articulosStocks SET stockOn = stockOn - 4 + 1 WHERE idArticulo = {$this->articulo}");
        $antes = $this->stock();

        $this->hojas->anularAplicado($id, '', 'Era un albarán', $this->usuario);

        self::assertEquals($antes + 2.0, $this->stock());
        self::assertEquals(0.0, $this->hojas->sumaAplicadosAbiertos($this->articulo, $this->tienda));
    }

    /** @comportamiento Un documentado ya no se anula ni se documenta otra vez, y guardar dos veces el mismo temporal no documenta dos veces. */
    public function test_unDocumentadoNoSeAnulaNiSeDocumentaOtraVez(): void
    {
        $id = $this->aplicado(-2.0);
        $this->hojas->documentar([$id], 'proveedor', $this->especial, 'x', $this->usuario, $this->tienda);
        $temporal = (int) $this->fila($id)['idTemporal'];
        $this->guardar($temporal);
        $stock = $this->stock();

        $anular = $this->hojas->anularAplicado($id, '', 'tarde', $this->usuario);
        $otra = $this->hojas->documentar([$id], 'proveedor', $this->especial, 'otra', $this->usuario, $this->tienda);
        $repetido = $this->hojas->documentarPorTemporal('C', $temporal, 1, $this->usuario);

        self::assertFalse($anular['ok'] ?? true);
        self::assertFalse($otra['ok'] ?? true);
        self::assertTrue($repetido);
        self::assertSame('Documentado', $this->fila($id)['estado']);
        self::assertEquals($stock, $this->stock());
    }

    /** @comportamiento Si la incidencia no se puede escribir, no queda nada a medias: ni el aplicado ni el stock cambian (anular, entero). */
    public function test_siFallaLaIncidenciaAnularNoCambiaNada(): void
    {
        $id = $this->aplicado(-2.0);
        ini_set('error_log', sys_get_temp_dir() . '/documentar-aplicados.log');
        // Un número de incidencia que no existe: la anotación no se puede escribir
        $this->db->query("UPDATE stocksRegularizacion SET idIncidencia = 987654321 WHERE id = {$id}");

        $respuesta = $this->hojas->anularAplicado($id, '', 'x', $this->usuario);

        $fila = $this->fila($id);
        self::assertEquals(10.0, $this->stock(), json_encode($respuesta));
        self::assertFalse($respuesta['ok'] ?? true);
        self::assertSame('Activo', $fila['estado']);
        self::assertEquals(0.0, (float) $fila['anulado']);
    }

    /** @comportamiento El consumo interno, con su cliente definido en los parámetros del módulo, documenta a coste 0; si el cliente es Especial, se rechaza. */
    public function test_elConsumoInternoVaACosteCeroConSuClienteDefinido(): void
    {
        $normal = $this->siembra->cliente('Consumo interno');
        $this->db->query("UPDATE clientes SET estado = 'Activo' WHERE idClientes = {$normal}");
        $fichero = sys_get_temp_dir() . '/parametros-consumo-' . bin2hex(random_bytes(3)) . '.xml';
        file_put_contents($fichero, "<parametros><conteo><consumo_interno>{$normal}</consumo_interno></conteo></parametros>");
        $this->hojas->ficheroParametros = $fichero;
        $id = $this->aplicado(-2.0);

        $respuesta = $this->hojas->documentar([$id], 'consumo', 0, 'Comida del personal', $this->usuario, $this->tienda);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $fila = $this->fila($id);
        self::assertSame('V', $fila['tipoTemporal']);
        $lineas = json_decode((string) $this->db->query("SELECT Productos FROM albcliltemporales WHERE id = {$fila['idTemporal']}")->fetch_row()[0], true);
        self::assertEquals(2.0, $lineas[0]['ncant'], 'Lo que falta, en un cliente, sale como una venta');
        self::assertEquals(0.0, $lineas[0]['pvpSiva']);
        self::assertEquals(0.0, $lineas[0]['importe']);
        self::assertEquals(10.0, $this->stock());

        $this->db->query("UPDATE clientes SET estado = 'Especial' WHERE idClientes = {$normal}");
        $otro = $this->aplicado(-1.0, '2026-11-28');
        $rechazado = $this->hojas->documentar([$otro], 'consumo', 0, 'x', $this->usuario, $this->tienda);
        self::assertFalse($rechazado['ok'] ?? true, 'El cliente del consumo interno no puede ser Especial');
        unlink($fichero);
    }
}
