/**
 * Ejecutar desde la lista envía el testigo de la lista y, para la siguiente, el que devuelve la
 * respuesta: cada testigo vale una sola vez. La ejecución se simula: lo que se mira es lo que envía
 * la lista.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../../fixtures/autenticacion');
const { LISTA, EJECUCION, PREFIJO, marcarTarea } = require('../../../fixtures/tareasCron');

test.describe('Tareas programadas — el testigo de la lista', () => {
  test('T1 Ejecutar dos veces desde la misma lista envía cada vez un testigo válido', {
    tag: ['@estado-actual', '@tareas', '@testigo'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'Ejecutar no envía ningún testigo: tareas.php no sabe si la petición sale de la lista.' },
      { type: 'Qué debería ocurrir', description: 'Que Ejecutar envíe el testigo de la lista y, la vez siguiente, el nuevo que devolvió la respuesta en su cabecera X-Testigo.' },
      { type: 'Por qué ocurre', description: 'No hay testigo.' },
      { type: 'Cómo debería funcionar', description: 'La lista lleva su testigo; Ejecutar lo envía en la cabecera X-Testigo y guarda el que le devuelve tareas.php en la suya.' },
    ],
  }, async ({ page }) => {
    const enviados = [];
    await page.route('**/' + EJECUCION, (ruta) => {
      enviados.push(ruta.request().headers()['x-testigo'] || null);
      return ruta.fulfill({
        status: 200,
        contentType: 'application/json; charset=utf-8',
        headers: { 'X-Testigo': `devuelto-${enviados.length}` },
        body: JSON.stringify({ mensaje: 'Lanzada', error: 0 }),
      });
    });
    await iniciarSesion(page, LISTA);
    const testigoDeLaLista = await page.locator('#testigoLista').getAttribute('value');
    expect(testigoDeLaLista, 'La lista lleva su testigo').toMatch(/^[0-9a-f]{32}$/);
    await marcarTarea(page, PREFIJO + 'Para listar');

    await page.getByRole('button', { name: 'Ejecutar' }).click();
    await expect.poll(() => enviados.length).toBe(1);
    await page.getByRole('button', { name: 'Ejecutar' }).click();
    await expect.poll(() => enviados.length).toBe(2);

    expect(enviados).toEqual([testigoDeLaLista, 'devuelto-1']);
  });
});
