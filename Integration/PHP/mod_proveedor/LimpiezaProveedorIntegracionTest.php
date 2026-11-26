<?php

/**
 * Limpiar un proveedor (`modulos/mod_proveedor/tareas.php`, órdenes `comprobarLimpiezaProveedor` y
 * `limpiarProveedor`, y la ficha `proveedor.php`): sin documentos en el ejercicio, el administrador le quita
 * sus productos y sus costes y lo deja como hueco disponible.
 *
 * Cada petición se ejecuta en un PHP aparte, desde la carpeta del módulo, con la sesión del usuario de
 * pruebas o sin ella y del grupo que pida el caso, y una transacción en la conexión que usan las clases,
 * que se deshace al terminar. La base se prepara antes de volver a leer los permisos: así un caso da el
 * permiso `Limpiar` a quien no es administrador.
 *
 * La limpieza abre su propia transacción, y un `START TRANSACTION` dentro de otra confirma la anterior:
 * estos casos no se aíslan por transacción y borran al terminar lo que sembraron —los proveedores y sus
 * documentos, los productos que empiezan por «Limpieza», las incidencias y los permisos que dejaron—
 * (`docs/escribir-pruebas.md`).
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProveedor;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class LimpiezaProveedorIntegracionTest extends CasoIntegracion
{
    private const ADMINISTRADOR = '9';

    private const OTRO_GRUPO = '1';

    private int $idUsuario;

    private int $idTienda;

    protected bool $aislarPorTransaccion = false;

    /** @var list<int> */
    private array $proveedores = [];

    private int $ultimaIncidencia;

    private int $ultimoPermiso;

    private ?int $permisoLimpiarAntes = null;

    protected function setUp(): void
    {
        parent::setUp();
        $siembra = new Siembra($this->db);
        $this->idUsuario = $siembra->usuarioPorDefecto();
        $this->idTienda = $siembra->tiendaPorDefecto();
        $this->ultimaIncidencia = (int) $this->db->query('SELECT IFNULL(MAX(id), 0) FROM modulo_incidencia')->fetch_row()[0];
        $this->ultimoPermiso = (int) $this->db->query('SELECT IFNULL(MAX(id), 0) FROM permisos')->fetch_row()[0];
        // El permiso de limpiar que el usuario tuviera antes del caso, para devolvérselo al terminar
        $fila = $this->db->query("SELECT permiso FROM permisos WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_proveedor' AND accion = 'Limpiar'")->fetch_row();
        $this->permisoLimpiarAntes = $fila === null ? null : (int) $fila[0];
    }

    protected function tearDown(): void
    {
        // El del cierre de stock ya estaba en la base: no se siembra ni se borra
        $sembrados = array_diff(array_unique($this->proveedores), [$this->proveedorDelCierre()]);
        $proveedores = implode(',', $sembrados ?: [0]);
        foreach (['pedprotemporales', 'pedprot', 'albproltemporales', 'albprot', 'facproltemporales', 'facprot'] as $tabla) {
            $this->db->query("DELETE FROM $tabla WHERE idProveedor IN ($proveedores)");
        }
        $this->db->query("DELETE FROM articulosProveedores WHERE idProveedor IN ($proveedores) OR idArticulo IN (SELECT idArticulo FROM articulos WHERE articulo_name LIKE 'Limpieza %')");
        $this->db->query("DELETE FROM articulos WHERE articulo_name LIKE 'Limpieza %'");
        $this->db->query("DELETE FROM proveedores WHERE idProveedor IN ($proveedores)");
        $this->db->query("DELETE FROM modulo_incidencia WHERE id > {$this->ultimaIncidencia}");
        $this->db->query("DELETE FROM permisos WHERE id > {$this->ultimoPermiso}");
        // Cada caso quita el permiso de limpiar del usuario y pone el suyo: se le devuelve el que tenía
        $queda = $this->db->query("SELECT COUNT(*) FROM permisos WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_proveedor' AND accion = 'Limpiar'")->fetch_row()[0];
        if ($this->permisoLimpiarAntes !== null && (int) $queda === 0) {
            $this->db->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES ({$this->idUsuario}, 'mod_proveedor', 'ListaProveedores.php', 'Limpiar', {$this->permisoLimpiarAntes})");
        }
        parent::tearDown();
    }

    /** @comportamiento Sin sesión, ni comprobar ni limpiar se atienden, y el proveedor queda como estaba. */
    public function test_sinSesionNoSeLimpia(): void
    {
        $peticion = $this->ejecutar('tareas.php', $this->limpiar(), $this->conProductos(), null);

        self::assertSame('No autenticado', json_decode(explode("\n", $peticion['html'])[0], true)['error']);
        self::assertSame(['Huerta Prueba', '1', '2'], [$peticion['consultas']['nombre'], $peticion['consultas']['principales'], $peticion['consultas']['relaciones']]);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group alto
     *
     * @que-ocurre-hoy No hay forma de limpiar un proveedor: la orden no existe.
     * @que-deberia-ocurrir Que sin el permiso `Limpiar` se rechace y nada cambie.
     * @por-que-ocurre La limpieza es nueva (`TQO/CC-2026-003`).
     * @como-deberia-funcionar Pedir el permiso antes de limpiar.
     */
    public function test_sinElPermisoNoSeLimpia(): void
    {
        $peticion = $this->ejecutar('tareas.php', $this->limpiar(), $this->conProductos(), self::OTRO_GRUPO);

        self::assertArrayHasKey('error', $this->respuesta($peticion));
        self::assertSame(['Huerta Prueba', '1', '2'], [$peticion['consultas']['nombre'], $peticion['consultas']['principales'], $peticion['consultas']['relaciones']]);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group alto
     *
     * @que-ocurre-hoy No hay forma de limpiar un proveedor.
     * @que-deberia-ocurrir Que el permiso `Limpiar` concedido a quien no es administrador no le sirva.
     * @por-que-ocurre La limpieza es nueva; el permiso no es accesible (Responsable de Calidad, 2026-11-25).
     * @como-deberia-funcionar Pedir el permiso y, además, el grupo 9.
     */
    public function test_conElPermisoSinSerAdministradorNoSeLimpia(): void
    {
        $peticion = $this->ejecutar('tareas.php', $this->limpiar(), $this->conProductos(), self::OTRO_GRUPO, 1);

        self::assertArrayHasKey('error', $this->respuesta($peticion));
        self::assertSame(['Huerta Prueba', '1', '2'], [$peticion['consultas']['nombre'], $peticion['consultas']['principales'], $peticion['consultas']['relaciones']]);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group alto
     *
     * @que-ocurre-hoy No hay forma de limpiar un proveedor.
     * @que-deberia-ocurrir Que con un pedido, un albarán o una factura del ejercicio —o un temporal—, ni la
     *   comprobación ni la limpieza lo permitan, y digan qué documento tiene.
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar Contar los documentos de las seis tablas antes de limpiar.
     *
     * @dataProvider documentos
     */
    public function test_conUnDocumentoDelEjercicioNoSeLimpia(string $documento, string $palabra): void
    {
        $preparacion = [...$this->conProductos(), ...$this->documento($documento)];

        $comprobar = $this->ejecutar('tareas.php', $this->comprobar(), $preparacion);
        $limpiar = $this->ejecutar('tareas.php', $this->limpiar(), $preparacion);

        self::assertStringContainsString($palabra, $this->respuesta($comprobar)['error'] ?? '');
        self::assertStringContainsString($palabra, $this->respuesta($limpiar)['error'] ?? '');
        self::assertSame(['Huerta Prueba', '1', '2'], [$limpiar['consultas']['nombre'], $limpiar['consultas']['principales'], $limpiar['consultas']['relaciones']]);
    }

    /** @return array<string, array{string, string}> */
    public static function documentos(): array
    {
        return [
            'un pedido' => ['pedprot', 'pedido'],
            'un pedido temporal' => ['pedprotemporales', 'pedido'],
            'un albarán' => ['albprot', 'albarán'],
            'un albarán temporal' => ['albproltemporales', 'albarán'],
            'una factura' => ['facprot', 'factura'],
            'una factura temporal' => ['facproltemporales', 'factura'],
        ];
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group alto
     *
     * @que-ocurre-hoy No hay forma de limpiar un proveedor.
     * @que-deberia-ocurrir Que la limpieza compruebe otra vez los documentos, aunque se haya comprobado antes:
     *   un albarán que entra entre las dos órdenes la detiene.
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar Volver a contar los documentos dentro de la transacción de la limpieza.
     */
    public function test_unDocumentoQueEntraDespuesDeComprobarDetieneLaLimpieza(): void
    {
        $comprobar = $this->ejecutar('tareas.php', $this->comprobar(), $this->conProductos());
        $limpiar = $this->ejecutar('tareas.php', $this->limpiar(), [...$this->conProductos(), ...$this->documento('albprot')]);

        self::assertArrayNotHasKey('error', $this->respuesta($comprobar));
        self::assertArrayHasKey('error', $this->respuesta($limpiar));
        self::assertSame('Huerta Prueba', $limpiar['consultas']['nombre']);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group medio
     *
     * @que-ocurre-hoy No hay forma de limpiar un proveedor.
     * @que-deberia-ocurrir Que el proveedor del cierre de stock anual de la configuración no se limpie.
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar Leer el proveedor del cierre como lo lee el cierre, y rechazarlo.
     */
    public function test_elProveedorDelCierreDeStockNoSeLimpia(): void
    {
        $id = $this->proveedorDelCierre();
        $preparacion = ["INSERT IGNORE INTO proveedores (idProveedor, nombrecomercial, razonsocial, nif, direccion, fecha_creado, estado) VALUES ($id, 'Cierre', 'Cierre SL', 'B70000009', 'Rúa 1', '2020-01-01', 'Activo')", "SET @p = $id"];

        $peticion = $this->ejecutar('tareas.php', $this->limpiar(), $preparacion, self::ADMINISTRADOR, null, ['estado' => "SELECT estado FROM proveedores WHERE idProveedor = $id"]);

        self::assertStringContainsString('cierre de stock', $this->respuesta($peticion)['error'] ?? '');
        self::assertNotSame('inactivo', $peticion['consultas']['estado']);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group bajo
     *
     * @que-ocurre-hoy No hay forma de limpiar un proveedor.
     * @que-deberia-ocurrir Que limpiar un proveedor que no existe lo diga.
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar Comprobar que existe antes de nada.
     */
    public function test_unProveedorQueNoExisteLoDice(): void
    {
        $peticion = $this->ejecutar('tareas.php', ['pulsado' => 'comprobarLimpiezaProveedor', 'idProveedor' => '999999999']);

        self::assertStringContainsString('no existe', $this->respuesta($peticion)['error'] ?? '');
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group alto
     *
     * @que-ocurre-hoy No hay forma de saber qué quitaría la limpieza de un proveedor.
     * @que-deberia-ocurrir Que la comprobación diga cuántos productos lo tienen como principal y cuántos como
     *   asociado, sin cambiar nada.
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar Contarlos y responderlos.
     */
    public function test_comprobarDiceLoQueSeQuitariaSinCambiarNada(): void
    {
        $peticion = $this->ejecutar('tareas.php', $this->comprobar(), $this->conProductos());

        self::assertSame([1, 1], [$this->respuesta($peticion)['principales'] ?? null, $this->respuesta($peticion)['asociados'] ?? null]);
        self::assertSame(['Huerta Prueba', '1', '2'], [$peticion['consultas']['nombre'], $peticion['consultas']['principales'], $peticion['consultas']['relaciones']]);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group alto
     *
     * @que-ocurre-hoy Un proveedor que ya no se usa se deja inactivo con sus productos y sus costes: quien
     *   tome su número los hereda.
     * @que-deberia-ocurrir Que limpiarlo le quite sus productos y sus costes, vacíe sus datos y lo deje
     *   inactivo, «Baja», «Hueco disponible».
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar En una transacción, quitar sus relaciones y dejarlo como hueco disponible.
     */
    public function test_limpiarDejaElProveedorComoHuecoDisponible(): void
    {
        $peticion = $this->ejecutar('tareas.php', $this->limpiar(), $this->conProductos(), self::ADMINISTRADOR, null, [
            'datos' => "SELECT CONCAT_WS('|', nombrecomercial, razonsocial, estado, nif, direccion, IFNULL(telefono, ''), IFNULL(email, ''), IFNULL(registro_sanitario, '')) FROM proveedores WHERE idProveedor = @p",
        ]);

        self::assertArrayNotHasKey('error', $this->respuesta($peticion));
        self::assertSame(['0', '0'], [$peticion['consultas']['principales'], $peticion['consultas']['relaciones']]);
        self::assertSame('Baja|Hueco disponible|inactivo|||||', $peticion['consultas']['datos']);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group alto
     *
     * @que-ocurre-hoy No hay forma de limpiar un proveedor.
     * @que-deberia-ocurrir Que limpiar uno no toque a otro proveedor de los mismos productos, ni los productos.
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar Borrar solo por el número del proveedor.
     */
    public function test_limpiarNoTocaOtrosProveedoresNiLosProductos(): void
    {
        $preparacion = [
            ...$this->conProductos(),
            ...$this->proveedor('otro', 'B70000002', 'Panadería Prueba'),
            "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado) VALUES (@principal, @otro, 'PAN-1', 1.10, '2031-01-01', 'Activo')",
        ];

        $peticion = $this->ejecutar('tareas.php', $this->limpiar(), $preparacion, self::ADMINISTRADOR, null, [
            'delOtro' => 'SELECT COUNT(*) FROM articulosProveedores WHERE idProveedor = @otro',
            'productos' => 'SELECT COUNT(*) FROM articulos WHERE idArticulo IN (@principal, @asociado)',
            'otro' => 'SELECT nombrecomercial FROM proveedores WHERE idProveedor = @otro',
        ]);

        self::assertSame(['1', '2', 'Panadería Prueba'], [$peticion['consultas']['delOtro'], $peticion['consultas']['productos'], $peticion['consultas']['otro']]);
        self::assertSame(['0', '0'], [$peticion['consultas']['principales'], $peticion['consultas']['relaciones']]);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group medio
     *
     * @que-ocurre-hoy No queda constancia de quién cambia un proveedor ni de lo que tenía.
     * @que-deberia-ocurrir Que limpiar deje una incidencia con quién era el proveedor y lo que se quitó.
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar Añadir la incidencia en la misma transacción.
     */
    public function test_limpiarDejaUnaIncidenciaConLoQuitado(): void
    {
        $peticion = $this->ejecutar('tareas.php', $this->limpiar(), $this->conProductos(), self::ADMINISTRADOR, null, [
            'incidencia' => "SELECT CAST(datos AS CHAR) FROM modulo_incidencia WHERE dedonde = 'mod_proveedores' ORDER BY id DESC LIMIT 1",
            'usuario' => "SELECT id_usuario FROM modulo_incidencia WHERE dedonde = 'mod_proveedores' ORDER BY id DESC LIMIT 1",
        ]);

        $datos = (string) $peticion['consultas']['incidencia'];
        self::assertStringContainsString('Huerta Prueba', $datos);
        self::assertStringContainsString('B70000001', $datos);
        self::assertStringContainsString('TOM-1', $datos);
        self::assertSame((string) $this->idUsuario, $peticion['consultas']['usuario']);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/tareas.php
     *
     * @group defecto
     * @group limpieza
     * @group medio
     *
     * @que-ocurre-hoy No hay forma de limpiar un proveedor.
     * @que-deberia-ocurrir Que con muchos productos la incidencia quepa y la limpieza se haga.
     * @por-que-ocurre Los datos de una incidencia caben en 10.000 bytes.
     * @como-deberia-funcionar Si lo quitado no cabe, guardar los números de los productos y el recuento.
     */
    public function test_conMuchosProductosLaIncidenciaCabe(): void
    {
        $preparacion = [
            ...$this->proveedor('p', 'B70000001'),
            "INSERT INTO articulos (articulo_name, estado, fecha_creado, ultimoCoste, tipo, iva, idProveedor, costepromedio, beneficio)"
                . " SELECT CONCAT('Limpieza muchos ', a.n * 100 + b.n * 10 + c.n), 'Activo', '2020-01-01', 1, 'unidad', 21, @p, 1, 0"
                . " FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a,"
                . " (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b,"
                . " (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4) c",
            "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado)"
                . " SELECT idArticulo, @p, CONCAT('REFERENCIA-LARGA-', idArticulo), 1.25, '2031-01-01', 'Activo' FROM articulos WHERE articulo_name LIKE 'Limpieza muchos %'",
        ];

        $peticion = $this->ejecutar('tareas.php', $this->limpiar(), $preparacion, self::ADMINISTRADOR, null, [
            'incidencias' => "SELECT COUNT(*) FROM modulo_incidencia WHERE dedonde = 'mod_proveedores' AND CAST(datos AS CHAR) LIKE '%Huerta Prueba%'",
        ]);

        self::assertArrayNotHasKey('error', $this->respuesta($peticion));
        self::assertSame(['0', '0', '1'], [$peticion['consultas']['principales'], $peticion['consultas']['relaciones'], $peticion['consultas']['incidencias']]);
    }

    /**
     * @codigo-afectado modulos/mod_proveedor/proveedor.php
     *
     * @group defecto
     * @group limpieza
     * @group alto
     *
     * @que-ocurre-hoy La ficha no ofrece limpiar el proveedor.
     * @que-deberia-ocurrir Que la ofrezca al administrador, y no a quien no lo es aunque tenga el permiso.
     * @por-que-ocurre La limpieza es nueva.
     * @como-deberia-funcionar Pintar el botón con el permiso `Limpiar` y el grupo 9.
     */
    public function test_laFichaSoloOfreceLimpiarAlAdministrador(): void
    {
        $administrador = $this->ejecutar('proveedor.php', [], $this->conProductos(), self::ADMINISTRADOR, null, [], ['id' => '{@p}', 'accion' => 'ver']);
        $otro = $this->ejecutar('proveedor.php', [], $this->conProductos(), self::OTRO_GRUPO, 1, [], ['id' => '{@p}', 'accion' => 'ver']);

        self::assertStringContainsString('comprobarLimpiezaProveedor(', $administrador['html']);
        self::assertStringNotContainsString('comprobarLimpiezaProveedor(', $otro['html']);
    }

    /** @return array<string, string> */
    private function comprobar(): array
    {
        return ['pulsado' => 'comprobarLimpiezaProveedor', 'idProveedor' => '{@p}'];
    }

    /** @return array<string, string> */
    private function limpiar(): array
    {
        return ['pulsado' => 'limpiarProveedor', 'idProveedor' => '{@p}'];
    }

    /**
     * Un proveedor `@p` con un producto del que es el principal (`@principal`, con su coste) y otro del que
     * es solo asociado (`@asociado`).
     *
     * @return list<string>
     */
    private function conProductos(): array
    {
        return [
            ...$this->proveedor('p', 'B70000001', 'Huerta Prueba'),
            ...$this->articulo('principal', 'Limpieza tomate', '@p'),
            ...$this->articulo('asociado', 'Limpieza pimiento', 'NULL'),
            "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado) VALUES (@principal, @p, 'TOM-1', 2.10, '2031-01-01', 'Activo')",
            "INSERT INTO articulosProveedores (idArticulo, idProveedor, crefProveedor, coste, fechaActualizacion, estado) VALUES (@asociado, @p, 'PIM-1', 3.20, '2031-01-01', 'Activo')",
        ];
    }

    /** @return list<string> */
    private function proveedor(string $variable, string $nif, string $nombre = 'Huerta Prueba'): array
    {
        return [
            "INSERT INTO proveedores (nombrecomercial, razonsocial, nif, direccion, telefono, email, fecha_creado, estado, registro_sanitario) VALUES ('$nombre', '$nombre SL', '$nif', 'Rúa do Porto 1', '986000001', 'huerta@prueba.test', '2020-01-01', 'Activo', 'RS-1')",
            "SET @$variable = LAST_INSERT_ID()",
        ];
    }

    /** @return list<string> */
    private function articulo(string $variable, string $nombre, string $principal): array
    {
        return [
            "INSERT INTO articulos (articulo_name, estado, fecha_creado, ultimoCoste, tipo, iva, idProveedor, costepromedio, beneficio) VALUES ('$nombre', 'Activo', '2020-01-01', 2, 'unidad', 21, $principal, 2, 0)",
            "SET @$variable = LAST_INSERT_ID()",
        ];
    }

    /** @return list<string> */
    private function documento(string $tabla): array
    {
        $comunes = "'2031-01-01', {$this->idTienda}, {$this->idUsuario}, @p";

        return match ($tabla) {
            'pedprot' => ["INSERT INTO pedprot (Numtemp_pedpro, Fecha, idTienda, idUsuario, idProveedor, estado, total_siniva, total) VALUES (1, $comunes, 'Guardado', 1, 1.21)"],
            'pedprotemporales' => ["INSERT INTO pedprotemporales (Fecha, idTienda, idUsuario, idProveedor, estadoPedPro) VALUES ($comunes, 'Abierto')"],
            'albprot' => ["INSERT INTO albprot (Numalbpro, Su_numero, Fecha, idTienda, idUsuario, idProveedor, estado, formaPago, entregado, total_siniva, total) VALUES (1, 'SU-1', $comunes, 'Guardado', 'Efectivo', 0, 1, 1.21)"],
            'albproltemporales' => ["INSERT INTO albproltemporales (Su_numero, Fecha, idTienda, idUsuario, idProveedor, estadoAlbPro) VALUES ('SU-1', $comunes, 'Abierto')"],
            'facprot' => ["INSERT INTO facprot (Numfacpro, Fecha, idTienda, idUsuario, idProveedor, estado, formaPago, entregado, total_siniva, total) VALUES (1, $comunes, 'Guardado', 'Efectivo', 0, 1, 1.21)"],
            'facproltemporales' => ["INSERT INTO facproltemporales (Fecha, idTienda, idUsuario, idProveedor, estadoFacPro) VALUES ($comunes, 'Abierto')"],
        };
    }

    /** El proveedor del cierre de stock anual, como lo lee `ClaseParametros`: la copia de la instalación primero. */
    private function proveedorDelCierre(): int
    {
        $carpeta = RUTA_TPVFOX . '/modulos/mod_reorganizacion';
        $fichero = is_file($carpeta . '/cache/parametros.xml') ? $carpeta . '/cache/parametros.xml' : $carpeta . '/parametros.xml';
        $xml = simplexml_load_file($fichero);
        $nodo = $xml->xpath('//cierre_stock_anual//ajustes_globales/proveedor');

        return (int) $nodo[0]['id'];
    }

    /** @return array<string, mixed> */
    private function respuesta(array $peticion): array
    {
        $respuesta = json_decode(explode("\n", $peticion['html'])[0], true);

        return is_array($respuesta) ? $respuesta : [];
    }

    /**
     * Ejecuta la página o la petición de fondo en un PHP aparte y devuelve lo que pinta, sus avisos y las
     * consultas pedidas al terminar —siempre, el nombre del proveedor `@p` y cuántos productos lo tienen como
     * principal y como asociado—. `$grupo` null es sin sesión; `$limpiar`, el permiso que se le fija.
     *
     * @param array<string, string> $post
     * @param list<string> $preparacion
     * @param array<string, string> $consultas
     * @param array<string, string> $get
     * @return array{html: string, errores: string, consultas: array<string, ?string>}
     */
    private function ejecutar(string $fichero, array $post, array $preparacion = [], ?string $grupo = self::ADMINISTRADOR, ?int $limpiar = null, array $consultas = [], array $get = []): array
    {
        $consultas += [
            'nombre' => 'SELECT nombrecomercial FROM proveedores WHERE idProveedor = @p',
            'principales' => 'SELECT COUNT(*) FROM articulos WHERE idProveedor = @p',
            'relaciones' => 'SELECT COUNT(*) FROM articulosProveedores WHERE idProveedor = @p',
            'idP' => 'SELECT @p',
            'idOtro' => 'SELECT @otro',
        ];
        $sesion = $grupo !== null ? [
            'estadoTpv' => 'Correcto',
            'usuarioTpv' => ['id' => (string) $this->idUsuario, 'group_id' => $grupo, 'login' => 'pruebas', 'nombre' => 'Usuario de pruebas'],
            'tiendaTpv' => ['idTienda' => (string) $this->idTienda, 'razonsocial' => 'Tienda de pruebas', 'NombreComercial' => 'Tienda', 'ano' => '2031',
                'direccion' => 'Rúa 1', 'nif' => 'B00000000', 'telefono' => '986000000'],
        ] : [];
        $guion = '$_SESSION = ' . var_export($sesion, true) . ';'
            . ' $_SERVER["REQUEST_METHOD"] = ' . var_export($post !== [] ? 'POST' : 'GET', true) . ';'
            . ' $_SERVER["DOCUMENT_ROOT"] = ""; $_SERVER["PHP_SELF"] = $_SERVER["REQUEST_URI"] = ' . var_export("/TPVFox/modulos/mod_proveedor/{$fichero}", true) . ';'
            . ' chdir(' . var_export(RUTA_TPVFOX . '/modulos/mod_proveedor', true) . ');'
            . ' require "./../../inicial.php";'
            . ' $BDTpv->begin_transaction();'
            . ' require_once $RutaServidor . $HostNombre . "/modulos/claseModeloP.php";'
            . ' ModeloP::usarConexion($BDTpv);'
            . ($grupo !== null ? ' new ClasePermisos($Usuario, $BDTpv);' : '')
            // El permiso Limpiar, como lo deja «Reorganizar permisos» al instalar: un usuario que ya tiene la vista no lo recibe solo
            . ($grupo !== null ? ' $BDTpv->query("DELETE FROM permisos WHERE idUsuario = ' . $this->idUsuario . ' AND modulo = \'mod_proveedor\' AND accion = \'Limpiar\'");'
                . ' $BDTpv->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES (' . $this->idUsuario . ', \'mod_proveedor\', \'ListaProveedores.php\', \'Limpiar\', ' . ($limpiar ?? ($grupo === self::ADMINISTRADOR ? 1 : 0)) . ')");' : '')
            . ' foreach (' . var_export($preparacion, true) . ' as $sql) { $BDTpv->query($sql); }'
            . ' $texto = ' . var_export(json_encode(['get' => $get, 'post' => $post]), true) . '; $valores = [];'
            . ' preg_match_all("/\\\\{@(\\\\w+)\\\\}/", $texto, $m); foreach (array_unique($m[1]) as $v) { $valores["{@$v}"] = (string) $BDTpv->query("SELECT @$v")->fetch_row()[0]; }'
            . ' $datos = json_decode(strtr($texto, $valores), true); $_GET = $datos["get"]; $_POST = $datos["post"];'
            . ($grupo !== null ? ' $ClasePermisos = $thisTpv->permisos = new ClasePermisos($Usuario, $BDTpv);' : '')
            . ' register_shutdown_function(function () use ($BDTpv) { $r = [];'
            . ' foreach (' . var_export($consultas, true) . ' as $n => $sql) { $res = $BDTpv->query($sql); $fila = $res ? $res->fetch_row() : null; $r[$n] = $fila === null || $fila[0] === null ? null : (string) $fila[0]; }'
            . ' echo "\n@@ESTADO@@" . json_encode(["consultas" => $r]); });'
            . ' include ' . var_export($fichero, true) . ';';

        $errores = (string) tempnam(sys_get_temp_dir(), 'limpieza');
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=0 -r ' . escapeshellarg($guion) . ' 2>' . escapeshellarg($errores), $salida);
        [$html, $estado] = array_pad(explode('@@ESTADO@@', implode("\n", $salida), 2), 2, 'null');
        $estado = json_decode($estado, true) ?? ['consultas' => []];
        $resultado = ['html' => trim($html), 'errores' => (string) file_get_contents($errores)] + $estado;
        unlink($errores);
        foreach (['idP', 'idOtro'] as $clave) {
            if (isset($resultado['consultas'][$clave]) && ctype_digit((string) $resultado['consultas'][$clave])) {
                $this->proveedores[] = (int) $resultado['consultas'][$clave];
            }
        }

        return $resultado;
    }
}
