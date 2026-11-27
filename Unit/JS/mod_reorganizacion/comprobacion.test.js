/**
 * El JavaScript de la Comprobación de existencias (`modulos/mod_reorganizacion/comprobacion.js`): en el
 * ejercicio vigente, el bucle por lotes del listado —empezar, un lote tras otro con su barra, y al
 * terminar componer y pintar—, y qué hace si un lote se rechaza o la petición falla.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba que guarda el estado de cada
 * elemento —valor, si está marcado o desactivado y su contenido— y apunta las peticiones sin enviarlas:
 * el caso responde, o hace fallar, la última. La barra de progreso se sustituye por una función que
 * apunta sus llamadas.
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
    map: () => ({ get: () => [] }),
  });
  const $ = (selector) => envoltorio(elemento(String(selector).replace(/^[#.]/, '')));
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  pagina.contexto = cargarScriptGlobal(COMPROBACION, {
    $,
    jQuery: $,
    document: { getElementById: () => ({}), createElement: () => ({}), body: { appendChild() {}, removeChild() {} } },
    BarraProceso: jest.fn(),
    console: { log() {} },
  });
  pagina.ultima = () => pagina.peticiones[pagina.peticiones.length - 1];
  pagina.responder = (respuesta) => pagina.ultima().success(JSON.stringify(respuesta));
  pagina.fallar = () => pagina.ultima().error({ status: 500 }, 'error', 'Internal Server Error');
  return pagina;
}

describe('el bucle del ejercicio vigente', () => {
  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Empezar pide el contexto y los lotes; después pide los lotes uno tras otro, cada
   *   uno con el contexto y su resumen tal como llegaron, moviendo la barra; al terminar el último,
   *   pide componer con todos los lotes recibidos, pinta lo que llega y habilita la descarga, en el
   *   panel del resultado, apartado de las operaciones del listado.
   */
  test('pide los lotes uno tras otro, compone al terminar y habilita la descarga', () => {
    const pagina = paginaDePrueba({ btnComprobacionStockExportar: { desactivado: true } });
    const contexto = { ano: '2026', fechaCorte: '2026-11-26' };

    pagina.contexto.comprobarExistenciasVigente();
    expect(pagina.ultima().data.pulsado).toBe('iniciarComprobacionStockVigente');
    pagina.responder({ ok: true, contexto, resumen: 'R', lotes: [[1, 2], [3]] });

    expect(pagina.ultima().data).toMatchObject({ pulsado: 'loteComprobacionStockVigente', contexto: JSON.stringify(contexto), resumen: 'R', ids: '1,2' });
    pagina.responder({ ok: true, filas: [{ idArticulo: 1 }], resumen: 'L1' });
    expect(pagina.ultima().data).toMatchObject({ pulsado: 'loteComprobacionStockVigente', ids: '3' });
    pagina.responder({ ok: true, filas: [], resumen: 'L2' });

    expect(pagina.ultima().data).toMatchObject({
      pulsado: 'componerComprobacionStockVigente',
      contexto: JSON.stringify(contexto),
      resumen: 'R',
      lotes: JSON.stringify([{ filas: [{ idArticulo: 1 }], resumen: 'L1' }, { filas: [], resumen: 'L2' }]),
    });
    pagina.responder({ ok: true, html: '<table>resultado</table>' });

    expect(pagina.elementos.areaComprobacionStock.html).toBe('<table>resultado</table>');
    expect(pagina.elementos.btnComprobacionStockExportar.desactivado).toBe(false);
    expect(pagina.contexto.BarraProceso).toHaveBeenLastCalledWith(2, 2, '-comprobacion-stock');
    expect(pagina.elementos.panelComprobacionStock.visible).toBe(true);
    expect(pagina.elementos.tituloComprobacionStock.html).toBe('ejercicio vigente');
  });

  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Si un lote se rechaza, el bucle para y enseña el motivo: no pide más lotes, no
   *   compone, y la descarga sigue sin habilitar.
   */
  test('si un lote se rechaza, para, enseña el motivo y no habilita la descarga', () => {
    const pagina = paginaDePrueba({ btnComprobacionStockExportar: { desactivado: true } });

    pagina.contexto.comprobarExistenciasVigente();
    pagina.responder({ ok: true, contexto: {}, resumen: 'R', lotes: [[1], [2]] });
    pagina.responder({ ok: false, html: '<div>El contexto no es el que salió</div>' });

    expect(pagina.peticiones).toHaveLength(2);
    expect(pagina.elementos.areaComprobacionStock.html).toBe('<div>El contexto no es el que salió</div>');
    expect(pagina.elementos.btnComprobacionStockExportar.desactivado).toBe(true);
  });

  /**
   * @etiquetas estado-actual
   *
   * @comportamiento Si la petición de un lote falla en el servidor, el bucle para y avisa de que la
   *   comprobación no terminó: no compone ni habilita la descarga.
   */
  test('si la petición de un lote falla, avisa de que no terminó y no habilita la descarga', () => {
    const pagina = paginaDePrueba({ btnComprobacionStockExportar: { desactivado: true } });

    pagina.contexto.comprobarExistenciasVigente();
    pagina.responder({ ok: true, contexto: {}, resumen: 'R', lotes: [[1], [2]] });
    pagina.fallar();

    expect(pagina.peticiones).toHaveLength(2);
    expect(pagina.elementos.areaComprobacionStock.html).toContain('no terminó');
    expect(pagina.elementos.btnComprobacionStockExportar.desactivado).toBe(true);
  });
});
