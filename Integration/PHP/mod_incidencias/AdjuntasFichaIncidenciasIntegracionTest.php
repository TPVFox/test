<?php

/**
 * Las incidencias de la ficha de un proveedor o de un cliente se ven como las de un documento: el botón «Incidencias
 * Adjuntas», que sale con alguna, abre la ventana con las de la ficha y las de sus documentos.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class AdjuntasFichaIncidenciasIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private int $idProveedor;

    private int $idCliente;

    private string $marca;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        // Unos que ya están en la base: las pantallas y las órdenes corren en otro proceso
        $this->idProveedor = (int) $this->db->query('SELECT MIN(idProveedor) FROM proveedores')->fetch_row()[0];
        $this->idCliente = $siembra->clientePorDefecto();
        $this->marca = 'adj' . bin2hex(random_bytes(3));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_proveedor/proveedor.php
     * @codigo-afectado modulos/mod_cliente/cliente.php
     *
     * @group defecto
     * @group documentos
     * @group bajo
     *
     * @que-ocurre-hoy Las fichas enseñan sus incidencias con un botón propio que despliega la tabla.
     * @que-deberia-ocurrir El botón «Incidencias Adjuntas» de los documentos, con su llamada; sin incidencias, sin él.
     * @por-que-ocurre Las fichas pintan su propio bloque.
     * @como-deberia-funcionar Como los documentos de compras y ventas.
     */
    public function test_lasFichasTienenElBotonDeIncidenciasAdjuntas(): void
    {
        $conIncidencias = $this->preparacion();
        $sinIncidencias = ["DELETE FROM modulo_incidencia WHERE dedonde IN ('mod_proveedores', 'mod_clientes')", "DELETE FROM modulo_incidencia WHERE dedonde IN ('mod_compras', 'mod_ventas')"];

        $proveedor = $this->ejecutar('mod_proveedor', 'proveedor.php', ['id' => (string) $this->idProveedor], [], $conIncidencias);
        $cliente = $this->ejecutar('mod_cliente', 'cliente.php', ['id' => (string) $this->idCliente], [], $conIncidencias);
        $vacio = $this->ejecutar('mod_proveedor', 'proveedor.php', ['id' => (string) $this->idProveedor], [], $sinIncidencias);

        self::assertStringContainsString('onclick="abrirIncidenciasAdjuntas(' . $this->idProveedor . " ,'mod_proveedores', 'proveedor')\" value=\"Incidencias Adjuntas \"", $proveedor);
        self::assertStringContainsString('onclick="abrirIncidenciasAdjuntas(' . $this->idCliente . " ,'mod_clientes', 'cliente')\" value=\"Incidencias Adjuntas \"", $cliente);
        self::assertStringNotContainsString($this->marca, $proveedor, 'Las incidencias van en la ventana, no en la página');
        self::assertStringNotContainsString('value="Incidencias Adjuntas "', $vacio, 'Sin incidencias, sin botón');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     * @codigo-afectado modulos/mod_cliente/tareas.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy Las tareas de proveedor y de cliente no tienen la orden de la ventana de incidencias adjuntas.
     * @que-deberia-ocurrir Que la tengan, con las de la ficha y las de sus documentos, sin las de otra ficha.
     * @por-que-ocurre Solo compras y ventas la tienen.
     * @como-deberia-funcionar La orden `abrirIncidenciasAdjuntas`, con las incidencias de la ficha.
     */
    public function test_laOrdenDeLaVentanaEnsenaLasDeLaFicha(): void
    {
        $preparacion = $this->preparacion();

        $proveedor = json_decode($this->ejecutar('mod_proveedor', 'tareas.php', [], ['pulsado' => 'abrirIncidenciasAdjuntas', 'id' => (string) $this->idProveedor, 'modulo' => 'mod_proveedores', 'dedonde' => 'proveedor'], $preparacion), true);
        $cliente = json_decode($this->ejecutar('mod_cliente', 'tareas.php', [], ['pulsado' => 'abrirIncidenciasAdjuntas', 'id' => (string) $this->idCliente, 'modulo' => 'mod_clientes', 'dedonde' => 'cliente'], $preparacion), true);

        self::assertStringContainsString($this->marca . ' del proveedor', (string) ($proveedor['html'] ?? ''));
        self::assertStringNotContainsString($this->marca . ' del cliente', (string) ($proveedor['html'] ?? ''));
        self::assertStringContainsString($this->marca . ' del cliente', (string) ($cliente['html'] ?? ''));
    }

    /** @return list<string> Una incidencia de la ficha del proveedor y otra de la del cliente */
    private function preparacion(): array
    {
        $sentencias = [];
        foreach ([['mod_proveedores', 'proveedor', $this->idProveedor, 'del proveedor'], ['mod_clientes', 'cliente', $this->idCliente, 'del cliente']] as [$origen, $vista, $id, $mensaje]) {
            $sentencias[] = 'SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1';
            $sentencias[] = "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, 'Abierta', {$this->idUsuario}, {$this->idUsuario}, NOW(), '$origen', NOW())";
            $sentencias[] = "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado, vista, id_documento) VALUES (@num, NOW(), {$this->idUsuario}, '$origen', '{$this->marca} $mensaje', '{\"vista\":\"$vista\",\"idReal\":\"$id\"}', 'Abierta', {$this->idUsuario}, '$vista', $id)";
        }

        return $sentencias;
    }

    /**
     * Ejecuta una pantalla o una orden de un módulo en otro proceso, con la sesión del usuario de pruebas y en una
     * transacción que no se confirma.
     *
     * @param array<string,string> $get
     * @param array<string,string> $post
     * @param list<string> $preparacion
     */
    private function ejecutar(string $modulo, string $fichero, array $get, array $post, array $preparacion): string
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => $this->idUsuario, 'group_id' => 1, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => 1, 'razonsocial' => 'Tienda de pruebas', 'ano' => date('Y')],
        ];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/' . $modulo . '/' . $fichero . '";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/' . $modulo, true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo IN (\'mod_incidencias\', \'mod_cliente\', \'mod_proveedor\')");'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $_GET = ' . var_export($get, true) . '; $_POST = ' . var_export($post, true) . ';'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include ' . var_export($fichero, true) . ';';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);

        return implode("\n", $salida);
    }
}
