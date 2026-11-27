/**
 * Recorrido: la comprobación del ejercicio vigente con un filtro elegido en el modal del listado.
 * El resultado dice qué familia se filtró y cuántos productos dio.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../fixtures/autenticacion');
const { execFileSync } = require('child_process');

// Las tres acciones de la comprobación en la vista del listado, como las deja «Reorganizar permisos».
function darLasAccionesDeLaComprobacion(ejercicio) {
  execFileSync('php', [require('path').resolve(__dirname, '../../../support/preparar-e2e-comprobacion.php'), 'permisos', ejercicio], { stdio: 'pipe' });
}

test.describe('Comprobación de existencias — filtro del ejercicio vigente', () => {
  test.beforeEach(async ({ page }) => {
    darLasAccionesDeLaComprobacion('vigente');
    await iniciarSesion(page, 'modulos/mod_reorganizacion/ListadoReorganizar.php');
  });

  test('T1 con una familia elegida, el resultado la nombra con su número de productos', async ({ page }) => {
    await page.click('#boton-comprobacion-stock');
    await page.check('#radioComprobacionVigente');

    // El desplegable tiene que estar; solo se salta si el entorno no tiene familias que elegir.
    await expect(page.locator('#selectFamiliaComprobacionStock')).toBeAttached();
    const familias = page.locator('#selectFamiliaComprobacionStock option');
    test.skip((await familias.count()) < 2, 'No hay familias en este entorno: nada que filtrar.');
    const familia = familias.nth(1);
    const nombre = (await familia.textContent()).replace(/^(— )+/, '').trim();
    await page.selectOption('#selectFamiliaComprobacionStock', { index: 1 });

    await page.click('#btnComprobacionStockIniciar');

    const contexto = page.locator('#contextoComprobacionStockVigente');
    await expect(contexto).toBeVisible({ timeout: 60000 });
    await expect(contexto).toContainText('Filtro:');
    await expect(contexto).toContainText('Familia ' + nombre);
    await expect(contexto).toContainText(/\(\d+ productos\)/);
  });
});
