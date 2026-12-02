/**
 * La ficha de una tarea explica cada campo de su configuración general, y separa esa configuración
 * de la elección del tipo de tarea y sus campos.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../../fixtures/autenticacion');
const { FICHA } = require('../../../fixtures/tareasCron');

test.describe('Tareas programadas — la ficha explicada', () => {
  test('T1 la ficha enseña en dos columnas la configuración general, con su ayuda, y el tipo de tarea', {
    tag: ['@estado-actual', '@tareas', '@ficha'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'La ficha pone todos los campos seguidos y no dice para qué es cada uno: período, tipo, tiempo máximo e inicio no se entienden sin saberlo.' },
      { type: 'Qué debería ocurrir', description: 'Que la configuración general y el tipo de tarea vayan en dos columnas con su título, y cada campo general lleve debajo una frase que lo explique.' },
      { type: 'Por qué ocurre', description: 'La ficha no tiene columnas ni textos de ayuda.' },
      { type: 'Cómo debería funcionar', description: 'Dos columnas, 7 y 5, con su título, y un texto de ayuda visible bajo cada campo general.' },
    ],
  }, async ({ page }) => {
    await iniciarSesion(page, FICHA);

    const general = page.locator('#configuracionGeneral');
    await expect(general.getByRole('heading', { name: 'Configuración general de la tarea' })).toBeVisible();
    for (const ayuda of [
      'Cómo se llama la tarea en la lista.',
      'Cada cuánto le toca, contado desde el inicio',
      'La primera vez que le toca',
      'Lo que puede tardar como mucho.',
      'Activa: corre cuando le toca.',
    ]) {
      await expect(general.getByText(ayuda), `Ayuda: ${ayuda}`).toBeVisible();
    }
    const tipo = page.locator('#tipoDeTarea');
    await expect(tipo.getByRole('heading', { name: 'Tipo de tarea y su configuración' })).toBeVisible();
    await expect(tipo.locator('select#nombre_clase')).toBeVisible();
  });
});
