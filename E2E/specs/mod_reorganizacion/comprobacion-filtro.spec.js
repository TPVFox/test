/**
 * Recorrido: la comprobación del ejercicio vigente con un filtro elegido en el modal del listado, con
 * las cajas y el catálogo de familias del cierre de stock anual.
 * El resultado dice qué familias se filtraron y cuántos productos dieron.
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

  /** Elige en el catálogo de familias del cierre la que ocupa la posición dada y devuelve su nombre. */
  async function elegirEnElCatalogo(page, posicion) {
    await page.click('#btnCatalogoFamiliasComprobacionStock');
    const elegir = page.locator('button[onclick*="seleccionarFamilia"]:visible');
    await expect(elegir.first()).toBeVisible({ timeout: 15000 });
    test.skip((await elegir.count()) <= posicion, 'No hay familias suficientes en este entorno.');
    await elegir.nth(posicion).click();
    await expect(page.locator('#Familia')).not.toHaveValue('');
    return page.inputValue('#Familia');
  }

  test('T1 con dos familias añadidas, el resultado las nombra con su número de productos', async ({ page }) => {
    await page.click('#boton-comprobacion-stock');
    await page.check('#radioComprobacionVigente');

    // La primera se añade a la lista; la segunda se queda en la caja, que también cuenta.
    const primera = await elegirEnElCatalogo(page, 0);
    await page.click('#btnAgregarFamiliaComprobacionStock');
    await expect(page.locator('#listaFiltroComprobacionStock')).toContainText(primera);
    const segunda = await elegirEnElCatalogo(page, 1);

    await page.click('#btnComprobacionStockIniciar');

    const contexto = page.locator('#contextoComprobacionStockVigente');
    await expect(contexto).toBeVisible({ timeout: 60000 });
    await expect(contexto).toContainText('Filtro: Familias');
    await expect(contexto).toContainText(primera);
    await expect(contexto).toContainText(segunda);
    await expect(contexto).toContainText(/\(\d+ productos\)/);
  });
});
