<?php

/**
 * La ficha de un proveedor o de un cliente enseña sus incidencias: las de la ficha y las de todos sus pedidos,
 * albaranes y facturas, una fila por incidencia.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class FichaTerceroIncidenciasIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;

    private int $idUsuario;

    private int $idArticulo;

    private string $marca;

    private int $siguiente = 0;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->siembra = new Siembra($this->db);
        $this->idUsuario = $this->siembra->usuarioPorDefecto();
        $this->marca = 'fic' . bin2hex(random_bytes(3));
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
     * @que-ocurre-hoy La ficha de un proveedor solo enseña las incidencias abiertas desde la ficha: las de sus
     *   albaranes no salen.
     * @que-deberia-ocurrir Las de la ficha y las de sus documentos, una vez cada una; las de otro proveedor, no.
     * @por-que-ocurre La ficha busca las adjuntas de la ficha y nada más.
     * @como-deberia-funcionar Las de la ficha y las de sus documentos, una por número.
     */
    public function test_laFichaDeUnProveedorTieneLasDeSusDocumentos(): void
    {
        $idProveedor = $this->siembra->proveedor('Frutas ' . $this->marca);
        $otro = $this->siembra->proveedor('Otro ' . $this->marca);
        $deLaFicha = $this->incidencia('mod_proveedores', 'proveedor', $idProveedor, 'de la ficha');
        $deUnAlbaran = $this->incidencia('mod_compras', 'albaran', $this->albaran($idProveedor), 'de un albarán');
        $this->anotar($deUnAlbaran, 'mod_proveedores', 'proveedor', $idProveedor);
        $this->incidencia('mod_compras', 'albaran', $this->albaran($otro), 'de otro proveedor');

        $filas = (new \ClaseIncidencia($this->db))->incidenciasDeLaFicha('idProveedor', $idProveedor);

        self::assertSame([$deLaFicha, $deUnAlbaran], array_map('intval', array_column($filas, 'num_incidencia')), 'Una por número, en orden, sin la de otro');
        self::assertSame($this->marca . ' de un albarán', $filas[1]['mensaje'], 'De qué va: su primera anotación');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy La ficha de un cliente solo enseña las incidencias abiertas desde la ficha.
     * @que-deberia-ocurrir También las de sus albaranes.
     * @por-que-ocurre La ficha busca las adjuntas de la ficha y nada más.
     * @como-deberia-funcionar Las de la ficha y las de sus documentos, una por número.
     */
    public function test_laFichaDeUnClienteTieneLasDeSusDocumentos(): void
    {
        $idCliente = $this->siembra->cliente('Cliente ' . $this->marca);
        $deLaFicha = $this->incidencia('mod_clientes', 'cliente', $idCliente, 'de la ficha');
        $albaran = $this->siembra->ventaAlbaranCliente($this->idArticulo, 1, '2026-11-30', ['idCliente' => $idCliente]);
        $deUnAlbaran = $this->incidencia('mod_ventas', 'albaran', $albaran, 'de un albarán');

        $filas = (new \ClaseIncidencia($this->db))->incidenciasDeLaFicha('idCliente', $idCliente);

        self::assertSame([$deLaFicha, $deUnAlbaran], array_map('intval', array_column($filas, 'num_incidencia')));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_proveedor/proveedor.php
     * @codigo-afectado modulos/mod_cliente/cliente.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy La tabla de incidencias de las fichas no enseña las de sus documentos.
     * @que-deberia-ocurrir Que las enseñe.
     * @por-que-ocurre Las fichas piden las adjuntas de la ficha.
     * @como-deberia-funcionar Las fichas piden las de la ficha y sus documentos.
     */
    public function test_lasPantallasDeLasFichasEnsenanLasDeSusDocumentos(): void
    {
        // Unos que ya están en la base: la pantalla se pinta en otro proceso, que no ve lo sembrado en esta transacción
        $idProveedor = (int) $this->db->query('SELECT MIN(idProveedor) FROM proveedores')->fetch_row()[0];
        $idCliente = $this->siembra->clientePorDefecto();
        $preparacion = [
            "INSERT INTO albprot (Numalbpro, Su_numero, Fecha, idTienda, idUsuario, idProveedor, estado, formaPago, entregado, total_siniva, total) VALUES (999001, '', NOW(), 1, {$this->idUsuario}, $idProveedor, 'Guardado', 'Efectivo', 0, 0, 0)",
            'SET @albaranProveedor = LAST_INSERT_ID()',
            "INSERT INTO albclit (Numalbcli, Fecha, idTienda, idUsuario, idCliente, estado, formaPago, entregado, total) VALUES (999001, NOW(), 1, {$this->idUsuario}, $idCliente, 'Guardado', 'Efectivo', 0, 0)",
            'SET @albaranCliente = LAST_INSERT_ID()',
            ...$this->incidenciaSql('mod_compras', 'albaran', '@albaranProveedor', 'del albarán del proveedor'),
            ...$this->incidenciaSql('mod_ventas', 'albaran', '@albaranCliente', 'del albarán del cliente'),
        ];

        $proveedor = $this->pintar('mod_proveedor', 'proveedor.php', ['id' => (string) $idProveedor], $preparacion);
        $cliente = $this->pintar('mod_cliente', 'cliente.php', ['id' => (string) $idCliente], $preparacion);

        self::assertStringContainsString($this->marca . ' del albarán del proveedor', $proveedor);
        self::assertStringNotContainsString($this->marca . ' del albarán del cliente', $proveedor);
        self::assertStringContainsString($this->marca . ' del albarán del cliente', $cliente);
    }

    private function albaran(int $idProveedor): int
    {
        return $this->siembra->entradaProveedor($this->idArticulo, 1, '2026-11-30', ['idProveedor' => $idProveedor]);
    }

    /** Una incidencia abierta desde un documento, creada por el usuario de pruebas; devuelve su número. */
    private function incidencia(string $origen, string $vista, int $id, string $mensaje): int
    {
        $alta = (new \ClaseIncidencia($this->db))->addIncidencia($origen, '{"vista":"' . $vista . '","idReal":"' . $id . '"}', $this->marca . ' ' . $mensaje, '0', 0, true);

        return (int) $this->db->query('SELECT num_incidencia FROM modulo_incidencia WHERE id = ' . (int) $alta['id'])->fetch_row()[0];
    }

    /** Añade a la incidencia otro documento. */
    private function anotar(int $numero, string $origen, string $vista, int $id): void
    {
        (new \ClaseIncidencia($this->db))->addIncidencia($origen, '{"vista":"' . $vista . '","idReal":"' . $id . '"}', $this->marca . ' otro documento', '0', $numero);
    }

    /**
     * Una incidencia desde un documento, en sentencias para la pantalla; el documento, por su variable.
     *
     * @return list<string>
     */
    private function incidenciaSql(string $origen, string $vista, string $documento, string $mensaje): array
    {
        $this->siguiente++;

        return [
            'SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1',
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, 'Abierta', {$this->idUsuario}, {$this->idUsuario}, NOW(), '$origen', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado, vista, id_documento) VALUES (@num, NOW(), {$this->idUsuario}, '$origen', '{$this->marca} $mensaje', CONCAT('{\"vista\":\"$vista\",\"idReal\":\"', $documento, '\"}'), 'Abierta', {$this->idUsuario}, '$vista', $documento)",
        ];
    }

    /**
     * Pinta una ficha con la sesión del usuario de pruebas y sus permisos, en una transacción que no se confirma.
     *
     * @param array<string,string> $direccion
     * @param list<string> $preparacion
     */
    private function pintar(string $modulo, string $pantalla, array $direccion, array $preparacion): string
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => 1, 'razonsocial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $ruta = '/TPVFox/modulos/' . $modulo . '/' . $pantalla;
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export($ruta, true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/' . $modulo, true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo IN (\'mod_incidencias\', \'mod_cliente\', \'mod_proveedor\')");'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $_GET = ' . var_export($direccion, true) . ';'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include ' . var_export($pantalla, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'ficha');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        unlink($errores);

        return implode("\n", $salida);
    }
}
