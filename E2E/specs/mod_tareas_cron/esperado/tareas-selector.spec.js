/**
 * La tarea de una ficha se elige en un selector con lo que hace cada una, en lugar de escribir su
 * clase.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../../fixtures/autenticacion');
const { FICHA } = require('../../../fixtures/tareasCron');

test.describe('Tareas programadas — el selector de la tarea', () => {
  test('T1 la ficha ofrece las tareas del programa y explica la elegida', {
    tag: ['@estado-actual', '@tareas', '@selector'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'La clase de la tarea se escribe a mano y tiene que coincidir con un fichero de la carpeta de tareas.' },
      { type: 'Qué debería ocurrir', description: 'Que la ficha ofrezca las tareas del programa en un selector y enseñe qué hace la elegida.' },
      { type: 'Por qué ocurre', description: 'La clase es una caja de texto.' },
      { type: 'Cómo debería funcionar', description: 'Un selector con las clases que declaran su descripción, y la descripción de la elegida debajo.' },
    ],
  }, async ({ page }) => {
    await iniciarSesion(page, FICHA);

    const selector = page.locator('select#nombre_clase');
    await expect(selector.locator('option[value="AcumuladoComprasTarea"]')).toHaveCount(1);
    await expect(selector.locator('option[value="UltimoPrecioCompraTarea"]')).toHaveCount(1);

    await selector.selectOption('UltimoPrecioCompraTarea');
    await expect(page.locator('#descripcion_tarea')).not.toHaveText('');
  });
});
