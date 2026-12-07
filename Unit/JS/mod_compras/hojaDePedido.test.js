/**
 * Contar desde un pedido de compras, en `modulos/mod_compras/funciones.js` (`TQB/CC-2026-012`): «Contar» pide la orden
 * con el pedido o su temporal y abre la hoja; y la pregunta de los productos de peso que han llegado a 0, que manda solo
 * lo marcado y, cerrada sin marcar, no pide nada. Las ventanas las compone el servidor (`TQC/CC-2026-020`): el JS abre
 * el `html` que devuelve la orden, y su contenido se prueba en `FuncionesComprasIntegracionTest`.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba; `alert`, `confirm` y la dirección son de pega, y
 * lo marcado lo pone el caso.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_compras/funciones.js');

function paginaDePrueba(marcadosA0 = [], respuestaConfirm = true, extras = {}) {
  const pagina = { peticiones: [], avisos: [], preguntas: [], modales: [], cerrados: 0, window: { location: { href: '' } } };
  // Los productos marcados en la pregunta los da la selección de las casillas
  const $ = (selector) => ({
    val: () => '',
    each: (funcion) => { if (selector === '.productoA0:checked') { marcadosA0.forEach((valor) => funcion.call({ value: valor })); } },
  });
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    alert: (texto) => { pagina.avisos.push(String(texto)); },
    confirm: (texto) => { pagina.preguntas.push(String(texto)); return respuestaConfirm; },
    console: { log() {} },
    window: pagina.window,
    abrirModal: (titulo, html) => { pagina.modales.push([titulo, html]); },
    cerrarPopUp: () => { pagina.cerrados += 1; },
    ...extras,
  });

  return pagina;
}

describe('contar desde un pedido de compras', () => {
  /** @comportamiento «Contar» manda el pedido y su temporal, y al responder abre la hoja creada. */
  test('pide la hoja del pedido y la abre', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarPedido(12, 0);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40 }));

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'contarPedido', idPedido: 12, idTemporal: 0 });
    expect(pagina.window.location.href).toContain('hojaConteo.php?id=40');
  });

  /** @comportamiento La hoja recién creada desde el pedido se abre para contarla, no solo para verla (`TQB/CC-2026-019`). */
  test('la hoja creada se abre para editar', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarPedido(12, 0);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, creada: true }));

    expect(pagina.window.location.href).toContain('hojaConteo.php?id=40&accion=editar');
  });

  /** @comportamiento Si el pedido cambió, la hoja que había no se toca: se abre la ventana de la orden, que ofrece abrirla o actualizarla. */
  test('la hoja que ya había se abre para editar al no actualizar', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarPedido(12, 0);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, creada: false, anadidos: 1, quitados: 0, html: '<p>Ya hay una hoja</p>' }));

    expect(pagina.modales[0]).toEqual(['Contar el pedido', '<p>Ya hay una hoja</p>']);
    expect(pagina.peticiones).toHaveLength(1);
    expect(pagina.window.location.href).toBe('');
  });

  /** @comportamiento Tras actualizar el conteo, la hoja se abre para editar. */
  test('la hoja actualizada se abre para editar', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.actualizarConteoPedido(12, 0, 40);
    pagina.peticiones[0].success(JSON.stringify({ ok: true }));

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'actualizarConteoPedido', idPedido: 12, idTemporal: 0 });
    expect(pagina.window.location.href).toContain('hojaConteo.php?id=40&accion=editar');
  });

  /** @comportamiento Actualizar el conteo se pregunta con la ventana de la orden, no con el diálogo del navegador. */
  test('actualizar el conteo pregunta con una ventana, sin confirm()', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarPedido(12, 0);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, creada: false, anadidos: 2, quitados: 1, html: '<p>Actualizar el conteo</p>' }));

    expect(pagina.preguntas).toHaveLength(0);
    expect(pagina.modales[0][1]).toBe('<p>Actualizar el conteo</p>');
  });

  /** @comportamiento Si el pedido está en preparación manda su temporal. */
  test('en preparación manda el temporal', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarPedido(0, 7);

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'contarPedido', idPedido: 0, idTemporal: 7 });
  });

  /** @comportamiento Si la orden falla, lo dice y no abre nada. */
  test('un fallo se avisa y no abre la hoja', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarPedido(12, 0);
    pagina.peticiones[0].success(JSON.stringify({ ok: false, error: 'No hay productos' }));

    expect(pagina.modales[0][1]).toContain('No hay productos');
    expect(pagina.window.location.href).toBe('');
  });
});

