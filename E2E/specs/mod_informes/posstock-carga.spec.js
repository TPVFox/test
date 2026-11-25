/**
 * La pantalla de POSStock en el navegador: que su JavaScript, repartido en módulos, se carga con la
 * fecha de cada fichero y deja sus funciones listas, y que el botón del CSV ofrece los grupos de columnas.
 *
 * El recorrido solo lee: abre la página y no genera ningún informe.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../fixtures/autenticacion');

test.describe('POSStock — carga de la pantalla', () => {
  test('T1 el JavaScript se carga con la fecha de cada fichero y sin errores', {
    tag: ['@estado-actual'],
    annotation: [
      { type: 'Comportamiento', description: 'La página declara un mapa con la fecha de cada módulo de JavaScript; el navegador pide cada módulo con su fecha, y las funciones de la pantalla quedan disponibles sin errores.' },
    ],
  }, async ({ page }) => {
    const errores = [];
    const pedidos = [];
    page.on('pageerror', (error) => errores.push(String(error)));
    page.on('request', (peticion) => {
      if (/mod_informes\/.*\.js/.test(peticion.url())) pedidos.push(peticion.url());
    });

    await iniciarSesion(page, 'modulos/mod_informes/POSStock.php');
    await page.waitForFunction(() => typeof window.exportarPOSStockCSV === 'function');

    expect(errores).toEqual([]);
    expect(await page.locator('script[type="importmap"]').count()).toBe(1);
    const modulos = pedidos.filter((url) => /informes\/(posstock|shared|classic)\//.test(url));
    expect(modulos.length).toBeGreaterThanOrEqual(9);
    for (const url of pedidos) {
      expect(url).toMatch(/\.js\?v=\d+$/);
    }
    expect(await page.evaluate(() => typeof window.posstockGenerar)).toBe('function');
  });

  test('T2 el botón del CSV ofrece los seis grupos de columnas, todos marcados', {
    tag: ['@estado-actual'],
    annotation: [
      { type: 'Comportamiento', description: 'El desplegable del botón del CSV tiene una casilla por grupo de columnas, y todas vienen marcadas.' },
    ],
  }, async ({ page }) => {
    await iniciarSesion(page, 'modulos/mod_informes/POSStock.php');

    const casillas = page.locator('#posstockColumnasCsv input.posstockColumnaCsv');
    await expect(casillas).toHaveCount(6);
    expect(await casillas.evaluateAll((lista) => lista.map((casilla) => [casilla.value, casilla.checked]))).toEqual([
      ['stock', true], ['entradas', true], ['ventas', true], ['pedido', true], ['mermas', true], ['ultimo_pedido', true],
    ]);
  });
});
