<?php

/**
 * Las incidencias pasan de documento a documento: un albarán enseña las de sus pedidos, y una factura las de sus
 * albaranes y las de los pedidos de esos albaranes. En compras y en ventas.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class DeDocumentoADocumentoIncidenciasIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;

    private int $idUsuario;

    private int $idArticulo;

    private string $marca;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->siembra = new Siembra($this->db);
        $this->idUsuario = $this->siembra->usuarioPorDefecto();
        $this->marca = 'dad' . bin2hex(random_bytes(3));
        $this->idArticulo = $this->siembra->articulo('Kiwi ' . $this->marca);
        $this->sesionOriginal = $_SESSION ?? null;
        $_SESSION = ['usuarioTpv' => ['id' => $this->idUsuario, 'nombre' => 'Persona de pruebas']];
    }

    protected function tearDown(): void
    {
        if ($this->sesionOriginal === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sesionOriginal;
        }
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy El albarán que recibe un pedido no enseña las incidencias del pedido, ni la factura las de su
     *   albarán.
     * @que-deberia-ocurrir El albarán, las suyas y las de su pedido; la factura, las suyas, las del albarán y las del
     *   pedido; el pedido, solo las suyas.
     * @por-que-ocurre Cada documento busca las incidencias que se abrieron desde él.
     * @como-deberia-funcionar Siguiendo los enlaces que TPVFox guarda al recibir y al facturar.
     */
    public function test_enVentasPasanDelPedidoAlAlbaranYALaFactura(): void
    {
        $idCliente = $this->siembra->cliente('Cliente ' . $this->marca);
        $pedido = $this->siembra->pedidoVentaCliente($this->idArticulo, 1, '2026-11-30', ['idCliente' => $idCliente]);
        $albaran = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1, '2026-11-30', ['idCliente' => $idCliente]);
        $this->siembra->adjuntarPedidoAAlbaran($albaran, $pedido);
        $factura = $this->siembra->facturarAlbaranCliente($albaran);
        $delPedido = $this->incidencia('mod_ventas', 'pedido', $pedido);
        $delAlbaran = $this->incidencia('mod_ventas', 'albaran', $albaran);
        $deLaFactura = $this->incidencia('mod_ventas', 'factura', $factura);

        self::assertSame([$delPedido], $this->numeros('mod_ventas', 'pedido', $pedido), 'El pedido, solo las suyas');
        self::assertSame([$delPedido, $delAlbaran], $this->numeros('mod_ventas', 'albaran', $albaran), 'El albarán, también las de su pedido');
        self::assertSame([$delPedido, $delAlbaran, $deLaFactura], $this->numeros('mod_ventas', 'factura', $factura), 'La factura, las de su albarán y su pedido');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy En compras, igual: el albarán no enseña las del pedido, ni la factura las del albarán.
     * @que-deberia-ocurrir Que las enseñen.
     * @por-que-ocurre Cada documento busca las incidencias que se abrieron desde él.
     * @como-deberia-funcionar Siguiendo los enlaces que TPVFox guarda al recibir y al facturar.
     */
    public function test_enComprasPasanDelPedidoAlAlbaranYALaFactura(): void
    {
        $idProveedor = $this->siembra->proveedor('Frutas ' . $this->marca);
        $albaran = $this->siembra->entradaProveedor($this->idArticulo, 1, '2026-11-30', ['idProveedor' => $idProveedor]);
        $pedido = $this->pedidoProveedor($idProveedor, $albaran);
        $factura = $this->siembra->facturarAlbaranProveedor($albaran);
        $delPedido = $this->incidencia('mod_compras', 'pedido', $pedido);
        $delAlbaran = $this->incidencia('mod_compras', 'albaran', $albaran);

        self::assertSame([$delPedido, $delAlbaran], $this->numeros('mod_compras', 'albaran', $albaran));
        self::assertSame([$delPedido, $delAlbaran], $this->numeros('mod_compras', 'factura', $factura));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.php
     * @codigo-afectado modulos/mod_venta/funciones.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy El botón de «Incidencias adjuntas» de un albarán no sale si solo tiene las de su pedido.
     * @que-deberia-ocurrir Que las cuente.
     * @por-que-ocurre `incidenciasAdjuntas()` de cada módulo pide las del documento.
     * @como-deberia-funcionar Las del documento y las de sus anteriores.
     */
    public function test_elBotonDeComprasYDeVentasCuentaLasDelPedido(): void
    {
        $idProveedor = (int) $this->db->query('SELECT MIN(idProveedor) FROM proveedores')->fetch_row()[0];
        $idCliente = $this->siembra->clientePorDefecto();
        $preparacion = [
            "INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva) VALUES (999002, 0, NOW(), 1, {$this->idUsuario}, $idProveedor, 'Guardado', 0)",
            'SET @pedidoCompra = LAST_INSERT_ID()',
            "INSERT INTO albprot (Numalbpro, Su_numero, Fecha, idTienda, idUsuario, idProveedor, estado, formaPago, entregado, total_siniva, total) VALUES (999002, '', NOW(), 1, {$this->idUsuario}, $idProveedor, 'Guardado', 'Efectivo', 0, 0, 0)",
            'SET @albaranCompra = LAST_INSERT_ID()',
            'INSERT INTO pedproAlb (idAlbaran, numAlbaran, idPedido, numPedido) VALUES (@albaranCompra, 999002, @pedidoCompra, 999002)',
            "INSERT INTO pedclit (Numpedcli, Numtemp_pedcli, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES (999002, 0, NOW(), 1, {$this->idUsuario}, $idCliente, 'Guardado', 'Efectivo', 0, 0)",
            'SET @pedidoVenta = LAST_INSERT_ID()',
            "INSERT INTO albclit (Numalbcli, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES (999002, NOW(), 1, {$this->idUsuario}, $idCliente, 'Guardado', 'Efectivo', 0, 0)",
            'SET @albaranVenta = LAST_INSERT_ID()',
            'INSERT INTO pedcliAlb (idAlbaran, numAlbaran, idPedido, numPedido) VALUES (@albaranVenta, 999002, @pedidoVenta, 999002)',
            ...$this->incidenciaSql('mod_compras', 'pedido', '@pedidoCompra'),
            ...$this->incidenciaSql('mod_ventas', 'pedido', '@pedidoVenta'),
        ];

        self::assertSame(1, $this->cuantasEnElBoton('mod_compras', '@albaranCompra', $preparacion), 'Compras');
        self::assertSame(1, $this->cuantasEnElBoton('mod_venta', '@albaranVenta', $preparacion), 'Ventas');
    }

    /** Un pedido a proveedor recibido en el albarán, como lo deja TPVFox; devuelve su identificador. */
    private function pedidoProveedor(int $idProveedor, int $albaran): int
    {
        $this->db->query("INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva) VALUES (999003, 0, NOW(), 1, {$this->idUsuario}, $idProveedor, 'Guardado', 0)");
        $pedido = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO pedproAlb (idAlbaran, numAlbaran, idPedido, numPedido) VALUES ($albaran, 0, $pedido, 999003)");

        return $pedido;
    }

    /** Una incidencia abierta desde un documento; devuelve su número. */
    private function incidencia(string $origen, string $vista, int $id): int
    {
        $alta = (new \ClaseIncidencia($this->db))->addIncidencia($origen, '{"vista":"' . $vista . '","idReal":"' . $id . '"}', $this->marca . ' ' . $vista, '0', 0, true);

        return (int) $this->db->query('SELECT num_incidencia FROM modulo_incidencia WHERE id = ' . (int) $alta['id'])->fetch_row()[0];
    }

    /** @return list<int> Los números de las incidencias de un documento, en orden */
    private function numeros(string $origen, string $vista, int $id): array
    {
        $numeros = array_values(array_unique(array_map('intval', array_column((new \ClaseIncidencia($this->db))->incidenciasDelDocumento($id, $origen, $vista), 'num_incidencia'))));
        sort($numeros);

        return $numeros;
    }

    /**
     * Una incidencia desde un documento, en sentencias para otro proceso; el documento, por su variable.
     *
     * @return list<string>
     */
    private function incidenciaSql(string $origen, string $vista, string $documento): array
    {
        return [
            'SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1',
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, 'Abierta', {$this->idUsuario}, {$this->idUsuario}, NOW(), '$origen', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado, vista, id_documento) VALUES (@num, NOW(), {$this->idUsuario}, '$origen', '{$this->marca} $vista', CONCAT('{\"vista\":\"$vista\",\"idReal\":\"', $documento, '\"}'), 'Abierta', {$this->idUsuario}, '$vista', $documento)",
        ];
    }

    /**
     * Cuántas incidencias cuenta el botón de «Incidencias adjuntas» de un albarán, con la función del módulo, en otro
     * proceso —las de compras y las de ventas se llaman igual— y en una transacción que no se confirma.
     *
     * @param list<string> $preparacion
     */
    private function cuantasEnElBoton(string $modulo, string $albaran, array $preparacion): int
    {
        $origen = $modulo === 'mod_compras' ? 'mod_compras' : 'mod_ventas';
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => 1, 'razonsocial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/' . $modulo . '/albaran.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/' . $modulo, true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' include_once "./funciones.php";'
            . ' $id = (int) $BDTpv->query("SELECT ' . $albaran . '")->fetch_row()[0];'
            . ' $respuesta = incidenciasAdjuntas($id, "' . $origen . '", $BDTpv, "albaran");'
            . ' echo "CUANTAS=" . count(isset($respuesta["datos"]) ? $respuesta["datos"] : array());';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);
        preg_match('/CUANTAS=(\d+)/', implode("\n", $salida), $encontrado);

        return isset($encontrado[1]) ? (int) $encontrado[1] : -1;
    }
}