describe('la pregunta de los productos de peso a 0', () => {
  /** @comportamiento La pregunta pide los productos del pedido y abre la ventana que compone la orden, con el stock del programa. */
  test('la ventana enseña el stock del programa', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.preguntaCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ productos: [{ idArticulo: 3, nombre: 'Manzana', stock: 5.5 }], html: '<td>Manzana</td><td>5.5</td>' }));

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'productosA0', idPedido: 12 });
    expect(pagina.modales[0]).toEqual(['Productos de peso que se han terminado', '<td>Manzana</td><td>5.5</td>']);
  });

  /** @comportamiento La explicación de qué pasa al marcar va en la ventana de la orden; el JS la abre tal cual. */
  test('la ventana explica qué pasa al marcar', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.preguntaCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ productos: [{ idArticulo: 3, nombre: 'Manzana', stock: 5.5 }], html: '<p>se crea una hoja de conteo con ellos contados a 0</p>' }));

    expect(pagina.modales[0][1]).toBe('<p>se crea una hoja de conteo con ellos contados a 0</p>');
  });

  /** @comportamiento El nombre llega escapado de la orden y el JS no lo vuelve a convertir en etiqueta (`TQB/CC-2026-015`). */
  test('la ventana escapa el nombre del producto', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.preguntaCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ productos: [{ idArticulo: 3, nombre: '<img src=x onerror=alert(1)>', stock: 5.5 }], html: '<td>&lt;img src=x onerror=alert(1)&gt;</td>' }));

    expect(pagina.modales[0][1]).not.toContain('<img');
    expect(pagina.modales[0][1]).toContain('&lt;img');
  });

  /** @comportamiento Dos pulsaciones seguidas de «Crear la hoja» mandan una sola orden; al responder, se puede volver a pedir (`TQB/CC-2026-015`). */
  test('un doble clic en crear la hoja manda una sola orden', () => {
    const pagina = paginaDePrueba(['3']);

    pagina.contexto.crearHojaDeCeros(12);
    pagina.contexto.crearHojaDeCeros(12);
    expect(pagina.peticiones).toHaveLength(1);

    pagina.peticiones[0].success(JSON.stringify({ ok: true }));
    pagina.contexto.crearHojaDeCeros(12);
    expect(pagina.peticiones).toHaveLength(2);
  });

  /** @comportamiento Si falla la red al preguntar o al contar, lo dice en lugar de callar (`TQB/CC-2026-015`). */
  test('un fallo de red se avisa', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarPedido(12, 0);
    pagina.contexto.preguntaCeros(12);

    expect(typeof pagina.peticiones[0].error).toBe('function');
    expect(typeof pagina.peticiones[1].error).toBe('function');
    pagina.peticiones[0].error();
    expect(pagina.modales.length + pagina.avisos.length).toBeGreaterThan(0);
  });

  /** @comportamiento Sin productos que ofrecer, no abre ninguna ventana. */
  test('sin productos no pregunta', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.preguntaCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ productos: [] }));

    expect(pagina.modales).toHaveLength(0);
  });

  /** @comportamiento Aceptar manda solo los productos marcados. */
  test('envía lo marcado', () => {
    const pagina = paginaDePrueba(['3']);

    pagina.contexto.crearHojaDeCeros(12);

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'hojaDeCeros', idPedido: 12, productos: ['3'] });
  });

  /** @comportamiento Al crear la hoja, se abre la ventana de la orden, que dice la hoja creada y que el stock pasó a 0 si se aplicó (`TQB/CC-2026-024`). */
  test('la ventana dice la hoja creada y el stock a 0', () => {
    const pagina = paginaDePrueba(['3']);

    pagina.contexto.crearHojaDeCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, aplicados: 2, html: '<p>Se ha creado la hoja nº 40.</p><p>El stock de 2 producto(s) ha pasado a 0.</p>' }));

    const [titulo, html] = pagina.modales[pagina.modales.length - 1];
    expect(titulo).toMatch(/a 0/);
    expect(html).toBe('<p>Se ha creado la hoja nº 40.</p><p>El stock de 2 producto(s) ha pasado a 0.</p>');
  });

  /** @comportamiento Sin permiso para aplicar, la ventana de la orden dice que el stock no ha cambiado. */
  test('la ventana dice que el stock no cambia si no se aplicó', () => {
    const pagina = paginaDePrueba(['3']);

    pagina.contexto.crearHojaDeCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 41, aplicados: 0, html: '<p>No se ha cambiado el stock</p>' }));

    expect(pagina.modales[pagina.modales.length - 1][1]).toBe('<p>No se ha cambiado el stock</p>');
  });

  /** @comportamiento Si el servidor no crea ninguna hoja, su ventana lo dice y el JS no añade enlace. */
  test('la ventana dice que no se ha creado ninguna hoja', () => {
    const pagina = paginaDePrueba(['3']);

    pagina.contexto.crearHojaDeCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 0, aplicados: 0, html: '<p>No se ha creado ninguna hoja</p>' }));

    const html = pagina.modales[pagina.modales.length - 1][1];
    expect(html).toContain('No se ha creado ninguna hoja');
    expect(html).not.toContain('hojaConteo.php');
  });

  /** @comportamiento Cerrar sin marcar ningún producto no crea nada: no pide la orden. */
  test('cerrarla sin marcar no crea nada', () => {
    const pagina = paginaDePrueba([]);

    pagina.contexto.crearHojaDeCeros(12);

    expect(pagina.peticiones).toHaveLength(0);
    expect(pagina.cerrados).toBe(1);
  });
});

