<?php

/**
 * Aplicar un conteo al stock sin carreras y sin dejar transacciones abiertas (`TQB/CC-2026-015`): las comprobaciones de
 * «ya aplicado» y «aplicado abierto» se hacen dentro de la transacción y con las filas bloqueadas, y un error dentro de una
 * operación de la clase la deshace y deja la conexión como estaba.
 *
 * El bloqueo se comprueba por la forma de las sentencias y por su orden, no con dos conexiones a la vez: la carrera real
 * entre dos personas no se reproduce en esta prueba.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class AplicarConteoSeguroIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private Siembra $siembra;
    private int $tienda;
    private int $usuario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseArticulosStocks.php');
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->siembra = new Siembra($this->db);
        $this->tienda = $this->siembra->tiendaPorDefecto();
        $this->usuario = $this->siembra->usuarioPorDefecto();
    }

    /** Una hoja contada con un producto contado: 3 donde el programa tenía 5. */
    private function lineaContada(): int
    {
        $a = $this->siembra->articulo('Kiwi');
        $this->siembra->existenciaRegistrada($a, 5.0);
        $this->db->query("INSERT INTO stocksRegularizaciont (Fecha, idTienda, idUsuario, tipoConteo, estado) VALUES (NOW(), {$this->tienda}, {$this->usuario}, 'A mano', 'Contada')");
        $hoja = (int) $this->db->insert_id;
        $this->db->query("INSERT INTO stocksRegularizacion (idstocksRegularizaciont, idArticulo, idTienda, stockActual, stockFinal, estado) VALUES ({$hoja}, {$a}, {$this->tienda}, 5, 3, 'Contado')");

        return (int) $this->db->insert_id;
    }

    /** @return \ClaseHojasConteo Una clase que apunta cada sentencia que lanza, en orden. */
    private function hojasConRegistro(): \ClaseHojasConteo
    {
        return new class () extends \ClaseHojasConteo {
            /** @var list<string> */
            public array $sentencias = [];

            public function consulta($sql, $params = [])
            {
                $this->sentencias[] = (string) $sql;

                return parent::consulta($sql, $params);
            }
        };
    }

    /**
     * @comportamiento Aplicar comprueba lo que comprueba —el conteo ya aplicado, el aplicado abierto— después de abrir la
     *   transacción y bloqueando las filas, para que dos órdenes a la vez no sumen dos veces la misma diferencia.
     */
    public function test_aplicarComprobaDentroDeLaTransaccionYConLasFilasBloqueadas(): void
    {
        $linea = $this->lineaContada();
        $hojas = $this->hojasConRegistro();

        $respuesta = $hojas->aplicar($linea, 'Directo', $this->tienda, $this->usuario);

        self::assertTrue($respuesta['ok'] ?? false, json_encode($respuesta));
        $abre = null;
        foreach ($hojas->sentencias as $i => $sql) {
            if (str_contains($sql, '@@in_transaction')) {
                $abre = $i;
                break;
            }
        }
        self::assertNotNull($abre, 'La operación no abre su transacción');
        $despues = array_slice($hojas->sentencias, $abre);
        $bloqueadas = array_filter($despues, fn ($sql) => str_contains($sql, 'FOR UPDATE') && str_contains($sql, 'stocksRegularizacion'));
        self::assertGreaterThanOrEqual(3, count($bloqueadas), 'La línea, el conteo ya aplicado y los aplicados abiertos, bloqueados dentro de la transacción');
        $antes = array_slice($hojas->sentencias, 0, $abre);
        self::assertSame([], array_filter($antes, fn ($sql) => str_contains($sql, 'stocksRegularizacion')), 'Nada de la regularización se lee antes de la transacción');
    }

    /** @comportamiento Un conteo ya aplicado no se aplica otra vez, y el stock cambia una sola vez. */
    public function test_unConteoSeAplicaUnaSolaVez(): void
    {
        $linea = $this->lineaContada();
        $hojas = new \ClaseHojasConteo();

        $primera = $hojas->aplicar($linea, 'Directo', $this->tienda, $this->usuario);
        $segunda = $hojas->aplicar($linea, 'Directo', $this->tienda, $this->usuario);

        self::assertTrue($primera['ok'] ?? false, json_encode($primera));
        self::assertFalse($segunda['ok'] ?? true);
        $aplicados = (int) $this->db->query("SELECT COUNT(*) FROM stocksRegularizacion WHERE idConteo = {$linea}")->fetch_row()[0];
        self::assertSame(1, $aplicados);
    }

    /**
     * @comportamiento Un error dentro de una operación la deshace entera y no deja la transacción abierta: lo escrito antes
     *   del error no queda, el contador de puntos de guardado vuelve a 0 y la siguiente operación funciona.
     */
    public function test_unErrorDentroDeUnaOperacionLaDeshaceYNoDejaNadaAbierto(): void
    {
        $hojas = new \ClaseHojasConteo();
        $empezar = new \ReflectionMethod(\ClaseHojasConteo::class, 'empezarTransaccion');
        $empezar->setAccessible(true);
        $terminar = new \ReflectionMethod(\ClaseHojasConteo::class, 'terminarTransaccion');
        $terminar->setAccessible(true);

        // Como en cada operación de la clase: la excepción del trabajo se recoge y la transacción se termina con false.
        $punto = $empezar->invoke($hojas);
        $this->db->query("INSERT INTO modulos_configuracion (idusuario, nombre_modulo, configuracion, fecha) VALUES (0, 'marcador_prueba', '{}', NOW())");
        $respuesta = $terminar->invoke($hojas, $punto, false, 'Fallo de prueba');

        self::assertFalse($respuesta['ok'] ?? true, 'El error se devuelve como un rechazo, no se lanza');
        self::assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM modulos_configuracion WHERE nombre_modulo = 'marcador_prueba'")->fetch_row()[0]);
        $anidadas = new \ReflectionProperty(\ClaseHojasConteo::class, 'anidadas');
        $anidadas->setAccessible(true);
        self::assertSame(0, $anidadas->getValue($hojas));
        $despues = $terminar->invoke($hojas, $empezar->invoke($hojas), ['ok' => true], '');
        self::assertTrue($despues['ok'] ?? false);
    }
}
