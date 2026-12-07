<?php
/**
 * Los parámetros de la hoja de conteo (`TQB/CC-2026-058`): se leen de la sección `<conteo>` del `parametros.xml` de
 * `mod_producto` con `ClaseParametros`, que usa la copia de `cache/` si existe; sin la sección, valen los de respaldo
 * de la clase. Lo guardado del local sigue encima.
 *
 * Cada caso escribe su fichero en una carpeta temporal propia y lo pone en `$ficheroParametros`.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModProducto;

use TPVFox\Test\CasoIntegracion;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ParametrosConteoIntegracionTest extends CasoIntegracion
{
    protected bool $compartirConexionConElProducto = true;

    private string $carpeta;
    private \ClaseHojasConteo $hojas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_producto/clases/ClaseHojasConteo.php');
        $this->carpeta = sys_get_temp_dir() . '/parametros-conteo-' . bin2hex(random_bytes(4));
        mkdir($this->carpeta . '/cache', 0755, true);
        $this->db->query("DELETE FROM modulos_configuracion WHERE idusuario = 0 AND nombre_modulo = 'mod_producto_conteo'");
        $this->hojas = new \ClaseHojasConteo();
        $this->hojas->ficheroParametros = $this->carpeta . '/parametros.xml';
    }

    protected function tearDown(): void
    {
        foreach ([$this->carpeta . '/cache/parametros.xml', $this->carpeta . '/parametros.xml'] as $fichero) {
            if (is_file($fichero)) {
                unlink($fichero);
            }
        }
        rmdir($this->carpeta . '/cache');
        rmdir($this->carpeta);
        parent::tearDown();
    }

    private function escribir(string $fichero, string $dentro): void
    {
        file_put_contents($fichero, '<?xml version="1.0" encoding="utf-8"?><parametros>' . $dentro . '</parametros>');
    }

    /** @comportamiento Los parámetros del conteo se leen de la sección `<conteo>`. */
    public function test_seLeenDeLaSeccionConteo(): void
    {
        $this->escribir($this->carpeta . '/parametros.xml', '<conteo><reserva_conteo_minutos>25</reserva_conteo_minutos><reconteo_dias>14</reconteo_dias>'
            . '<imagenes_url>https://web.example/img</imagenes_url></conteo>');

        $configuracion = $this->hojas->configuracionConteo();

        self::assertSame(25, $configuracion['reserva_conteo_minutos']);
        self::assertSame(14, $configuracion['reconteo_dias']);
        self::assertSame('https://web.example/img', $configuracion['imagenes_url']);
    }

    /** @comportamiento Con copia en `cache/`, se lee la copia, como el resto de parámetros del producto. */
    public function test_conCopiaEnCacheSeLeeLaCopia(): void
    {
        $this->escribir($this->carpeta . '/parametros.xml', '<conteo><reserva_conteo_minutos>25</reserva_conteo_minutos></conteo>');
        $this->escribir($this->carpeta . '/cache/parametros.xml', '<conteo><reserva_conteo_minutos>40</reserva_conteo_minutos></conteo>');

        self::assertSame(40, $this->hojas->configuracionConteo()['reserva_conteo_minutos']);
    }

    /** @comportamiento Sin la sección `<conteo>` —una copia de `cache/` anterior—, valen los de respaldo de la clase. */
    public function test_sinLaSeccionValenLosDeRespaldo(): void
    {
        $this->escribir($this->carpeta . '/parametros.xml', '<configuracion><reserva_conteo_minutos>25</reserva_conteo_minutos></configuracion>');

        $configuracion = $this->hojas->configuracionConteo();

        self::assertSame(10, $configuracion['reserva_conteo_minutos']);
        self::assertSame(1, $configuracion['preguntar_ceros_pedido']);
        self::assertSame(1, $configuracion['max_aplicados_abiertos']);
        self::assertSame(7, $configuracion['reconteo_dias']);
        self::assertSame(30, $configuracion['reconteo_productos']);
    }
}
