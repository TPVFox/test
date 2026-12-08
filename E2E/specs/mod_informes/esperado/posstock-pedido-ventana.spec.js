/**
 * Lo que debería hacer la ventana de hacer el pedido de POSStock al pulsar sus botones, con Bootstrap de verdad.
 *
 * Las pruebas de JavaScript sustituyen la ventana por funciones simuladas, sin animación: no ven lo que pasa cuando
 * se cierra y se vuelve a abrir. Aquí la ventana es la de la página. El recorrido abre la pregunta con sus botones
 * tal como la pinta la pantalla y pulsa; la respuesta de compras se simula, para medir con un tiempo conocido y sin
 * tocar ningún pedido.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../../fixtures/autenticacion');

/** Lo que se ve: si la ventana está a la vista y cuántos fondos oscuros quedan. */
function estadoDeLaVentana(page) {
  return page.evaluate(() => {
    const ventana = document.getElementById('ventanaModal');
    const estilo = getComputedStyle(ventana);
    return {
      aLaVista: estilo.display !== 'none' && parseFloat(estilo.opacity) > 0.5 && ventana.classList.contains('in'),
      fondos: document.querySelectorAll('.modal-backdrop').length,
    };
  });
}

/** POSStock con la ventana abierta como la deja la pregunta, con un solo botón: el que se prueba. */
async function abrirLaPregunta(page, funcion, { sinPestanas = true } = {}) {
  await iniciarSesion(page, 'modulos/mod_informes/POSStock.php');
  await page.waitForFunction((f) => typeof window[f] === 'function', funcion);
  await page.evaluate(([f, sinPestanas]) => {
    if (sinPestanas) window.open = () => null;
    window._posstockCriticasYAltas = [];
    window._posstockCriticasSinMarcar = { proveedor: { id: 1, nombre: 'Proveedor' }, casillas: [] };
    window.abrirModal('Hacer pedido', '<button type="button" id="botonDeLaPregunta" onclick="' + f + '()">Pulsar</button>');
  }, [funcion, sinPestanas]);
  await page.waitForFunction(() => document.getElementById('ventanaModal').classList.contains('in'));
  // La animación de abrir termina antes de pulsar, como cuando la pulsa una persona
  await page.waitForTimeout(600);
}

test.describe('POSStock — los botones de la ventana de hacer el pedido', () => {
  test('T1 «Marcar las críticas y altas» deja la ventana a la vista con su aviso, sin fondos de más', {
    tag: ['@esperado', '@directo', '@medio'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'Marca las casillas y la pantalla queda en negro: la ventana escondida y varios fondos oscuros encima, que siguen al cerrarla.' },
      { type: 'Qué debería ocurrir', description: 'Que la ventana siga a la vista con «Marcadas las críticas y altas…» y, al cerrarla, no quede ningún fondo.' },
      { type: 'Por qué ocurre', description: 'Cierra la ventana y la abre otra vez sin esperar a que acabe la animación del cierre.' },
      { type: 'Cómo debería funcionar', description: 'Cambiar el texto de la ventana abierta en lugar de cerrarla.' },
    ],
  }, async ({ page }) => {
    await abrirLaPregunta(page, 'posstockMarcarCriticasYAltas');

    await page.click('#botonDeLaPregunta');
    await page.waitForTimeout(1500);
    expect(await estadoDeLaVentana(page)).toEqual({ aLaVista: true, fondos: 1 });
    await expect(page.locator('#ventanaModal .modal-body')).toContainText('Marcadas las críticas y altas');

    await page.evaluate(() => window.cerrarPopUp());
    await page.waitForTimeout(1000);
    expect(await estadoDeLaVentana(page)).toEqual({ aLaVista: false, fondos: 0 });
  });

  for (const retraso of [0, 250]) {
    test(`T2 «Enviar sin ellos» con compras respondiendo en ${retraso} ms enseña el resultado, sin fondos de más`, {
      tag: ['@esperado', '@directo', '@medio'],
      annotation: [
        { type: 'Qué ocurre hoy', description: 'Si compras responde antes de que acabe el cierre de la ventana, el resultado sale sobre varios fondos oscuros o no sale, y la página queda bloqueada al cerrarlo.' },
        { type: 'Qué debería ocurrir', description: 'Que la ventana siga a la vista mientras se pasa al pedido, enseñe el resultado y, al cerrarla, no quede ningún fondo.' },
        { type: 'Por qué ocurre', description: 'Cierra la ventana antes de pedir y la abre otra vez con la respuesta, sin esperar a que acabe la animación del cierre.' },
        { type: 'Cómo debería funcionar', description: 'Cambiar el texto de la ventana abierta mientras se pide, y después el del resultado.' },
      ],
    }, async ({ page }) => {
      await page.route('**/mod_compras/tareas.php', async (ruta) => {
        await new Promise((listo) => setTimeout(listo, retraso));
        await ruta.fulfill({ status: 200, body: JSON.stringify({ url: 'pedido.php?tActual=1', anadidos: ['Producto de prueba'], yaEstaban: [], bajas: [] }) });
      });
      await abrirLaPregunta(page, 'posstockEnviarSinCriticas');

      await page.click('#botonDeLaPregunta');
      await page.waitForTimeout(retraso + 1500);
      expect(await estadoDeLaVentana(page)).toEqual({ aLaVista: true, fondos: 1 });
      await expect(page.locator('#ventanaModal .modal-body')).toContainText('Producto de prueba');

      await page.evaluate(() => window.cerrarPopUp());
      await page.waitForTimeout(1000);
      expect(await estadoDeLaVentana(page)).toEqual({ aLaVista: false, fondos: 0 });
    });
  }

  test('T3 el pedido hecho se abre al pulsar «Abrir el pedido», no con el resumen', {
    tag: ['@esperado', '@directo', '@medio'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'El resumen de lo que se ha pasado al pedido sale y, en el mismo instante, el pedido se abre en una pestaña nueva y saca de POSStock.' },
      { type: 'Qué debería ocurrir', description: 'Que el resumen se pueda leer y el pedido se abra al pulsar «Abrir el pedido».' },
      { type: 'Por qué ocurre', description: 'El resumen era un alert(), que paraba el programa hasta aceptar; la ventana no para y la pestaña se abre a la vez.' },
      { type: 'Cómo debería funcionar', description: 'Un botón «Abrir el pedido» en la ventana del resumen, que abre la pestaña.' },
    ],
  }, async ({ page, context }) => {
    await page.route('**/mod_compras/tareas.php', (ruta) => ruta.fulfill({ status: 200, body: JSON.stringify({ url: 'pedido.php?tActual=1', anadidos: ['Producto de prueba'], yaEstaban: [], bajas: [] }) }));
    // La pestaña del pedido no llega a la base: se sirve vacía
    await context.route('**/mod_compras/pedido.php*', (ruta) => ruta.fulfill({ contentType: 'text/html', body: '<html><body>pedido</body></html>' }));
    const pestanas = [];
    context.on('page', (nueva) => pestanas.push(nueva));
    await abrirLaPregunta(page, 'posstockEnviarSinCriticas', { sinPestanas: false });

    await page.click('#botonDeLaPregunta');
    await expect(page.locator('#ventanaModal .modal-body')).toContainText('Producto de prueba');
    await page.waitForTimeout(1000);
    expect(pestanas).toHaveLength(0);

    const pestana = context.waitForEvent('page');
    await page.locator('#ventanaModal').getByRole('button', { name: 'Abrir el pedido' }).click();
    expect((await pestana).url()).toContain('mod_compras/pedido.php?tActual=1');
  });
});
