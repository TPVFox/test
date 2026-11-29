/**
 * Una incidencia como cadena de pasos, en el navegador: quien la crea la tiene en Mis incidencias; al pasarla a otra
 * persona sale de las suyas; la ficha enseña cada paso, y al resolverla queda resuelta.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../fixtures/autenticacion');

const TAREAS = 'modulos/mod_incidencias/tareas.php';
const LISTADO = 'modulos/mod_incidencias/ListadoIncidencias.php';

test.describe('Incidencias — la cadena de pasos', () => {
  test('T1 crearla, pasarla a otra persona y resolverla', {
    tag: ['@estado-actual'],
    annotation: [
      { type: 'Comportamiento', description: 'Quien crea una incidencia la tiene en Mis incidencias; al pasarla a otra persona deja de tenerla; la ficha enseña los pasos y, al resolverla, su estado es Resuelta.' },
    ],
  }, async ({ page }) => {
    const mensaje = `[E2E cadena] ${Date.now()}`;
    await iniciarSesion(page, LISTADO);

    // Crearla: sin elegir responsable, es de quien la crea
    const alta = await page.request.post(TAREAS, {
      form: { pulsado: 'nuevaIncidencia', datos: '{"vista":"listado Incidencias"}', dedonde: 'mod_incidencia', estado: '0', mensaje, numIncidencia: '0' },
    });
    expect(Number((await alta.json()).id)).toBeGreaterThan(0);

    await page.goto(`${LISTADO}?vista=mias`);
    const fila = page.locator('tr', { hasText: mensaje });
    await expect(fila).toHaveCount(1);
    const numero = await fila.locator('td.rowUsuario input[type="checkbox"]').getAttribute('value');

    // Pasarla: el responsable de ahora es el propuesto; se elige otro de la ventana
    const ventana = await page.request.post(TAREAS, {
      form: {
        pulsado: 'abririncidencia', numIncidencia: numero, dedonde: 'incidencia',
        'configuracion[0][descripcion]': 'mostrar_Select', 'configuracion[0][valor]': 'Si',
      },
    });
    const html = (await ventana.json()).html;
    const otro = [...html.matchAll(/<option value=(\d+) >/g)].map((encontrado) => encontrado[1])[0];
    expect(otro, 'Otro usuario al que pasarla').toBeTruthy();
    await page.request.post(TAREAS, {
      form: { pulsado: 'nuevaIncidencia', datos: '{"vista":"incidencia"}', dedonde: 'incidencia', estado: '0', mensaje: `${mensaje} pasada`, numIncidencia: numero, usuarioSelec: otro },
    });

    await page.goto(`${LISTADO}?vista=mias`);
    await expect(page.locator('tr', { hasText: mensaje }), 'Pasada, deja de ser mía').toHaveCount(0);

    // Resolverla, y la ficha enseña los pasos
    await page.request.post(TAREAS, {
      form: { pulsado: 'nuevaIncidencia', datos: '{"vista":"incidencia"}', dedonde: 'incidencia', estado: '1', mensaje: `${mensaje} resuelta`, numIncidencia: numero },
    });
    await page.goto(`modulos/mod_incidencias/incidencia.php?id=${numero}`);
    await expect(page.locator('#estadoIncidencia')).toHaveValue('Resuelta');
    await expect(page.getByText('Paso 3:')).toBeVisible();
    await expect(page.getByText(/la pasa a/).first()).toBeVisible();
  });
});
