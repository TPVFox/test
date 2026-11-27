/**
 * Recorrido: la comprobación del ejercicio vigente con un filtro elegido en el modal del listado, con
 * las cajas y el catálogo de familias del cierre de stock anual.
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

    // La familia se elige con el catálogo del cierre de stock anual, desde el propio modal.
    await page.click('#btnCatalogoFamiliasComprobacionStock');
    const elegir = page.locator('button[onclick*="seleccionarFamilia"]:visible');
    await expect(elegir.first()).toBeVisible({ timeout: 15000 });
    await elegir.first().click();
    const nombre = await page.inputValue('#Familia');
    expect(nombre).not.toBe('');
    expect(await page.inputValue('#id_familia')).not.toBe('');

    await page.click('#btnComprobacionStockIniciar');

    const contexto = page.locator('#contextoComprobacionStockVigente');
    await expect(contexto).toBeVisible({ timeout: 60000 });
    await expect(contexto).toContainText('Filtro:');
    await expect(contexto).toContainText('Familia ' + nombre);
    await expect(contexto).toContainText(/\(\d+ productos\)/);
  });
});
