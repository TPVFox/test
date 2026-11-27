/**
 * Recorrido 1: la comprobación del ejercicio vigente desde el listado de la reorganización —el
 * modal, el bucle por lotes y su resultado—, el filtro y la descarga del fichero de intercambio.
 */

const { test, expect } = require('@playwright/test');
const fs = require('fs');
const { iniciarSesion } = require('../../fixtures/autenticacion');
const { execFileSync } = require('child_process');

// Las tres acciones de la comprobación en la vista del listado, como las deja «Reorganizar permisos».
function darLasAccionesDeLaComprobacion(ejercicio) {
  execFileSync('php', [require('path').resolve(__dirname, '../../../support/preparar-e2e-comprobacion.php'), 'permisos', ejercicio], { stdio: 'pipe' });
}

test.describe('Comprobación de existencias — ejercicio vigente', () => {
  test.beforeEach(async ({ page }) => {
    darLasAccionesDeLaComprobacion('vigente');
    await iniciarSesion(page, 'modulos/mod_reorganizacion/ListadoReorganizar.php');
  });

  /** Abre el modal desde el listado, elige el vigente y lanza el bucle; espera a que termine. */
  async function comprobarElVigente(page, { estricto = false } = {}) {
    await page.click('#boton-comprobacion-stock');
    await page.check('#radioComprobacionVigente');
    if (estricto) {
      await page.check('#chkComprobacionStockModoEstricto');
    }
    await page.click('#btnComprobacionStockIniciar');
    await expect(page.locator('#tablaComprobacionStockVigente')).toBeVisible({ timeout: 60000 });
  }

  test('T1 la comprobación del ejercicio vigente se lanza desde el listado y pinta su resultado', async ({ page }) => {
    await comprobarElVigente(page);
    await expect(page.locator('#bar-comprobacion-stock')).toContainText('100');
  });

  test('T2 el fichero descargado contiene las mismas filas que el filtro aplicado en pantalla', async ({ page }) => {
    await comprobarElVigente(page);

    const filas = page.locator('.chkComprobacionStockVigenteArticulo');
    const total = await filas.count();
    test.skip(total === 0, 'No hay productos con existencia negativa en este entorno: nada que filtrar.');

    // Excluimos el primer artículo del filtro; el resto queda incluido.
    const idExcluido = await filas.first().getAttribute('value');
    await filas.first().uncheck();

    const idsIncluidos = [];
    for (let i = 1; i < total; i++) {
      idsIncluidos.push(await filas.nth(i).getAttribute('value'));
    }

    const [download] = await Promise.all([
      page.waitForEvent('download'),
      page.click('#btnComprobacionStockExportar'),
    ]);
    const ruta = await download.path();
    const xml = fs.readFileSync(ruta, 'utf-8');

    // Hasta qué fecha se leyó el ejercicio, que es lo que sitúa las existencias que
    // el fichero declara cuando el otro ejercicio lo admite semanas después.
    expect(xml).toMatch(/<FechaCorte>\d{4}-\d{2}-\d{2}<\/FechaCorte>/);
    expect(xml).not.toContain('<IdArticulo>' + idExcluido + '</IdArticulo>');
    for (const id of idsIncluidos) {
      expect(xml).toContain('<IdArticulo>' + id + '</IdArticulo>');
    }
  });

  test('T3 el modo estricto se elige en el modal y la comprobación se lanza con él', async ({ page }) => {
    await comprobarElVigente(page, { estricto: true });
    await expect(page.locator('#areaComprobacionStock')).toContainText('estricto');
  });
});
