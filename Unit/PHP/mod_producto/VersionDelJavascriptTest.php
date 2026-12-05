<?php

/**
 * Los JavaScript de `mod_producto` que cambian con el programa se cargan con la versión de su fichero (`?v=` y
 * `filemtime`): sin ella, el navegador puede seguir con la copia antigua tras actualizar (`TQB/CC-2026-015`).
 *
 * Recorre las pantallas de `modulos/` y mira cada etiqueta `<script src>` de esos ficheros.
 */

declare(strict_types=1);

namespace TPVFox\Test\Unit\ModProducto;

use PHPUnit\Framework\TestCase;

final class VersionDelJavascriptTest extends TestCase
{
    /** @comportamiento Toda etiqueta que carga `funciones.js` o `js/AccionesDirectas.js` de `mod_producto` lleva `?v=` con `filemtime`. */
    public function test_cadaEtiquetaDeLosJavascriptDeProductoLlevaSuVersion(): void
    {
        $sinVersion = [];
        $total = 0;
        $recorrido = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(RUTA_TPVFOX . '/modulos', \FilesystemIterator::SKIP_DOTS));
        foreach ($recorrido as $fichero) {
            if ($fichero->getExtension() !== 'php') {
                continue;
            }
            foreach (file($fichero->getPathname()) as $numero => $linea) {
                if (!preg_match('#<script[^>]*src=[^>]*mod_producto/(js/AccionesDirectas|funciones)\.js#', $linea)) {
                    continue;
                }
                $total++;
                if (!str_contains($linea, 'filemtime')) {
                    $sinVersion[] = substr($fichero->getPathname(), strlen(RUTA_TPVFOX) + 1) . ':' . ($numero + 1);
                }
            }
        }

        self::assertGreaterThan(10, $total, 'No se encontró ninguna etiqueta: el recorrido está mal');
        self::assertSame([], $sinVersion);
    }
}
