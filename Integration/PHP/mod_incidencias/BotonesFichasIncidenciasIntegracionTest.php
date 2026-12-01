<?php

/**
 * Las fichas de proveedor y de cliente abren las incidencias con los mismos botones que los pedidos, albaranes y
 * facturas: en una columna, «Volver» con su flecha, «Añadir incidencia» e «Incidencias Adjuntas».
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class BotonesFichasIncidenciasIntegracionTest extends CasoIntegracion
{
    private int $idUsuario;

    private int $idProveedor;

    private int $idCliente;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        // Unos que ya están en la base: las pantallas corren en otro proceso
        $this->idProveedor = (int) $this->db->query('SELECT MIN(idProveedor) FROM proveedores')->fetch_row()[0];
        $this->idCliente = $siembra->clientePorDefecto();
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
     * @que-ocurre-hoy La ficha de proveedor tiene un enlace «Volver Atrás» de texto y «Añadir Incidencia» es un
     *   enlace; la de cliente pone cada botón en su columna.
     * @que-deberia-ocurrir En una columna, «Volver» con su flecha, «Añadir incidencia» como en los documentos e
     *   «Incidencias Adjuntas».
     * @por-que-ocurre Cada ficha pinta su propio bloque.
     * @como-deberia-funcionar Como el bloque de los albaranes de compras.
     */
    public function test_lasFichasTienenLosBotonesDeLosDocumentos(): void
    {
        $proveedor = $this->ejecutar('mod_proveedor', 'proveedor.php', ['id' => (string) $this->idProveedor], $this->preparacion('mod_proveedores', 'proveedor', $this->idProveedor));
        $cliente = $this->ejecutar('mod_cliente', 'cliente.php', ['id' => (string) $this->idCliente], $this->preparacion('mod_clientes', 'cliente', $this->idCliente));

        foreach ([['proveedor', $this->idProveedor, 'mod_proveedores', $proveedor], ['cliente', $this->idCliente, 'mod_clientes', $cliente]] as [$dedonde, $id, $modulo, $pantalla]) {
            self::assertMatchesRegularExpression(
                '#<div class="col-md-8">\s*(<script>[^<]*</script>)?<a class="glyphicon glyphicon-circle-arrow-left" [^>]*>Volver</a>'
                . preg_quote('<input class="btn btn-warning" size="12" onclick="abrirModalIndicencia(\'' . $dedonde . '\' , configuracion, 0 ,' . $id . ');" value="Añadir incidencia " name="addIncidencia" id="addIncidencia">', '#')
                . preg_quote(' <input class="btn btn-info" size="15" onclick="abrirIncidenciasAdjuntas(' . $id . " ,'" . $modulo . "', '" . $dedonde . "')\" value=\"Incidencias Adjuntas \"", '#') . '#',
                $pantalla,
                "La ficha de $dedonde, con los botones de los documentos"
            );
            self::assertStringNotContainsString('>Añadir Incidencia <', $pantalla, "La ficha de $dedonde, sin el enlace de antes");
        }
        self::assertStringNotContainsString('Volver Atrás', $proveedor);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_proveedor/proveedor.php
     *
     * @group defecto
     * @group documentos
     * @group bajo
     *
     * @que-ocurre-hoy Un proveedor nuevo tiene «Añadir Incidencia», con una llamada sin número.
     * @que-deberia-ocurrir Sin «Añadir incidencia» hasta que se guarda, como un documento.
     * @por-que-ocurre El enlace sale siempre.
     * @como-deberia-funcionar Solo con el proveedor guardado.
     */
    public function test_unProveedorNuevoNoTieneAnadirIncidencia(): void
    {
        $nuevo = $this->ejecutar('mod_proveedor', 'proveedor.php', [], []);

        self::assertStringContainsString('name="formProveedor"', $nuevo, 'La ficha se pinta');
        self::assertStringNotContainsString('abrirModalIndicencia(', $nuevo);
    }

    /** @return list<string> Una incidencia de la ficha */
    private function preparacion(string $origen, string $vista, int $id): array
    {
        return [
            'SET @num = GREATEST((SELECT COALESCE(MAX(id), 0) FROM modulo_incidenciat), (SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia)) + 1',
            "INSERT INTO modulo_incidenciat (id, estado, id_responsable, id_usuario, fecha_creacion, origen, fecha_actividad) VALUES (@num, 'Abierta', {$this->idUsuario}, {$this->idUsuario}, NOW(), '$origen', NOW())",
            "INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado, id_asignado, vista, id_documento) VALUES (@num, NOW(), {$this->idUsuario}, '$origen', 'De la ficha', '{\"vista\":\"$vista\",\"idReal\":\"$id\"}', 'Abierta', {$this->idUsuario}, '$vista', $id)",
        ];
    }

    /**
     * Ejecuta una pantalla en otro proceso, con la sesión del usuario de pruebas y en una transacción que no se
     * confirma.
     *
     * @param array<string,string> $get
     * @param list<string> $preparacion
     */
    private function ejecutar(string $modulo, string $fichero, array $get, array $preparacion): string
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
            . ' $_GET = ' . var_export($get, true) . '; $_POST = array();'
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' include ' . var_export($fichero, true) . ';';

        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>/dev/null', $salida);

        return implode("\n", $salida);
    }
}
