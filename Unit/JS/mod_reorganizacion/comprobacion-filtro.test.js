/**
 * El filtro de la Comprobación de existencias del ejercicio vigente
 * (`modulos/mod_reorganizacion/comprobacion.js`): lo que se elige en el modal —una familia o un
 * proveedor— viaja en la petición que empieza la comprobación, y sin elegir nada la petición no
 * lleva filtro.
 *
 * Mismo jQuery de prueba que `comprobacion.test.js`: guarda el estado de cada elemento y apunta las
 * peticiones sin enviarlas.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const COMPROBACION = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_reorganizacion/comprobacion.js');

function paginaDePrueba(elementos = {}) {
  const pagina = { peticiones: [], elementos: {} };
  const elemento = (id) => {
    if (!pagina.elementos[id]) {
      pagina.elementos[id] = { id, valor: '', marcado: false, desactivado: false, html: '' };
    }
    return pagina.elementos[id];
  };
  Object.entries(elementos).forEach(([id, estado]) => Object.assign(elemento(id), estado));
  const envoltorio = (e) => ({
    val: (valor) => (valor === undefined ? e.valor : (e.valor = valor, undefined)),
    prop: (nombre, valor) => (valor === undefined ? e.desactivado : (e.desactivado = valor, undefined)),
    is: () => e.marcado,
    html: (contenido) => (contenido === undefined ? e.html : (e.html = contenido, undefined)),
    text: (contenido) => { e.html = contenido; },
    on: () => {},
    show: () => { e.visible = true; },
    hide: () => { e.visible = false; },
  });
  const $ = (selector) => envoltorio(elemento(String(selector).replace(/^[#.]/, '')));
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  pagina.contexto = cargarScriptGlobal(COMPROBACION, {
    $,
    jQuery: $,
    document: { getElementById: () => ({}), createElement: () => ({}), body: { appendChild() {}, removeChild() {} } },
    BarraProceso: jest.fn(),
    cerrarPopUpConTitulo: jest.fn(),
    console: { log() {} },
  });
  pagina.ultima = () => pagina.peticiones[pagina.peticiones.length - 1];
  return pagina;
}

describe('el filtro del ejercicio vigente', () => {
  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Con una familia elegida en el modal, la petición que empieza la comprobación la
   *   lleva, y el proveedor va vacío.
   */
  test('la familia elegida en el modal viaja en la petición de empezar', () => {
    const pagina = paginaDePrueba({ selectFamiliaComprobacionStock: { valor: '7' } });

    pagina.contexto.iniciarComprobacionStockDesdeModal();

    expect(pagina.ultima().data).toMatchObject({ pulsado: 'iniciarComprobacionStockVigente', idFamiliaFiltro: '7', idProveedorFiltro: '' });
  });

  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Con un proveedor elegido, la petición lo lleva, y la familia va vacía.
   */
  test('el proveedor elegido en el modal viaja en la petición de empezar', () => {
    const pagina = paginaDePrueba({ selectProveedorComprobacionStock: { valor: '42' } });

    pagina.contexto.iniciarComprobacionStockDesdeModal();

    expect(pagina.ultima().data).toMatchObject({ idFamiliaFiltro: '', idProveedorFiltro: '42' });
  });

  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Sin elegir nada, la petición no lleva filtro: se comprueba el catálogo entero.
   */
  test('sin elegir nada, la petición de empezar no lleva filtro', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.iniciarComprobacionStockDesdeModal();

    expect(pagina.ultima().data).toMatchObject({ idFamiliaFiltro: '', idProveedorFiltro: '' });
  });
});
