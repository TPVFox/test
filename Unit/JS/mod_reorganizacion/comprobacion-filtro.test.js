/**
 * El filtro de la Comprobación de existencias del ejercicio vigente
 * (`modulos/mod_reorganizacion/comprobacion.js`): lo que se añade en el modal —unas familias o unos
 * proveedores, nunca de los dos tipos— viaja en la petición que empieza la comprobación, y sin elegir
 * nada la petición no lleva filtro.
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
   * @comportamiento La familia que queda en su caja al pulsar Comprobar cuenta como añadida: la
   *   petición que empieza la comprobación la lleva, y los proveedores van vacíos.
   */
  test('la familia de la caja viaja en la petición de empezar', () => {
    const pagina = paginaDePrueba({ id_familia: { valor: '7' }, Familia: { valor: 'Carnes' } });

    pagina.contexto.iniciarComprobacionStockDesdeModal();

    expect(pagina.ultima().data).toMatchObject({ pulsado: 'iniciarComprobacionStockVigente', idsFamiliaFiltro: '7', idsProveedorFiltro: '' });
  });

  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Dos familias añadidas viajan juntas, sin repetir la que se añade dos veces; la lista
   *   del modal las enseña, y quitar una la saca del filtro.
   */
  test('varias familias añadidas viajan juntas y se pueden quitar', () => {
    const pagina = paginaDePrueba({ id_familia: {}, Familia: {} });
    const anadir = (id, nombre) => {
      pagina.elementos.id_familia.valor = id;
      pagina.elementos.Familia.valor = nombre;
      pagina.contexto.agregarFiltroComprobacionStock('familia');
    };

    anadir('7', 'Carnes');
    anadir('9', 'Frutas');
    anadir('7', 'Carnes');
    expect(pagina.elementos.listaFiltroComprobacionStock.html).toContain('Carnes');
    expect(pagina.elementos.listaFiltroComprobacionStock.html).toContain('Frutas');
    expect(pagina.elementos.id_familia.valor).toBe('');

    pagina.contexto.quitarFiltroComprobacionStock('familia', '9');
    pagina.contexto.iniciarComprobacionStockDesdeModal();

    expect(pagina.ultima().data).toMatchObject({ idsFamiliaFiltro: '7', idsProveedorFiltro: '' });
  });

  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Con un proveedor en su caja, la petición lo lleva, y las familias van vacías.
   */
  test('el proveedor de la caja viaja en la petición de empezar', () => {
    const pagina = paginaDePrueba({ id_proveedor: { valor: '42' }, Proveedor: { valor: 'Lácteos' } });

    pagina.contexto.iniciarComprobacionStockDesdeModal();

    expect(pagina.ultima().data).toMatchObject({ idsFamiliaFiltro: '', idsProveedorFiltro: '42' });
  });

  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Con una familia añadida, un proveedor no se añade: el modal avisa y la comprobación
   *   no empieza.
   */
  test('familias y proveedores a la vez: avisa y no empieza', () => {
    const pagina = paginaDePrueba({ id_familia: { valor: '7' }, Familia: { valor: 'Carnes' }, id_proveedor: { valor: '42' } });
    pagina.contexto.agregarFiltroComprobacionStock('familia');

    pagina.contexto.iniciarComprobacionStockDesdeModal();

    expect(pagina.peticiones).toHaveLength(0);
    expect(pagina.elementos.avisoFiltroComprobacionStock.html).toContain('no los dos');
  });

  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Sin elegir nada, la petición no lleva filtro: se comprueba el catálogo entero.
   */
  test('sin elegir nada, la petición de empezar no lleva filtro', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.iniciarComprobacionStockDesdeModal();

    expect(pagina.ultima().data).toMatchObject({ idsFamiliaFiltro: '', idsProveedorFiltro: '' });
  });
});
