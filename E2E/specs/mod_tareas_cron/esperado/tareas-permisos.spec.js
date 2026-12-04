/**
 * Los permisos por acción de las tareas: quien tiene el módulo pero no una acción no la ve en la
 * lista ni la consigue enviando la petición directamente. El usuario lo siembra
 * `support/sembrar-e2e-tareas.php`, con el módulo y ninguna acción.
 */

const { test, expect } = require('@playwright/test');
const { iniciarSesion } = require('../../../fixtures/autenticacion');
const { LISTA, FICHA, EJECUCION, PREFIJO, SIN_ACCIONES, leerTarea } = require('../../../fixtures/tareasCron');

const ANOTACION = (que) => [
  { type: 'Qué ocurre hoy', description: `Quien entra al módulo de tareas puede ${que}: no hay permisos por acción.` },
  { type: 'Qué debería ocurrir', description: `Que sin el permiso de esa acción no pueda ${que}.` },
  { type: 'Por qué ocurre', description: 'Las pantallas solo comprueban el permiso del módulo.' },
  { type: 'Cómo debería funcionar', description: 'Comprobar el permiso de la acción —Crear, Modificar, Eliminar o Ejecutar— antes de hacerla, y no enseñar su botón.' },
];

test.describe('Tareas programadas — permisos por acción', () => {
  test('T1 sin las acciones, la lista solo ofrece «Ver»', {
    tag: ['@estado-actual', '@tareas', '@permisos'],
    annotation: ANOTACION('ver los botones de añadir, modificar, ejecutar y eliminar'),
  }, async ({ page }) => {
    await iniciarSesion(page, LISTA, SIN_ACCIONES);

    await expect(page.getByRole('button', { name: 'Ver' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Añadir' })).toHaveCount(0);
    for (const boton of ['Modificar', 'Ejecutar', 'Eliminar']) {
      await expect(page.getByRole('button', { name: boton }), `Sin el permiso, no hay «${boton}»`).toHaveCount(0);
    }
  });

  test('T2 sin Crear, un guardado enviado directamente no da de alta la tarea', {
    tag: ['@estado-actual', '@tareas', '@permisos'],
    annotation: ANOTACION('dar de alta una tarea'),
  }, async ({ page }) => {
    const nombre = PREFIJO + 'Creada sin acciones';

    await iniciarSesion(page, LISTA, SIN_ACCIONES);
    await page.request.post(`${FICHA}?accion=guardar`, {
      form: { id: '', nombre, cantidad_periodo: '60', tipo_periodo: '1', inicio_ejecucion: '2030-01-15T00:00', tiempo_maximo: '10', nombre_clase: 'AcumuladoComprasTarea', estado: '0' },
    });

    expect(leerTarea(nombre), 'Sin Crear no se da de alta').toBeNull();
  });

  test('T3 sin Modificar, un guardado con su identificador no cambia la tarea', {
    tag: ['@estado-actual', '@tareas', '@permisos'],
    annotation: ANOTACION('modificar una tarea'),
  }, async ({ page }) => {
    const tarea = leerTarea(PREFIJO + 'Para modificar sin acciones');
    expect(tarea, 'La siembra tiene que dejar la tarea').not.toBeNull();
    const nuevoNombre = PREFIJO + 'Modificada sin acciones';

    await iniciarSesion(page, LISTA, SIN_ACCIONES);
    await page.request.post(`${FICHA}?accion=guardar`, {
      form: { id: String(tarea.id), nombre: nuevoNombre, cantidad_periodo: '60', tipo_periodo: '1', inicio_ejecucion: '2030-01-15T00:00', tiempo_maximo: '10', nombre_clase: 'AcumuladoComprasTarea', estado: '0' },
    });

    expect(leerTarea(nuevoNombre), 'Sin Modificar no cambia').toBeNull();
  });

  test('T4 sin Eliminar, el borrado no borra la tarea', {
    tag: ['@estado-actual', '@tareas', '@permisos'],
    annotation: ANOTACION('borrar una tarea'),
  }, async ({ page }) => {
    const nombre = PREFIJO + 'Para borrar sin acciones';
    const tarea = leerTarea(nombre);
    expect(tarea, 'La siembra tiene que dejar la tarea').not.toBeNull();

    await iniciarSesion(page, LISTA, SIN_ACCIONES);
    await page.request.post(LISTA, { form: { accion: 'eliminar', tareaid: String(tarea.id) } });

    expect(leerTarea(nombre), 'Sin Eliminar no se borra').not.toBeNull();
  });

  test('T5 sin Ejecutar, la ejecución se rechaza', {
    tag: ['@estado-actual', '@tareas', '@permisos'],
    annotation: ANOTACION('ejecutar una tarea'),
  }, async ({ page }) => {
    const tarea = leerTarea(PREFIJO + 'Para ejecutar sin acciones');
    expect(tarea, 'La siembra tiene que dejar la tarea').not.toBeNull();

    await iniciarSesion(page, LISTA, SIN_ACCIONES);
    const respuesta = await page.request.post(EJECUCION, { form: { tareaid: String(tarea.id) } });

    expect(respuesta.status(), 'Sin Ejecutar, 403').toBe(403);
  });

  test('T6 sin Modificar, «Ver» no ofrece «Modificar»', {
    tag: ['@estado-actual', '@tareas', '@permisos'],
    annotation: ANOTACION('ver el botón «Modificar» en «Ver»'),
  }, async ({ page }) => {
    const tarea = leerTarea(PREFIJO + 'Para modificar sin acciones');
    expect(tarea, 'La siembra tiene que dejar la tarea').not.toBeNull();

    await iniciarSesion(page, `${FICHA}?accion=ver&tarea=${tarea.id}`, SIN_ACCIONES);

    await expect(page.locator('#verTarea')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Modificar' }), 'Sin el permiso, no hay «Modificar»').toHaveCount(0);
  });
});
