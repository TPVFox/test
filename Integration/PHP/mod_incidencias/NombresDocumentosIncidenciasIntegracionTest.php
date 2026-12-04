<?php

/**
 * Los documentos de una incidencia se nombran con lo que el usuario reconoce: un pedido, un albarán o una factura, con
 * su número y su proveedor o cliente; la ficha de un proveedor o de un cliente, con su nombre.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class NombresDocumentosIncidenciasIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;

    private int $idProveedor;

    private int $idCliente;

    private int $idArticulo;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->siembra = new Siembra($this->db);
        $marca = bin2hex(random_bytes(3));
        $this->idProveedor = $this->siembra->proveedor('Frutas ' . $marca);
        $this->idCliente = $this->siembra->cliente('Cliente ' . $marca);
        $this->idArticulo = $this->siembra->articulo('Kiwi ' . $marca);
        $this->sesionOriginal = $_SESSION ?? null;
        $_SESSION = ['usuarioTpv' => ['id' => $this->siembra->usuarioPorDefecto(), 'nombre' => 'Persona de pruebas']];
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
     * @que-ocurre-hoy Un albarán o una factura de proveedor se nombra con su identificador interno: «Albarán de
     *   proveedor nº 12», que no es su número y no dice de qué proveedor es.
     * @que-deberia-ocurrir Su número y su proveedor: «Albarán de proveedor nº 145 — Frutas López».
     * @por-que-ocurre La lista de documentos solo sabe el nombre de la clase de documento y su enlace.
     * @como-deberia-funcionar Leer el número y el proveedor del documento por su clave.
     */
    public function test_unDocumentoDeCompraSeNombraConSuNumeroYSuProveedor(): void
    {
        $albaran = $this->siembra->entradaProveedor($this->idArticulo, 1, '2026-11-30', ['idProveedor' => $this->idProveedor]);
        $factura = $this->siembra->facturarAlbaranProveedor($albaran);
        $proveedor = $this->nombreProveedor();

        self::assertSame('Albarán de proveedor nº ' . $this->numero('albprot', 'Numalbpro', $albaran) . ' — ' . $proveedor, $this->nombre('mod_compras', 'albaran', $albaran));
        self::assertSame('Factura de proveedor nº ' . $this->numero('facprot', 'Numfacpro', $factura) . ' — ' . $proveedor, $this->nombre('mod_compras', 'factura', $factura));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy Un pedido, un albarán o una factura de cliente se nombra con su identificador interno.
     * @que-deberia-ocurrir Su número y su cliente.
     * @por-que-ocurre La lista de documentos solo sabe el nombre de la clase de documento y su enlace.
     * @como-deberia-funcionar Leer el número y el cliente del documento por su clave.
     */
    public function test_unDocumentoDeVentaSeNombraConSuNumeroYSuCliente(): void
    {
        $pedido = $this->siembra->pedidoVentaCliente($this->idArticulo, 1, '2026-11-30', ['idCliente' => $this->idCliente]);
        $albaran = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1, '2026-11-30', ['idCliente' => $this->idCliente]);
        $factura = $this->siembra->facturarAlbaranCliente($albaran);
        $cliente = $this->db->query("SELECT Nombre FROM clientes WHERE idClientes = {$this->idCliente}")->fetch_row()[0];

        self::assertSame('Pedido de cliente nº ' . $this->numero('pedclit', 'Numpedcli', $pedido) . ' — ' . $cliente, $this->nombre('mod_ventas', 'pedido', $pedido));
        self::assertSame('Albarán de cliente nº ' . $this->numero('albclit', 'Numalbcli', $albaran) . ' — ' . $cliente, $this->nombre('mod_ventas', 'albaran', $albaran));
        self::assertSame('Factura de cliente nº ' . $this->numero('facclit', 'Numfaccli', $factura) . ' — ' . $cliente, $this->nombre('mod_ventas', 'factura', $factura));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy La ficha de un proveedor o de un cliente se nombra «Proveedor nº 5».
     * @que-deberia-ocurrir Con su nombre: «Proveedor Frutas López».
     * @por-que-ocurre La lista de documentos solo sabe el nombre de la clase de documento y su enlace.
     * @como-deberia-funcionar Leer su nombre por su clave.
     */
    public function test_laFichaDeUnProveedorODeUnClienteSeNombraConSuNombre(): void
    {
        $cliente = $this->db->query("SELECT Nombre FROM clientes WHERE idClientes = {$this->idCliente}")->fetch_row()[0];

        self::assertSame('Proveedor ' . $this->nombreProveedor(), $this->nombre('mod_proveedores', 'proveedor', $this->idProveedor));
        self::assertSame('Cliente ' . $cliente, $this->nombre('mod_clientes', 'cliente', $this->idCliente));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy La ventana y la lista de documentos de una incidencia —la del listado y la ficha— dicen el
     *   identificador interno.
     * @que-deberia-ocurrir Las dos, el mismo nombre, con su enlace de siempre.
     * @por-que-ocurre Las dos usan el nombre de la lista de documentos.
     * @como-deberia-funcionar Las dos, por `nombreDocumento()`.
     */
    public function test_laVentanaYLosDocumentosDeLaIncidenciaDicenElMismoNombre(): void
    {
        $albaran = $this->siembra->entradaProveedor($this->idArticulo, 1, '2026-11-30', ['idProveedor' => $this->idProveedor]);
        $esperado = 'Albarán de proveedor nº ' . $this->numero('albprot', 'Numalbpro', $albaran) . ' — ' . $this->nombreProveedor();
        $incidencias = new \ClaseIncidencia($this->db);

        $ventana = (string) ($incidencias->abrirDesde('mod_compras', ['dedonde' => 'albaran', 'idReal' => (string) $albaran], $this->permisos())['html'] ?? '');
        $alta = $incidencias->addIncidencia('mod_compras', '{"vista":"albaran","idReal":"' . $albaran . '"}', 'nombres', '0', 0, true);
        $numero = (int) $this->db->query('SELECT num_incidencia FROM modulo_incidencia WHERE id = ' . (int) $alta['id'])->fetch_row()[0];

        self::assertStringContainsString('<label>Documento:</label> ' . htmlspecialchars($esperado, ENT_QUOTES), $ventana);
        self::assertSame([['nombre' => $esperado, 'enlace' => 'modulos/mod_compras/albaran.php?id=' . $albaran]], $incidencias->documentosDe($numero));
    }

    private function nombre(string $origen, string $vista, int $id): string
    {
        return (new \ClaseIncidencia($this->db))->nombreDocumento($origen, $vista, $id)['nombre'];
    }

    private function numero(string $tabla, string $columna, int $id): string
    {
        return (string) $this->db->query("SELECT $columna FROM $tabla WHERE id = $id")->fetch_row()[0];
    }

    /**
     * @comportamiento Los documentos del stock se nombran con lo que se reconoce: un producto, con su nombre, y una hoja
     *   de conteo, con su número; los dos con su enlace y sin proveedor ni cliente.
     */
    public function test_elProductoYLaHojaDeConteoSeNombranConSuNombreYSuNumero(): void
    {
        $nombre = (string) $this->db->query("SELECT articulo_name FROM articulos WHERE idArticulo = {$this->idArticulo}")->fetch_row()[0];
        $this->db->query("INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES (NOW(), {$this->siembra->tiendaPorDefecto()}, {$this->siembra->usuarioPorDefecto()}, 'A mano', 'En creación')");
        $hoja = (int) $this->db->insert_id;
        $incidencia = new \ClaseIncidencia($this->db);

        self::assertSame('Producto ' . $nombre, $incidencia->nombreDocumento('mod_producto', 'producto', $this->idArticulo)['nombre']);
        self::assertSame('modulos/mod_producto/producto.php?id=' . $this->idArticulo, $incidencia->nombreDocumento('mod_producto', 'producto', $this->idArticulo)['enlace']);
        self::assertSame('Hoja de conteo nº ' . $hoja, $incidencia->nombreDocumento('mod_producto', 'hoja', $hoja)['nombre']);
        self::assertSame('modulos/mod_producto/hojaConteo.php?id=' . $hoja, $incidencia->nombreDocumento('mod_producto', 'hoja', $hoja)['enlace']);
        self::assertSame([], $incidencia->terceroDe('mod_producto', 'producto', $this->idArticulo));
    }

    private function nombreProveedor(): string
    {
        return (string) $this->db->query("SELECT COALESCE(NULLIF(nombrecomercial, ''), razonsocial) FROM proveedores WHERE idProveedor = {$this->idProveedor}")->fetch_row()[0];
    }

    /** Un permiso que concede las acciones que la ventana consulta. */
    private function permisos(): object
    {
        return new class {
            public function getAccion($accion, $vista = []): int
            {
                return 1;
            }
        };
    }
}