describe('contar desde el listado de pedidos, con una ventana (TQB/CC-2026-039)', () => {
  /** @comportamiento Sin pedido seleccionado, la orden va sin pedido y se abre su ventana, que pide elegir uno y ofrece la lista a quien puede verla. */
  test('sin un pedido seleccionado la ventana avisa y ofrece la lista', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarDesdeElListado([]);
    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'estadoContarPedido', idPedido: 0, idTemporal: 0 });
    pagina.peticiones[0].success(JSON.stringify({ html: '<p>tienes que seleccionar un pedido</p>' }));

    expect(pagina.modales[0]).toEqual(['Contar el pedido', '<p>tienes que seleccionar un pedido</p>']);
  });

  /** @comportamiento Con varios pedidos seleccionados la orden va sin pedido, como sin ninguno. */
  test('con varios seleccionados la ventana avisa', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarDesdeElListado([12, 13]);

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'estadoContarPedido', idPedido: 0, idTemporal: 0 });
  });

  /** @comportamiento Sin hoja, se abre la ventana de la orden con las personas; «Crear la hoja» manda la elegida y abre la hoja. */
  test('la ventana sin hoja ofrece las personas y crea con la elegida', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarDesdeElListado([12]);
    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'estadoContarPedido', idPedido: 12, idTemporal: 0 });
    pagina.peticiones[0].success(JSON.stringify({ ok: true, hoja: null, personas: [], html: '<select id="responsableConteo"></select>' }));

    expect(pagina.modales[0][1]).toBe('<select id="responsableConteo"></select>');
    expect(pagina.peticiones).toHaveLength(1);

    pagina.contexto.crearHojaDelPedido(12, '3');
    expect(pagina.peticiones[1].data).toEqual({ pulsado: 'contarPedido', idPedido: 12, idTemporal: 0, responsable: 3 });
    pagina.peticiones[1].success(JSON.stringify({ ok: true, id: 40, creada: true }));
    expect(pagina.window.location.href).toContain('hojaConteo.php?id=40&accion=editar');
  });

  /** @comportamiento Con una hoja abierta se abre la ventana de la orden y no se crea nada. */
  test('la ventana con hoja abierta avisa y no crea', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarDesdeElListado([12]);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, hoja: { id: 40, anadidos: 2, quitados: 1 }, personas: [], html: '<p>Ya hay una hoja de conteo para este pedido.</p>' }));

    expect(pagina.modales[0][1]).toBe('<p>Ya hay una hoja de conteo para este pedido.</p>');
    expect(pagina.peticiones).toHaveLength(1);
    expect(pagina.window.location.href).toBe('');
  });

  /** @comportamiento Si la hoja aparece entre la ventana y «Crear la hoja», se abre la ventana de la orden, que ofrece abrirla, y no navega. */
  test('si la hoja ya existe al crear la ventana lo dice y ofrece abrirla', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.crearHojaDelPedido(12, '3');
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, creada: false, anadidos: 0, quitados: 0, html: '<p>Ya hay una hoja de conteo para este pedido.</p>' }));

    expect(pagina.modales[0][1]).toBe('<p>Ya hay una hoja de conteo para este pedido.</p>');
    expect(pagina.window.location.href).toBe('');
  });

  /** @comportamiento Una segunda pulsación de «Crear la hoja» mientras la orden está en camino no la repite; tras un fallo, se puede volver a pedir. */
  test('una segunda pulsación de crear no repite la orden', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.crearHojaDelPedido(12, '0');
    pagina.contexto.crearHojaDelPedido(12, '0');
    expect(pagina.peticiones).toHaveLength(1);

    pagina.peticiones[0].error();
    pagina.contexto.crearHojaDelPedido(12, '0');
    expect(pagina.peticiones).toHaveLength(2);
  });

  /** @comportamiento Un rechazo del estado —pedido que no existe, sin productos, sin permiso— sale en la ventana. */
  test('un rechazo del estado sale en la ventana', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarDesdeElListado([12]);
    pagina.peticiones[0].success(JSON.stringify({ ok: false, error: 'El pedido no tiene productos que contar.' }));

    expect(pagina.modales[0][1]).toContain('El pedido no tiene productos que contar.');
    expect(pagina.modales[0][1]).not.toContain('Crear la hoja');
  });
});
