<?php

/**
 * Una incidencia se termina en el documento que la cierra: desde él se añade a ella y se puede resolver. «Añadir a»
 * pone primero las del mismo proveedor o cliente que el documento.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class TerminarDesdeDocumentoIncidenciasIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;

    private int $idProveedor;

    private int $idArticulo;

    private string $marca;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->siembra = new Siembra($this->db);
        $this->marca = 'ter' . bin2hex(random_bytes(3));
        $this->idProveedor = $this->siembra->proveedor('Frutas ' . $this->marca);
        $this->idArticulo = $this->siembra->articulo('Kiwi ' . $this->marca);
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
     * @que-ocurre-hoy Desde un documento, el estado es un texto fijo: al añadir a una incidencia no se puede
     *   resolver, y hay que ir después a su ficha.
     * @que-deberia-ocurrir Un desplegable, fijo en Abierta mientras se crea una nueva, que se activa al elegir una.
     * @por-que-ocurre La ventana solo ofrece el estado al responder desde la ficha.
     * @como-deberia-funcionar Desde un documento, el desplegable desactivado con Abierta.
     */
    public function test_laVentanaDeUnDocumentoTieneElEstadoEnUnDesplegableFijoEnAbierta(): void
    {
        $albaran = $this->albaran($this->idProveedor);

        $html = $this->ventana($albaran);

        self::assertStringContainsString('<select name="inci_estado" id="inci_estado" disabled><option value=0 selected>Abierta</option><option value=1>Resuelta</option><option value=2>En espera</option></select>', $html);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy La orden de guardar ya acepta el estado de una respuesta: no cambia.
     * @que-deberia-ocurrir Añadir el documento a una incidencia con «Resuelta» la deja resuelta, con el documento.
     * @por-que-ocurre —
     * @como-deberia-funcionar La respuesta lleva su estado y su documento.
     */
    public function test_alAnadirElDocumentoSePuedeResolver(): void
    {
        $incidencias = new \ClaseIncidencia($this->db);
        $numero = $this->incidencia('mod_incidencia', '{}', 'sin documento');
        $albaran = $this->albaran($this->idProveedor);

        $incidencias->guardarDesde('mod_compras', ['numIncidencia' => (string) $numero, 'dedonde' => 'albaran', 'datos' => '{"vista":"albaran","idReal":"' . $albaran . '"}', 'estado' => '1', 'mensaje' => $this->marca . ' llegó'], $this->permisos());

        self::assertSame('Resuelta', $incidencias->cabecera($numero)['estado']);
        self::assertContains((string) $numero, array_map('strval', array_column($incidencias->incidenciasAdjuntas($albaran, 'mod_compras', 'albaran'), 'num_incidencia')), 'Con el documento');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy La clase no sabe de qué proveedor o cliente es un documento.
     * @que-deberia-ocurrir Saberlo: el proveedor de un albarán de compra, el cliente de uno de venta, el de una ficha.
     * @por-que-ocurre La lista de documentos solo se usaba para nombrarlos.
     * @como-deberia-funcionar Leer la columna que lo enlaza por la clave del documento.
     */
    public function test_elTerceroDeUnDocumento(): void
    {
        $idCliente = $this->siembra->cliente('Cliente ' . $this->marca);
        $deCompra = $this->albaran($this->idProveedor);
        $deVenta = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1, '2026-11-30', ['idCliente' => $idCliente]);
        $incidencias = new \ClaseIncidencia($this->db);

        self::assertSame(['idProveedor', $this->idProveedor], $incidencias->terceroDe('mod_compras', 'albaran', $deCompra));
        self::assertSame(['idCliente', $idCliente], $incidencias->terceroDe('mod_ventas', 'albaran', $deVenta));
        self::assertSame(['idProveedor', $this->idProveedor], $incidencias->terceroDe('mod_proveedores', 'proveedor', $this->idProveedor));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy «Añadir a» ofrece las abiertas por número: las del proveedor del documento salen mezcladas con
     *   las demás.
     * @que-deberia-ocurrir Primero, en su grupo, las de ese proveedor —por cualquiera de sus documentos o por su
     *   ficha—; después, en «Otras», las demás.
     * @por-que-ocurre La lista no mira el documento desde el que se abre.
     * @como-deberia-funcionar Las incidencias del tercero del documento, en su grupo.
     */
    public function test_anadirAPonePrimeroLasDeSuProveedor(): void
    {
        $otroProveedor = $this->siembra->proveedor('Otro ' . $this->marca);
        $porAlbaran = $this->incidencia('mod_compras', '{"vista":"albaran","idReal":"' . $this->albaran($this->idProveedor) . '"}', 'por un albarán suyo');
        $porFicha = $this->incidencia('mod_proveedores', '{"vista":"proveedor","idReal":"' . $this->idProveedor . '"}', 'por su ficha');
        $deOtro = $this->incidencia('mod_compras', '{"vista":"albaran","idReal":"' . $this->albaran($otroProveedor) . '"}', 'de otro proveedor');
        $sinDocumento = $this->incidencia('mod_incidencia', '{}', 'sin documento');

        $html = $this->ventana($this->albaran($this->idProveedor));

        self::assertMatchesRegularExpression('#<optgroup label="De este proveedor">(?:(?!</optgroup>).)*value="' . $porFicha . '"(?:(?!</optgroup>).)*value="' . $porAlbaran . '"(?:(?!</optgroup>).)*</optgroup>#s', $html, 'Las suyas, en su grupo y las más recientes primero');
        self::assertMatchesRegularExpression('#<optgroup label="Otras">(?:(?!</optgroup>).)*value="' . $sinDocumento . '"(?:(?!</optgroup>).)*value="' . $deOtro . '"#s', $html, 'Las demás, en Otras');
        self::assertLessThan(strpos($html, '<optgroup label="Otras">'), strpos($html, '<optgroup label="De este proveedor">'), 'Su grupo, primero');
    }

    private function albaran(int $idProveedor): int
    {
        return $this->siembra->entradaProveedor($this->idArticulo, 1, '2026-11-30', ['idProveedor' => $idProveedor]);
    }

    /** Una incidencia abierta, creada por el usuario de pruebas; devuelve su número. */
    private function incidencia(string $origen, string $datos, string $mensaje): int
    {
        $alta = (new \ClaseIncidencia($this->db))->addIncidencia($origen, $datos, $this->marca . ' ' . $mensaje, '0', 0, true);

        return (int) $this->db->query('SELECT num_incidencia FROM modulo_incidencia WHERE id = ' . (int) $alta['id'])->fetch_row()[0];
    }

    private function ventana(int $albaran): string
    {
        return (string) ((new \ClaseIncidencia($this->db))->abrirDesde('mod_compras', ['dedonde' => 'albaran', 'idReal' => (string) $albaran], $this->permisos())['html'] ?? '');
    }

    /** Un permiso que concede las acciones que la ventana consulta, sin VerTodas. */
    private function permisos(): object
    {
        return new class {
            public function getAccion($accion, $vista = []): int
            {
                return $accion === 'VerTodas' ? 0 : 1;
            }
        };
    }
}
