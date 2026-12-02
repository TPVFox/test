/**
 * El disparo de las tareas al iniciar sesión: con el disparo activo en la configuración, la
 * primera página tras entrar pide la pasada en segundo plano, y las siguientes ya no.
 *
 * El administrador activa el disparo desde la pantalla de configuración, otra sesión inicia y se
 * cuentan sus peticiones a lazy.php; al terminar se deja el disparo como estaba. La respuesta de
 * lazy.php se sirve aquí: lo que se comprueba es que el navegador la pide; que lance la pasada lo
 * comprueba la integración. Corre al final, sola (proyecto «al-final»): mientras el disparo está
 * activo, cualquier inicio de sesión lanzaría las tareas.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../../fixtures/autenticacion');
const { LISTA } = require('../../../fixtures/tareasCron');

const CONFIGURACION = 'modulos/mod_tareas_cron/ConfiguracionTareas.php';

/** Marca o desmarca el disparo al iniciar sesión desde la pantalla de configuración. */
async function disparoAlIniciarSesion(page, activo) {
  await page.goto(CONFIGURACION);
  const casilla = page.locator('#disparo_sesion');
  if (activo) {
    await casilla.check();
  } else {
    await casilla.uncheck();
  }
  await page.getByRole('button', { name: 'Guardar' }).click();
  await page.waitForLoadState('domcontentloaded');
}

test.describe('Tareas programadas — al iniciar sesión', () => {
  test('T1 con el disparo activo, la primera página tras iniciar sesión pide la pasada y la siguiente no', {
    tag: ['@estado-actual', '@tareas', '@disparo'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'Las tareas no se lanzan al iniciar sesión.' },
      { type: 'Qué debería ocurrir', description: 'Que la primera página tras entrar pida lazy.php en segundo plano, una sola vez.' },
      { type: 'Por qué ocurre', description: 'No existe el disparo.' },
      { type: 'Cómo debería funcionar', description: 'El inicio de sesión deja una marca que la primera página consume con un script.' },
    ],
  }, async ({ browser }) => {
    const administracion = await browser.newContext();
    const pagina = await administracion.newPage();
    await iniciarSesion(pagina, LISTA);
    await disparoAlIniciarSesion(pagina, true);

    const otraSesion = await browser.newContext();
    const page = await otraSesion.newPage();
    const pedidas = [];
    await page.route('**/mod_tareas_cron/lazy.php', (ruta) => {
      pedidas.push(ruta.request().url());
      return ruta.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true}' });
    });
    try {
      await iniciarSesion(page, LISTA);
      await expect.poll(() => pedidas.length, { message: 'La primera página tiene que pedir la pasada' }).toBe(1);
      await page.goto(LISTA);
      await page.waitForLoadState('networkidle');
      expect(pedidas.length, 'Las siguientes páginas no la piden').toBe(1);
    } finally {
      await disparoAlIniciarSesion(pagina, false);
      await otraSesion.close();
      await administracion.close();
    }
  });
});
