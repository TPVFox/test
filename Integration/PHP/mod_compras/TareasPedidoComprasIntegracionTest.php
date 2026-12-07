<?php

/**
 * Las órdenes de la petición de fondo de las compras (`modulos/mod_compras/tareas.php`) que escriben el
 * pedido a proveedor: guardar lo que se escribe en su temporal (`tareas/addPedidoTemporal.php`), y lo
 * que queda del pedido al eliminar o cancelar su temporal.
 *
 * Cada petición se ejecuta en un PHP aparte, desde la carpeta del módulo, con la sesión del usuario de
 * pruebas, en una transacción sobre su conexión que nunca se confirma; lo que necesita se siembra en ella.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModCompras;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class TareasPedidoComprasIntegracionTest extends CasoIntegracion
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

    /** @comportamiento Lo escrito en un pedido nuevo crea su temporal con el proveedor, la fecha y las líneas, y responde los totales. */
    public function test_loEscritoEnUnPedidoNuevoCreaSuTemporal(): void
    {
        $peticion = $this->ejecutar($this->temporal(['idTemporal' => '0', 'estado' => 'Nuevo']), $this->proveedorYArticulo());

        self::assertSame(10.4, $peticion['respuesta']['total']);
        self::assertStringContainsString('10.40', $peticion['respuesta']['htmlTabla']);
        self::assertSame((string) $peticion['respuesta']['id'], (string) $peticion['temporales'][0]['id']);
        self::assertSame(['Nuevo', '2026-02-04 00:00:00', 10.4, '0.40', null], [$peticion['temporales'][0]['estadoPedPro'], $peticion['temporales'][0]['Fecha'], (float) $peticion['temporales'][0]['total'], $peticion['temporales'][0]['total_ivas'], $peticion['temporales'][0]['idPedpro']]);
        self::assertSame('Pera de compra', json_decode($peticion['temporales'][0]['Productos'], true)[0]['cdetalle']);
    }

    /** @comportamiento Lo escrito en un temporal abierto lo modifica: el estado, la fecha, las líneas y los totales. */
    public function test_loEscritoEnUnTemporalAbiertoLoModifica(): void
    {
        $preparacion = array_merge($this->proveedorYArticulo(), [
            "INSERT INTO pedprotemporales (estadoPedPro, idTienda, idUsuario, Fecha, fechaInicio, idProveedor, total, Productos) VALUES ('Nuevo', :tienda, :usuario, '2026-02-01', NOW(), :p1, 0, '[]')",
        ]);

        $peticion = $this->ejecutar($this->temporal(['idTemporal' => ':tped1', 'estado' => 'Nuevo', 'fecha' => '05-02-2026']), $preparacion);

        self::assertSame($peticion['ids'][':tped1'], (string) $peticion['respuesta']['id']);
        self::assertCount(1, $peticion['temporales']);
        self::assertSame(['2026-02-05 00:00:00', 10.4], [$peticion['temporales'][0]['Fecha'], (float) $peticion['temporales'][0]['total']]);
        self::assertCount(1, json_decode($peticion['temporales'][0]['Productos'], true));
    }

    /** @comportamiento Lo escrito en un pedido guardado crea su temporal «Sin Guardar» relacionado con él, y deja el pedido «Sin Guardar» mientras se edita. */
    public function test_loEscritoEnUnPedidoGuardadoLoDejaSinGuardar(): void
    {
        $peticion = $this->ejecutar($this->temporal(['idTemporal' => '0', 'estado' => 'Guardado', 'idReal' => ':ped1']), $this->pedidoGuardado());

        self::assertSame(['Sin Guardar', $peticion['ids'][':ped1']], [$peticion['temporales'][0]['estadoPedPro'], $peticion['temporales'][0]['idPedpro']]);
        self::assertSame('Sin Guardar', $peticion['pedidos'][0]['estado']);
    }

    /** @comportamiento Una fecha que no existe se responde como error y no crea el temporal. */
    public function test_unaFechaQueNoExisteNoCreaElTemporal(): void
    {
        $peticion = $this->ejecutar($this->temporal(['idTemporal' => '0', 'estado' => 'Nuevo', 'fecha' => '31-02-2026']), $this->proveedorYArticulo());

        self::assertStringContainsString('La fecha es erronea : 31-02-2026', json_encode($peticion['respuesta']['error'], JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame([], $peticion['temporales']);
    }

    /**
     * @codigo-afectado modulos/mod_compras/tareas/addPedidoTemporal.php:112
     *
     * @group defecto
     * @group seguridad
     * @group medio
     *
     * @que-ocurre-hoy La respuesta de lo escrito en el pedido lleva la sentencia con la que se guardan los
     *   totales del temporal.
     * @que-deberia-ocurrir Que la respuesta no enseñe sentencias de la base.
     * @por-que-ocurre La orden copia la sentencia en la respuesta.
     * @como-deberia-funcionar Quitarla de la respuesta.
     */
    public function test_laRespuestaNoEnsenaLaSentencia(): void
    {
        $peticion = $this->ejecutar($this->temporal(['idTemporal' => '0', 'estado' => 'Nuevo']), $this->proveedorYArticulo());

        self::assertArrayNotHasKey('sqlmodtotal', $peticion['respuesta']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_compras/tareas.php:168-183; modulos/mod_compras/clases/pedidosCompras.php:382-399
     *
     * @group defecto
     * @group integridad
     * @group alto
     *
     * @que-ocurre-hoy Eliminar desde el listado el temporal de un pedido guardado quita el temporal y deja el
     *   pedido «Sin Guardar» (#103): ya no se imprime ni se envía, y el albarán no lo encuentra para
     *   servirlo.
     * @que-deberia-ocurrir Que el pedido vuelva a «Guardado».
     * @por-que-ocurre La orden solo borra el temporal.
     * @como-deberia-funcionar Devolver el pedido a «Guardado» al eliminar su temporal.
     */
    public function test_eliminarElTemporalDeUnPedidoGuardadoLoDevuelveAGuardado(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'eliminarTemporal', 'id_temporal' => ':tped1', 'dedonde' => 'ListadoPedidos'], $this->pedidoEnEdicion());

        self::assertSame([], $peticion['temporales']);
        self::assertSame('Guardado', $peticion['pedidos'][0]['estado']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_compras/funciones.php:742-787
     *
     * @group defecto
     * @group integridad
     * @group alto
     *
     * @que-ocurre-hoy Cancelar desde el pedido el temporal de un pedido guardado quita el temporal y deja el
     *   pedido «Sin Guardar», como al eliminarlo desde el listado (#103).
     * @que-deberia-ocurrir Que el pedido vuelva a «Guardado».
     * @por-que-ocurre Cancelar solo borra el temporal.
     * @como-deberia-funcionar Devolver el pedido a «Guardado» al cancelar su temporal.
     */
    public function test_cancelarElTemporalDeUnPedidoGuardadoLoDevuelveAGuardado(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'cancelarTemporal', 'idTemporal' => ':tped1', 'dedonde' => 'pedido'], $this->pedidoEnEdicion());

        self::assertSame([], $peticion['temporales']);
        self::assertSame('Guardado', $peticion['pedidos'][0]['estado']);
    }

    /** @return list<string> */
    private function proveedorYArticulo(): array
    {
        return [
            "INSERT INTO proveedores (nombrecomercial, razonsocial, nif, direccion, fecha_creado, estado) VALUES ('Frutas compra', 'Frutas compra SL', 'X1', 'Sin direccion', NOW(), 'Activo')",
            "INSERT INTO articulos (iva, articulo_name, estado, fecha_creado, ultimoCoste, tipo) VALUES (4, 'Pera de compra', 'Activo', NOW(), 2, 'unidad')",
        ];
    }

    /** @return list<string> */
    private function pedidoGuardado(string $estado = 'Guardado'): array
    {
        return array_merge($this->proveedorYArticulo(), [
            "INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (901, 0, '2026-02-03', :tienda, :usuario, :p1, '{$estado}', 10, 10.4)",
        ]);
    }

    /**
     * Un pedido guardado que se está editando: «Sin Guardar», con su temporal.
     *
     * @return list<string>
     */
    private function pedidoEnEdicion(): array
    {
        return array_merge($this->pedidoGuardado('Sin Guardar'), [
            "INSERT INTO pedprotemporales (estadoPedPro, idTienda, idUsuario, Fecha, fechaInicio, idProveedor, total, Productos, idPedpro) VALUES ('Sin Guardar', :tienda, :usuario, '2026-02-04', NOW(), :p1, 10.4, '[]', :ped1)",
        ]);
    }

    /**
     * Lo que envía la pantalla al escribir en el pedido: una línea de pera de 5 unidades a 2 € al 4 %.
     *
     * @param array<string, string> $cambios
     * @return array<string, string>
     */
    private function temporal(array $cambios): array
    {
        return $cambios + [
            'pulsado' => 'addPedidoTemporal', 'idUsuario' => ':usuario', 'idTienda' => ':tienda', 'idReal' => '0', 'fecha' => '04-02-2026', 'idProveedor' => ':p1',
            'productos' => (string) json_encode([['idArticulo' => ':a1', 'cref' => '1001', 'ccodbar' => '', 'ref_prov' => '', 'cdetalle' => 'Pera de compra', 'ncant' => '5', 'nunidades' => '5', 'ultimoCoste' => '2', 'iva' => '4', 'nfila' => 1, 'estado' => 'Activo']]),
        ];
    }

    /**
     * Ejecuta la petición en un PHP aparte, en una transacción que no se confirma, y devuelve su respuesta,
     * lo que escribió, sus avisos y lo que quedó en la base de los pedidos y los temporales del proveedor
     * sembrado. Los marcadores `:usuario` y `:tienda` son los del caso; cada fila sembrada lleva el suyo
     * —`:p1`, `:a1`, `:ped1`, `:tped1`—, que el formulario puede usar.
     *
     * @param array<string, string> $formulario
     * @param list<string> $preparacion
     * @return array<string, mixed>
     */
    private function ejecutar(array $formulario, array $preparacion = [], array $sinPermiso = []): array
    {
        $sesion = [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => '1', 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $this->idTienda, 'razonsocial' => 'Tienda de pruebas SL', 'NombreComercial' => 'Tienda de pruebas'],
        ];
        $marcas = ['proveedores' => ':p', 'articulos' => ':a', 'pedprot' => ':ped', 'pedprotemporales' => ':tped'];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ' . var_export(dirname(RUTA_TPVFOX), true) . '; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = "/TPVFox/modulos/mod_compras/tareas.php";'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_compras', true) . ');'
            . ' $_POST = ["pulsado" => ""]; require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            // Los permisos de compras, como los deja «Reorganizar permisos» a quien los tiene; los de $sinPermiso, quitados
            . ' $BDTpv->query("UPDATE permisos SET permiso = 1 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_compras\'");'
            . ($sinPermiso === [] ? '' : ' $BDTpv->query("UPDATE permisos SET permiso = 0 WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_compras\' AND accion IN (' . implode(', ', array_map(static fn (string $a): string => "'" . $a . "'", $sinPermiso)) . ')");')
            . ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);'
            . ' $ids = [":usuario" => "' . $this->idUsuario . '", ":tienda" => "' . $this->idTienda . '"]; $cuentas = []; $marcas = ' . var_export($marcas, true) . ';'
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query(strtr($sql, $ids)); $id = $BDTpv->insert_id;'
            . ' if (preg_match("/^INSERT INTO (\\\\w+) /", $sql, $t) && isset($marcas[$t[1]])) { $cuentas[$t[1]] = ($cuentas[$t[1]] ?? 0) + 1; $ids[$marcas[$t[1]] . $cuentas[$t[1]]] = (string) $id; } }'
            . ' $_POST = json_decode(strtr(' . var_export((string) json_encode($formulario), true) . ', $ids), true);'
            . ' $p = (int) ($ids[":p1"] ?? 0);'
            . ' register_shutdown_function(function () use ($BDTpv, &$ids, $p) { echo "\n@@DATOS@@" . json_encode(["ids" => $ids,'
            . ' "pedidos" => $BDTpv->query("SELECT id, estado FROM pedprot WHERE idProveedor = " . $p . " ORDER BY id")->fetch_all(MYSQLI_ASSOC),'
            . ' "temporales" => $BDTpv->query("SELECT id, estadoPedPro, idPedpro, Fecha, total, total_ivas, Productos, idUsuario, idTienda FROM pedprotemporales WHERE idProveedor = " . $p . " ORDER BY id")->fetch_all(MYSQLI_ASSOC)], JSON_INVALID_UTF8_SUBSTITUTE); });'
            . ' include "tareas.php";';

        $errores = (string) tempnam(sys_get_temp_dir(), 'pedido');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -d error_log=/dev/null -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        [$escrito, $estado] = array_pad(explode('@@DATOS@@', implode("\n", $salida), 2), 2, 'null');
        $estado = (json_decode($estado, true) ?? []) + ['ids' => [], 'pedidos' => [], 'temporales' => []];
        $ejecucion = ['respuesta' => json_decode(trim($escrito), true), 'escrito' => $escrito, 'errores' => (string) file_get_contents($errores)] + $estado;
        unlink($errores);

        return $ejecucion;
    }

    /**
     * @comportamiento Enviar un pedido por correo pide su permiso: sin él la orden responde su error.
     */
    public function test_sinElPermisoNoSeEnviaElPedidoPorCorreo(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'enviarEmail', 'id' => ':ped1', 'dedonde' => 'pedido', 'idTienda' => ':tienda', 'destinatario' => 'otro@prueba.test', 'message' => 'x', 'asunto' => 'x'], $this->pedidoGuardado(), ['EnviarPedidoEmail']);

        self::assertSame(['error' => 'No tiene permiso para enviar pedidos por correo.'], $peticion['respuesta']);
    }

    /**
     * @comportamiento El temporal de un pedido nuevo queda con el usuario y la tienda de la sesión, diga lo
     *   que diga el formulario.
     */
    public function test_elTemporalDeUnPedidoNuevoQuedaConElUsuarioYLaTiendaDeLaSesion(): void
    {
        $peticion = $this->ejecutar($this->temporal(['idTemporal' => '0', 'estado' => 'Nuevo', 'idUsuario' => '999999', 'idTienda' => '999999']), $this->proveedorYArticulo());

        self::assertSame([$peticion['ids'][':usuario'], $peticion['ids'][':tienda']], [(string) $peticion['temporales'][0]['idUsuario'], (string) $peticion['temporales'][0]['idTienda']]);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/tareas.php
     * @codigo-afectado modulos/mod_compras/funciones.php
     *
     * @group mejora
     * @group pedido
     * @group medio
     *
     * @que-ocurre-hoy No se puede repetir un pedido.
     * @que-deberia-ocurrir Un temporal «Nuevo» del mismo proveedor, con el producto y las unidades de cada línea y el
     *   coste vigente del proveedor, a nombre de la sesión; el pedido original, intacto.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Tomar el producto y las unidades y buscarlo como al añadirlo a mano.
     */
    public function test_repetirUnPedidoCreaSuTemporalConElCosteVigente(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'repetirPedido', 'id' => ':ped1'], $this->pedidoParaRepetir());

        self::assertCount(1, $peticion['temporales'], 'Un temporal, ningún pedido nuevo');
        self::assertSame((string) $peticion['temporales'][0]['id'], (string) ($peticion['respuesta']['id'] ?? ''));
        $temporal = $peticion['temporales'][0];
        self::assertSame(['Nuevo', null, date('Y-m-d') . ' 00:00:00'], [$temporal['estadoPedPro'], $temporal['idPedpro'], $temporal['Fecha']]);
        self::assertSame([$peticion['ids'][':usuario'], $peticion['ids'][':tienda']], [(string) $temporal['idUsuario'], (string) $temporal['idTienda']]);
        $linea = json_decode((string) $temporal['Productos'], true)[0];
        self::assertSame([$peticion['ids'][':a1'], 5.0, 3.0, 'Activo', 15.0], [(string) $linea['idArticulo'], (float) $linea['nunidades'], (float) $linea['ultimoCoste'], $linea['estado'], (float) $linea['importe']], 'Las unidades del pedido y el coste vigente, no el del pedido');
        self::assertSame(15.6, (float) $temporal['total']);
        self::assertSame([['id' => $peticion['ids'][':ped1'], 'estado' => 'Guardado']], $peticion['pedidos'], 'El pedido original, igual');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/tareas.php
     * @codigo-afectado modulos/mod_compras/funciones.php
     *
     * @group mejora
     * @group pedido
     * @group medio
     *
     * @que-ocurre-hoy No se puede repetir un pedido.
     * @que-deberia-ocurrir Un producto dado de baja se copia eliminado, sin contar, y la respuesta lo nombra para avisar.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar La línea del producto de baja, con el estado «Eliminado».
     */
    public function test_unProductoDeBajaSeCopiaEliminadoYSeAvisa(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'repetirPedido', 'id' => ':ped1'], $this->pedidoParaRepetir());

        $lineas = json_decode((string) ($peticion['temporales'][0]['Productos'] ?? '[]'), true);
        self::assertCount(2, $lineas);
        self::assertSame([$peticion['ids'][':a2'], 'Eliminado'], [(string) $lineas[1]['idArticulo'], $lineas[1]['estado']]);
        self::assertSame(['Ciruela de baja'], $peticion['respuesta']['bajas'] ?? null);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/tareas.php
     *
     * @group mejora
     * @group pedido
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy No se puede repetir un pedido.
     * @que-deberia-ocurrir Sin el permiso de crear pedidos, la orden se rechaza y no crea nada.
     * @por-que-ocurre No existe la orden.
     * @como-deberia-funcionar Consultar el permiso Crear del listado de pedidos.
     */
    public function test_sinElPermisoDeCrearNoSeRepite(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'repetirPedido', 'id' => ':ped1'], $this->pedidoParaRepetir(), ['Crear']);

        self::assertStringContainsString('No tiene permiso para crear pedidos.', (string) ($peticion['respuesta']['error'] ?? ''));
        self::assertSame([], $peticion['temporales']);
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.js:252-261
     * @codigo-afectado modulos/mod_compras/tareas.php
     *
     * @group defecto
     * @group listado
     * @group estados
     * @group medio
     *
     * @que-ocurre-hoy «Cambiar estado» del listado de pedidos no hace nada.
     * @que-deberia-ocurrir La ventana ofrece los tres estados del pedido: Guardado, Sin Guardar y Facturado.
     * @por-que-ocurre La acción del listado solo atiende a los albaranes y no hay orden para los pedidos.
     * @como-deberia-funcionar Como el de los albaranes: una ventana con los estados del pedido y una orden que los cambia.
     */
    public function test_laVentanaDeCambiarEstadoOfreceLosTresEstadosDelPedido(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'modalPedidosCambioEstado'], $this->pedidoGuardado());

        $html = (string) ($peticion['respuesta']['html'] ?? '');
        foreach (['Guardado', 'Sin Guardar', 'Facturado'] as $estado) {
            self::assertStringContainsString('<option value="' . $estado . '">', $html);
        }
        self::assertStringContainsString('cambiarEstadoVariosPedidos()', $html, 'El botón Cambiar');
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.js:252-261
     * @codigo-afectado modulos/mod_compras/tareas.php
     *
     * @group defecto
     * @group listado
     * @group estados
     * @group medio
     *
     * @que-ocurre-hoy «Cambiar estado» del listado de pedidos no hace nada.
     * @que-deberia-ocurrir Los pedidos marcados pasan al estado elegido.
     * @por-que-ocurre La acción del listado solo atiende a los albaranes y no hay orden para los pedidos.
     * @como-deberia-funcionar Como el de los albaranes: una ventana con los estados del pedido y una orden que los cambia.
     */
    public function test_cambiarEstadoCambiaLosPedidosMarcados(): void
    {
        $peticion = $this->ejecutar(['pulsado' => 'cambiarEstadoVariosPedidos', 'ids' => [':ped1', ':ped2'], 'estado' => 'Sin Guardar', 'confirmado' => '0'], $this->dosPedidosGuardados());

        self::assertArrayNotHasKey('error', (array) $peticion['respuesta']);
        self::assertSame(['Sin Guardar', 'Sin Guardar'], array_column($peticion['pedidos'], 'estado'));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.js:252-261
     * @codigo-afectado modulos/mod_compras/tareas.php
     *
     * @group defecto
     * @group listado
     * @group permisos
     * @group medio
     *
     * @que-ocurre-hoy «Cambiar estado» del listado de pedidos no hace nada.
     * @que-deberia-ocurrir Sin el permiso CambiarEstado, o con un estado que no es del pedido, se rechaza y no cambia nada.
     * @por-que-ocurre La acción del listado solo atiende a los albaranes y no hay orden para los pedidos.
     * @como-deberia-funcionar Como el de los albaranes: una ventana con los estados del pedido y una orden que los cambia.
     */
    public function test_cambiarEstadoSinPermisoOConOtroEstadoSeRechaza(): void
    {
        $sinPermiso = $this->ejecutar(['pulsado' => 'cambiarEstadoVariosPedidos', 'ids' => [':ped1'], 'estado' => 'Facturado', 'confirmado' => '0'], $this->pedidoGuardado(), ['CambiarEstado']);
        $otroEstado = $this->ejecutar(['pulsado' => 'cambiarEstadoVariosPedidos', 'ids' => [':ped1'], 'estado' => 'Inventado', 'confirmado' => '0'], $this->pedidoGuardado());

        self::assertStringContainsString('No tiene permiso para cambiar el estado.', (string) ($sinPermiso['respuesta']['error'] ?? ''));
        self::assertStringContainsString('El estado no es válido.', (string) ($otroEstado['respuesta']['error'] ?? ''));
        self::assertSame(['Guardado'], array_column($sinPermiso['pedidos'], 'estado'));
        self::assertSame(['Guardado'], array_column($otroEstado['pedidos'], 'estado'));
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_compras/funciones.js:252-261
     * @codigo-afectado modulos/mod_compras/tareas.php
     *
     * @group defecto
     * @group listado
     * @group estados
     * @group medio
     *
     * @que-ocurre-hoy «Cambiar estado» del listado de pedidos no hace nada.
     * @que-deberia-ocurrir Con un pedido marcado con temporal abierto, no cambia nada y dice cuál; confirmado, cambia los dos.
     * @por-que-ocurre La acción del listado solo atiende a los albaranes y no hay orden para los pedidos.
     * @como-deberia-funcionar Como el de los albaranes: una ventana con los estados del pedido y una orden que los cambia.
     */
    public function test_cambiarEstadoConUnTemporalPreguntaAntes(): void
    {
        $preparacion = array_merge($this->dosPedidosGuardados(), [
            "INSERT INTO pedprotemporales (estadoPedPro, idTienda, idUsuario, Fecha, fechaInicio, idProveedor, total, Productos, idPedpro) VALUES ('Sin Guardar', :tienda, :usuario, '2026-02-04', NOW(), :p1, 10.4, '[]', :ped2)",
        ]);

        $sinConfirmar = $this->ejecutar(['pulsado' => 'cambiarEstadoVariosPedidos', 'ids' => [':ped1', ':ped2'], 'estado' => 'Facturado', 'confirmado' => '0'], $preparacion);
        $confirmado = $this->ejecutar(['pulsado' => 'cambiarEstadoVariosPedidos', 'ids' => [':ped1', ':ped2'], 'estado' => 'Facturado', 'confirmado' => '1'], $preparacion);

        self::assertSame([$sinConfirmar['ids'][':ped2']], array_map('strval', $sinConfirmar['respuesta']['temporales'] ?? []), 'Dice cuál tiene temporal');
        self::assertSame(['Guardado', 'Guardado'], array_column($sinConfirmar['pedidos'], 'estado'), 'Sin confirmar no cambia ninguno');
        self::assertSame(['Facturado', 'Facturado'], array_column($confirmado['pedidos'], 'estado'));
    }

    /**
     * @comportamiento Desde el punto de pedido de POSStock, sin pedido abierto del proveedor, se crea un temporal
     *   «Nuevo» con cada producto, sus unidades y el coste vigente del proveedor, a nombre de la sesión, y se
     *   responde dónde abrirlo (`TQT/CC-2026-014`).
     */
    public function test_desdeElPuntoDePedidoSinPedidoAbiertoSeCreaElTemporal(): void
    {
        $peticion = $this->ejecutar($this->desdePosstock([[':a1', 4]]), $this->tresProductosDelProveedor());

        self::assertCount(1, $peticion['temporales'], 'Un temporal, ningún pedido');
        $temporal = $peticion['temporales'][0];
        self::assertSame(['Nuevo', null, date('Y-m-d') . ' 00:00:00'], [$temporal['estadoPedPro'], $temporal['idPedpro'], $temporal['Fecha']]);
        self::assertSame($this->lineas([[':a1', 4.0, 'Activo']], $peticion['ids']), $this->resumenLineas($temporal));
        self::assertSame(3.0, (float) json_decode((string) $temporal['Productos'], true)[0]['ultimoCoste'], 'El coste vigente del proveedor');
        self::assertSame('pedido.php?tActual=' . $temporal['id'], $peticion['respuesta']['url'] ?? null);
        self::assertSame([], $peticion['pedidos']);
    }

    /**
     * @comportamiento Con un temporal abierto del proveedor, lo que llega del punto de pedido se añade a ese
     *   temporal: sus líneas no se tocan —la pera sigue con 5 y la manzana, tachada—, no se duplican, y solo
     *   entra el producto que no tenía; la respuesta dice cuáles ya estaban y cuáles se añadieron.
     */
    public function test_desdeElPuntoDePedidoConUnTemporalAbiertoSoloSeAnadeLoQueNoTiene(): void
    {
        $preparacion = array_merge($this->tresProductosDelProveedor(), [
            "INSERT INTO pedprotemporales (estadoPedPro, idTienda, idUsuario, Fecha, fechaInicio, idProveedor, total, Productos) VALUES ('Nuevo', :tienda, :usuario, '2026-12-01', NOW(), :p1, 10, '[{\"idArticulo\":\":a1\",\"cref\":\"\",\"ref_prov\":\"\",\"ccodbar\":\"\",\"cdetalle\":\"Pera de compra\",\"iva\":\"4\",\"nunidades\":5,\"ncant\":5,\"estado\":\"Activo\",\"nfila\":1,\"ultimoCoste\":2,\"importe\":10},{\"idArticulo\":\":a2\",\"cref\":\"\",\"ref_prov\":\"\",\"ccodbar\":\"\",\"cdetalle\":\"Manzana de compra\",\"iva\":\"4\",\"nunidades\":2,\"ncant\":2,\"estado\":\"Eliminado\",\"nfila\":2,\"ultimoCoste\":1,\"importe\":2}]')",
        ]);

        $peticion = $this->ejecutar($this->desdePosstock([[':a1', 9], [':a2', 3], [':a3', 1]]), $preparacion);

        self::assertCount(1, $peticion['temporales'], 'El mismo temporal, ninguno nuevo');
        $temporal = $peticion['temporales'][0];
        self::assertSame($this->lineas([[':a1', 5.0, 'Activo'], [':a2', 2.0, 'Eliminado'], [':a3', 1.0, 'Activo']], $peticion['ids']), $this->resumenLineas($temporal));
        self::assertSame([1, 2, 3], array_column(json_decode((string) $temporal['Productos'], true), 'nfila'));
        self::assertSame(['Nuevo', '2026-12-01 00:00:00'], [$temporal['estadoPedPro'], $temporal['Fecha']]);
        self::assertSame([['Pera de compra', 'Manzana de compra'], ['Kiwi de compra']], [$peticion['respuesta']['yaEstaban'] ?? null, $peticion['respuesta']['anadidos'] ?? null]);
        self::assertSame('pedido.php?tActual=' . $temporal['id'], $peticion['respuesta']['url'] ?? null);
    }

    /**
     * @comportamiento Con un pedido del proveedor guardado hoy, lo que llega del punto de pedido abre ese pedido
     *   para editarlo: su temporal «Sin Guardar», con sus líneas tal cual y lo nuevo detrás, y el pedido «Sin
     *   Guardar», como al editarlo desde el listado.
     */
    public function test_desdeElPuntoDePedidoConUnPedidoGuardadoHoySeAbreParaEditar(): void
    {
        $preparacion = array_merge($this->tresProductosDelProveedor(), [
            "INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (903, 0, CURDATE(), :tienda, :usuario, :p1, 'Guardado', 10, 10.4)",
            "INSERT INTO pedprolinea (idpedpro, Numpedpro, idArticulo, cref, ref_prov, ccodbar, cdetalle, ncant, nunidades, costeSiva, iva, nfila, estadoLinea) VALUES (:ped1, 903, :a1, '', '', '', 'Pera de compra', 5, 5, 2, 4, 1, 'Activo')",
        ]);

        $peticion = $this->ejecutar($this->desdePosstock([[':a1', 9], [':a3', 1]]), $preparacion);

        self::assertCount(1, $peticion['temporales']);
        $temporal = $peticion['temporales'][0];
        self::assertSame(['Sin Guardar', $peticion['ids'][':ped1']], [$temporal['estadoPedPro'], (string) $temporal['idPedpro']]);
        self::assertSame($this->lineas([[':a1', 5.0, 'Activo'], [':a3', 1.0, 'Activo']], $peticion['ids']), $this->resumenLineas($temporal));
        self::assertSame([['id' => $peticion['ids'][':ped1'], 'estado' => 'Sin Guardar']], $peticion['pedidos']);
        self::assertSame('pedido.php?id=' . $peticion['ids'][':ped1'] . '&accion=editar', $peticion['respuesta']['url'] ?? null);
    }

    /**
     * @comportamiento Un pedido de otro día o uno facturado no es el pedido abierto del proveedor: se crea un
     *   temporal nuevo y esos pedidos no cambian.
     */
    public function test_unPedidoDeOtroDiaOFacturadoNoEsElPedidoAbierto(): void
    {
        $preparacion = array_merge($this->tresProductosDelProveedor(), [
            "INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (904, 0, CURDATE() - INTERVAL 1 DAY, :tienda, :usuario, :p1, 'Guardado', 10, 10.4)",
            "INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (905, 0, CURDATE(), :tienda, :usuario, :p1, 'Facturado', 10, 10.4)",
        ]);

        $peticion = $this->ejecutar($this->desdePosstock([[':a1', 4]]), $preparacion);

        self::assertCount(1, $peticion['temporales']);
        self::assertSame(['Nuevo', null], [$peticion['temporales'][0]['estadoPedPro'], $peticion['temporales'][0]['idPedpro']]);
        self::assertSame(['Guardado', 'Facturado'], array_column($peticion['pedidos'], 'estado'));
    }

    /**
     * @comportamiento Preguntar por el pedido abierto del proveedor responde su número y sus productos, los
     *   tachados también; sin pedido abierto, que no lo hay. No escribe nada.
     */
    public function test_elPedidoAbiertoDelProveedorDiceSusProductos(): void
    {
        $preparacion = array_merge($this->tresProductosDelProveedor(), [
            "INSERT INTO pedprotemporales (estadoPedPro, idTienda, idUsuario, Fecha, fechaInicio, idProveedor, total, Productos) VALUES ('Nuevo', :tienda, :usuario, '2026-12-01', NOW(), :p1, 10, '[{\"idArticulo\":\":a1\",\"nunidades\":5,\"estado\":\"Activo\"},{\"idArticulo\":\":a2\",\"nunidades\":2,\"estado\":\"Eliminado\"}]')",
        ]);

        $abierto = $this->ejecutar(['pulsado' => 'pedidoAbiertoProveedor', 'idProveedor' => ':p1'], $preparacion);
        $sinPedido = $this->ejecutar(['pulsado' => 'pedidoAbiertoProveedor', 'idProveedor' => ':p1'], $this->tresProductosDelProveedor());

        self::assertSame(['temporal', $abierto['ids'][':tped1']], [$abierto['respuesta']['abierto'] ?? null, (string) ($abierto['respuesta']['numero'] ?? '')]);
        self::assertSame([$abierto['ids'][':a1'], $abierto['ids'][':a2']], array_map('strval', $abierto['respuesta']['idsArticulos'] ?? []));
        self::assertFalse($sinPedido['respuesta']['abierto'] ?? null);
        self::assertSame([], $sinPedido['temporales']);
    }

    /**
     * @comportamiento Sin el permiso de crear pedidos, ni se pregunta por el pedido abierto ni se escribe nada
     *   desde el punto de pedido.
     */
    public function test_sinElPermisoDeCrearNoSeHaceElPedidoDesdeElPuntoDePedido(): void
    {
        $abierto = $this->ejecutar(['pulsado' => 'pedidoAbiertoProveedor', 'idProveedor' => ':p1'], $this->tresProductosDelProveedor(), ['Crear']);
        $enviar = $this->ejecutar($this->desdePosstock([[':a1', 4]]), $this->tresProductosDelProveedor(), ['Crear']);

        self::assertStringContainsString('No tiene permiso para crear pedidos.', (string) ($abierto['respuesta']['error'] ?? ''));
        self::assertStringContainsString('No tiene permiso para crear pedidos.', (string) ($enviar['respuesta']['error'] ?? ''));
        self::assertSame([], $enviar['temporales']);
    }

    /**
     * Lo que envía POSStock al hacer el pedido: el proveedor y cada producto con sus unidades.
     *
     * @param list<array{0: string, 1: float|int}> $lineas
     * @return array<string, string>
     */
    private function desdePosstock(array $lineas): array
    {
        return ['pulsado' => 'pedidoDesdePosstock', 'idProveedor' => ':p1', 'lineas' => (string) json_encode(array_map(static fn($l) => ['idArticulo' => $l[0], 'unidades' => $l[1]], $lineas))];
    }

    /**
     * El proveedor y tres productos suyos: pera (coste de proveedor 3), manzana y kiwi.
     *
     * @return list<string>
     */
    private function tresProductosDelProveedor(): array
    {
        return array_merge($this->proveedorYArticulo(), [
            "INSERT INTO articulos (iva, articulo_name, estado, fecha_creado, ultimoCoste, tipo) VALUES (4, 'Manzana de compra', 'Activo', NOW(), 1, 'unidad')",
            "INSERT INTO articulos (iva, articulo_name, estado, fecha_creado, ultimoCoste, tipo) VALUES (4, 'Kiwi de compra', 'Activo', NOW(), 1.5, 'unidad')",
            "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado) VALUES (:a1, :p1, 'PER-1', 3, NOW(), 'Activo')",
        ]);
    }

    /**
     * @param list<array{0: string, 1: float, 2: string}> $esperadas
     * @param array<string, string> $ids
     * @return list<array{0: string, 1: float, 2: string}>
     */
    private function lineas(array $esperadas, array $ids): array
    {
        return array_map(static fn($l) => [$ids[$l[0]], $l[1], $l[2]], $esperadas);
    }

    /** @return list<array{0: string, 1: float, 2: string}> El producto, las unidades y el estado de cada línea del temporal. */
    private function resumenLineas(array $temporal): array
    {
        return array_map(static fn($l) => [(string) $l['idArticulo'], (float) $l['nunidades'], (string) $l['estado']], json_decode((string) $temporal['Productos'], true));
    }

    /** @return list<string> */
    private function dosPedidosGuardados(): array
    {
        return array_merge($this->pedidoGuardado(), [
            "INSERT INTO pedprot (Numpedpro, Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (902, 0, '2026-02-03', :tienda, :usuario, :p1, 'Guardado', 10, 10.4)",
        ]);
    }

    /**
     * Un pedido guardado con dos líneas: una pera con coste de proveedor 3 —en el pedido, a 2— y una ciruela de baja.
     *
     * @return list<string>
     */
    private function pedidoParaRepetir(): array
    {
        return array_merge($this->pedidoGuardado(), [
            "INSERT INTO articulos (iva, articulo_name, estado, fecha_creado, ultimoCoste, tipo) VALUES (4, 'Ciruela de baja', 'Baja', NOW(), 1, 'unidad')",
            "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado) VALUES (:a1, :p1, 'PER-1', 3, NOW(), 'Activo')",
            "INSERT INTO pedprolinea (idpedpro, Numpedpro, idArticulo, cref, ref_prov, ccodbar, cdetalle, ncant, nunidades, costeSiva, iva, nfila, estadoLinea) VALUES (:ped1, 901, :a1, '', 'PER-1', '', 'Pera de compra', 5, 5, 2, 4, 1, 'Activo')",
            "INSERT INTO pedprolinea (idpedpro, Numpedpro, idArticulo, cref, ref_prov, ccodbar, cdetalle, ncant, nunidades, costeSiva, iva, nfila, estadoLinea) VALUES (:ped1, 901, :a2, '', '', '', 'Ciruela de baja', 2, 2, 1, 4, 2, 'Activo')",
        ]);
    }
}
