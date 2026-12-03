/**
 * La configuración de las tareas programadas: los disparos, la clave de la dirección y el
 * responsable, que guarda el administrador para toda la instalación.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion, usuarioSinPermiso } = require('../../../fixtures/autenticacion');
const { LISTA } = require('../../../fixtures/tareasCron');

const CONFIGURACION = 'modulos/mod_tareas_cron/ConfiguracionTareas.php';

test.describe('Tareas programadas — la configuración', () => {
  test('T1 el administrador guarda la configuración y la vuelve a ver al abrirla', {
    tag: ['@estado-actual', '@tareas', '@configuracion'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'Las tareas programadas no tienen configuración.' },
      { type: 'Qué debería ocurrir', description: 'Que desde la lista se abra la configuración, se guarden los disparos, una clave nueva y el responsable, y al abrirla otra vez salga lo guardado.' },
      { type: 'Por qué ocurre', description: 'No existe la pantalla.' },
      { type: 'Cómo debería funcionar', description: 'Una pantalla de configuración con su enlace en la lista.' },
    ],
  }, async ({ page }) => {
    await iniciarSesion(page, LISTA);
    await page.getByRole('link', { name: 'Configuración' }).click();
    await expect(page.locator('h2')).toHaveText('Configuración de las tareas');

    await page.locator('#disparo_direccion').check();
    const claveAntes = await page.locator('#clave').inputValue();
    // «Nueva clave» llama a funciones.js, que con el equipo cargado puede llegar después del clic
    await page.waitForFunction(() => typeof metodoClick === 'function');
    await page.getByRole('button', { name: 'Nueva clave' }).click();
    await expect(page.locator('#clave')).not.toHaveValue(claveAntes);
    const clave = await page.locator('#clave').inputValue();
    await page.getByRole('button', { name: 'Guardar' }).click();

    await page.goto(CONFIGURACION);
    await expect(page.locator('#disparo_direccion')).toBeChecked();
    await expect(page.locator('#clave')).toHaveValue(clave);
    await expect(page.locator('#clave')).toHaveValue(/^[0-9a-f]{32}$/);

    // Se deja la dirección inactiva, como viene: la configuración es de toda la instalación
    await page.locator('#disparo_direccion').uncheck();
    await page.getByRole('button', { name: 'Guardar' }).click();
  });

  test('T2 quien no es administrador y escribe la dirección de la configuración vuelve al inicio', {
    tag: ['@estado-actual', '@tareas', '@permisos'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'Las tareas programadas no tienen configuración.' },
      { type: 'Qué debería ocurrir', description: 'Que la pantalla compruebe el permiso antes de nada y devuelva al inicio a quien no lo tiene.' },
      { type: 'Por qué ocurre', description: 'No existe la pantalla.' },
      { type: 'Cómo debería funcionar', description: 'Comprobar la sesión, el permiso del módulo y la acción de configurar al cargarla.' },
    ],
  }, async ({ page }) => {
    const sinPermiso = usuarioSinPermiso();
    test.skip(sinPermiso === null, 'El entorno no declara TPVFOX_E2E_USUARIO_SIN_PERMISO/TPVFOX_E2E_CLAVE_SIN_PERMISO.');

    await iniciarSesion(page, 'index.php', sinPermiso);
    await expect(page.locator('#usr'), 'La sesión del usuario sin permiso tiene que estar abierta').toHaveCount(0);
    await page.goto(CONFIGURACION);

    await expect(page).toHaveURL(/index\.php$/);
    await expect(page.getByRole('heading', { name: 'Configuración de las tareas' })).toHaveCount(0);
  });

  test('T3 la configuración tiene la forma de las fichas: «Volver atrás» y Guardar arriba', {
    tag: ['@estado-actual', '@tareas', '@configuracion'],
    annotation: [
      { type: 'Qué ocurre hoy', description: 'La configuración tiene Guardar y un botón «Volver» al pie, distinta de las fichas de TPVFox.' },
      { type: 'Qué debería ocurrir', description: 'Que tenga la forma de la ficha de usuarios: arriba, el enlace «Volver atrás» a la lista y Guardar.' },
      { type: 'Por qué ocurre', description: 'Se hizo con su propio formato.' },
      { type: 'Cómo debería funcionar', description: 'La vista con la forma de usuarios.' },
    ],
  }, async ({ page }) => {
    await iniciarSesion(page, CONFIGURACION);

    await expect(page.getByRole('link', { name: 'Volver Atrás' })).toHaveAttribute('href', /ListaTareasCron\.php$/);
    await expect(page.getByRole('button', { name: 'Volver' })).toHaveCount(0);
  });
});
