/**
 * Contar desde un pedido de compras, en `modulos/mod_compras/funciones.js` (`TQB/CC-2026-012`): «Contar» pide la orden
 * con el pedido o su temporal y abre la hoja; y la pregunta de los productos de peso que han llegado a 0, que enseña su
 * stock, manda solo lo marcado y, cerrada sin marcar, no pide nada.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba; `alert` y la dirección son de pega, y lo marcado
 * lo pone el caso.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_compras/funciones.js');

function paginaDePrueba(marcadosA0 = [], respuestaConfirm = true, extras = {}) {
  const pagina = { peticiones: [], avisos: [], modales: [], cerrados: 0, window: { location: { href: '' } } };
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
    confirm: () => respuestaConfirm,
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

  /** @comportamiento Si el pedido cambió y se elige no actualizar, la hoja que había se abre igualmente para editar. */
  test('la hoja que ya había se abre para editar al no actualizar', () => {
    const pagina = paginaDePrueba([], false);

    pagina.contexto.contarPedido(12, 0);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, creada: false, anadidos: 1, quitados: 0 }));

    expect(pagina.window.location.href).toContain('hojaConteo.php?id=40&accion=editar');
  });

  /** @comportamiento Tras actualizar el conteo, la hoja se abre para editar. */
  test('la hoja actualizada se abre para editar', () => {
    const pagina = paginaDePrueba([], true);

    pagina.contexto.contarPedido(12, 0);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, creada: false, anadidos: 1, quitados: 0 }));
    pagina.peticiones[1].success(JSON.stringify({ ok: true }));

    expect(pagina.window.location.href).toContain('hojaConteo.php?id=40&accion=editar');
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
  /** @comportamiento La ventana enseña cada producto con su stock del programa y una casilla. */
  test('la ventana enseña el stock del programa', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.preguntaCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ productos: [{ idArticulo: 3, nombre: 'Manzana', stock: 5.5 }, { idArticulo: 4, nombre: 'Naranja', stock: 3 }] }));

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'productosA0', idPedido: 12 });
    expect(pagina.modales[0][1]).toContain('Manzana');
    expect(pagina.modales[0][1]).toContain('5.5');
    expect(pagina.modales[0][1]).toContain('Naranja');
    expect(pagina.modales[0][1]).toContain('type="checkbox"');
  });

  /**
   * @comportamiento La ventana explica qué pasa al marcar un producto: se crea una hoja de conteo con él contado a 0, su
   *   stock pasa a 0 si se tiene el permiso de regularizar, y lo no marcado no cambia.
   */
  test('la ventana explica qué pasa al marcar', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.preguntaCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ productos: [{ idArticulo: 3, nombre: 'Manzana', stock: 5.5 }] }));

    expect(pagina.modales[0][1]).toContain('hoja de conteo');
    expect(pagina.modales[0][1]).toContain('contados a 0');
    expect(pagina.modales[0][1]).toContain('permiso de regularizar');
    expect(pagina.modales[0][1]).toContain('no cambian');
    expect(pagina.modales[0][1]).not.toContain('Se cuenta sin contar');
  });

  /** @comportamiento El nombre y el stock se escriben como texto: un nombre con una etiqueta no se ejecuta (`TQB/CC-2026-015`). */
  test('la ventana escapa el nombre del producto', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.preguntaCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ productos: [{ idArticulo: 3, nombre: '<img src=x onerror=alert(1)>', stock: 5.5 }] }));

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

  /** @comportamiento Al crear la hoja, la ventana dice la hoja creada, con su enlace, y que el stock pasó a 0 si se aplicó (`TQB/CC-2026-024`). */
  test('la ventana dice la hoja creada y el stock a 0', () => {
    const pagina = paginaDePrueba(['3']);

    pagina.contexto.crearHojaDeCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, aplicados: 2 }));

    const [titulo, html] = pagina.modales[pagina.modales.length - 1];
    expect(titulo).toMatch(/a 0/);
    expect(html).toContain('hoja nº 40');
    expect(html).toContain('hojaConteo.php?id=40');
    expect(html).toContain('ha pasado a 0');
    expect(html).toContain('2 producto');
  });

  /** @comportamiento Sin permiso para aplicar, dice que la hoja se creó y que el stock no ha cambiado. */
  test('la ventana dice que el stock no cambia si no se aplicó', () => {
    const pagina = paginaDePrueba(['3']);

    pagina.contexto.crearHojaDeCeros(12);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 41, aplicados: 0 }));

    const html = pagina.modales[pagina.modales.length - 1][1];
    expect(html).toContain('hoja nº 41');
    expect(html).toContain('No se ha cambiado el stock');
  });

  /** @comportamiento Si el servidor no crea ninguna hoja (id 0 o sin id), lo dice. */
  test('la ventana dice que no se ha creado ninguna hoja', () => {
    for (const respuesta of [{ ok: true, id: 0, aplicados: 0 }, { ok: true }]) {
      const pagina = paginaDePrueba(['3']);

      pagina.contexto.crearHojaDeCeros(12);
      pagina.peticiones[0].success(JSON.stringify(respuesta));

      const html = pagina.modales[pagina.modales.length - 1][1];
      expect(html).toContain('No se ha creado ninguna hoja');
      expect(html).not.toContain('hojaConteo.php');
    }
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
  const LISTA = { urlHojasDeConteo: '../mod_producto/ListaArticulosRegularizacion.php' };
  const personas = [{ id: 3, nombre: 'Marta' }, { id: 4, nombre: 'Irene <b>' }];

  /** @comportamiento Sin pedido seleccionado la ventana avisa y, con permiso para la lista de hojas, ofrece ir a ella. */
  test('sin un pedido seleccionado la ventana avisa y ofrece la lista', () => {
    const con = paginaDePrueba([], true, LISTA);
    const sin = paginaDePrueba();

    con.contexto.contarDesdeElListado([]);
    sin.contexto.contarDesdeElListado([]);

    expect(con.modales[0][1]).toContain('seleccionar un pedido');
    expect(con.modales[0][1]).toContain('ListaArticulosRegularizacion.php');
    expect(sin.modales[0][1]).toContain('seleccionar un pedido');
    expect(sin.modales[0][1]).not.toContain('ListaArticulosRegularizacion.php');
    expect(con.peticiones).toHaveLength(0);
  });

  /** @comportamiento Con varios pedidos seleccionados la ventana avisa y no pide nada. */
  test('con varios seleccionados la ventana avisa', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarDesdeElListado([12, 13]);

    expect(pagina.modales[0][1]).toContain('seleccionar un pedido');
    expect(pagina.peticiones).toHaveLength(0);
  });

  /** @comportamiento Sin hoja, la ventana ofrece las personas con «Sin asignar» por defecto; «Crear la hoja» manda la elegida y abre la hoja. */
  test('la ventana sin hoja ofrece las personas y crea con la elegida', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.contarDesdeElListado([12]);
    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'estadoContarPedido', idPedido: 12, idTemporal: 0 });
    pagina.peticiones[0].success(JSON.stringify({ ok: true, hoja: null, personas }));

    const html = pagina.modales[0][1];
    expect(html).toContain('<option value="0" selected>Sin asignar');
    expect(html).toContain('<option value="3">Marta');
    expect(html).toContain('Irene &lt;b&gt;');
    expect(html).toContain('Crear la hoja');
    expect(pagina.peticiones).toHaveLength(1);

    pagina.contexto.crearHojaDelPedido(12, '3');
    expect(pagina.peticiones[1].data).toEqual({ pulsado: 'contarPedido', idPedido: 12, idTemporal: 0, responsable: 3 });
    pagina.peticiones[1].success(JSON.stringify({ ok: true, id: 40, creada: true }));
    expect(pagina.window.location.href).toContain('hojaConteo.php?id=40&accion=editar');
  });

  /** @comportamiento Con una hoja abierta la ventana avisa, ofrece abrirla —y actualizarla si el pedido cambió— y no crea nada. */
  test('la ventana con hoja abierta avisa y no crea', () => {
    const cambia = paginaDePrueba();
    const igual = paginaDePrueba();

    cambia.contexto.contarDesdeElListado([12]);
    cambia.peticiones[0].success(JSON.stringify({ ok: true, hoja: { id: 40, anadidos: 2, quitados: 1 }, personas }));
    igual.contexto.contarDesdeElListado([12]);
    igual.peticiones[0].success(JSON.stringify({ ok: true, hoja: { id: 40, anadidos: 0, quitados: 0 }, personas }));

    expect(cambia.modales[0][1]).toContain('Ya hay una hoja de conteo para este pedido');
    expect(cambia.modales[0][1]).toContain('hojaConteo.php?id=40&accion=editar');
    expect(cambia.modales[0][1]).toContain('Actualizar el conteo');
    expect(cambia.modales[0][1]).not.toContain('Crear la hoja');
    expect(igual.modales[0][1]).toContain('Ya hay una hoja de conteo para este pedido');
    expect(igual.modales[0][1]).not.toContain('Actualizar el conteo');
    expect(cambia.peticiones).toHaveLength(1);
  });

  /** @comportamiento Si la hoja aparece entre la ventana y «Crear la hoja», la ventana lo dice, ofrece abrirla y no navega. */
  test('si la hoja ya existe al crear la ventana lo dice y ofrece abrirla', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.crearHojaDelPedido(12, '3');
    pagina.peticiones[0].success(JSON.stringify({ ok: true, id: 40, creada: false, anadidos: 0, quitados: 0 }));

    expect(pagina.modales[0][1]).toContain('ya existía');
    expect(pagina.modales[0][1]).toContain('hojaConteo.php?id=40&accion=editar');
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
