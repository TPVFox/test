/**
 * «Cambiar estado» de los listados de ventas, en `modulos/mod_venta/funciones.js`: el botón pide la ventana y la abre;
 * «Cambiar» manda los marcados y el estado, pregunta si alguno tiene un temporal y avisa si la orden lo rechaza.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba; `alert`, `confirm` y la ventana modal son de pega.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_venta/funciones.js');

function paginaDePrueba({ estado = 'Procesado', acepta = true } = {}) {
  const pagina = { peticiones: [], avisos: [], preguntas: [], modales: [], cerradas: 0, recargas: 0 };
  const $ = () => ({ val: () => estado });
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    alert: (texto) => { pagina.avisos.push(String(texto)); },
    confirm: (texto) => { pagina.preguntas.push(String(texto)); return acepta; },
    console: { log() {} },
    window: { location: { href: '', reload: () => { pagina.recargas += 1; } } },
    location: { reload: () => { pagina.recargas += 1; } },
    abrirModal: (titulo, html) => { pagina.modales.push([titulo, html]); },
    cerrarPopUp: () => { pagina.cerradas += 1; },
  });

  return pagina;
}

describe('cambiar el estado de los documentos marcados del listado', () => {
  /** @comportamiento El botón pide la ventana del listado y la abre; si la orden lo rechaza, avisa. */
  test('el botón abre la ventana o avisa', () => {
    const bien = paginaDePrueba();
    const mal = paginaDePrueba();

    bien.contexto.cambioEstadoSeleccionDocumentos('pedido', [{ value: '3' }, { value: '5' }]);
    bien.peticiones[0].success(JSON.stringify({ html: '<select id="Nuevo_estado_documentos"></select>' }));
    mal.contexto.cambioEstadoSeleccionDocumentos('pedido', [{ value: '3' }]);
    mal.peticiones[0].success(JSON.stringify({ error: 'No tiene permiso para cambiar el estado.' }));

    expect(bien.peticiones[0].data).toEqual({ pulsado: 'modalCambioEstado', dedonde: 'pedido' });
    expect(bien.modales).toEqual([['Cambiar estado', '<select id="Nuevo_estado_documentos"></select>']]);
    expect(mal.modales).toEqual([['Cambiar estado', 'No tiene permiso para cambiar el estado.']]);
  });

  /** @comportamiento «Cambiar» manda los marcados; con temporales pregunta y, aceptado, repite confirmado y recarga. */
  test('cambiar pregunta por los temporales y recarga', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.cambioEstadoSeleccionDocumentos('albaran', [{ value: '3' }, { value: '5' }]);
    pagina.contexto.cambiarEstadoDocumentos('albaran');
    pagina.peticiones[1].success(JSON.stringify({ temporales: ['5'], pregunta: 'Se están editando: 5. <button>Cambiar igualmente</button>' }));
    // El botón «Cambiar igualmente» de la pregunta
    pagina.contexto.cambiarEstadoDocumentos('albaran', 1);
    pagina.peticiones[2].success(JSON.stringify({}));

    expect(pagina.peticiones[1].data).toEqual({ pulsado: 'cambiarEstadoDocumentos', dedonde: 'albaran', ids: ['3', '5'], estado: 'Procesado', confirmado: 0 });
    expect(pagina.modales[0]).toEqual(['Cambiar estado', 'Se están editando: 5. <button>Cambiar igualmente</button>']);
    expect(pagina.peticiones[2].data.estado).toBe('Procesado');
    expect(pagina.peticiones[2].data.confirmado).toBe(1);
    expect(pagina.recargas).toBe(1);
  });

  /** @comportamiento Sin aceptar la pregunta, no se repite; con un error de la orden, avisa y no recarga. */
  test('sin aceptar no cambia, y el error se avisa', () => {
    const rechaza = paginaDePrueba({ acepta: false });
    const error = paginaDePrueba();

    rechaza.contexto.cambioEstadoSeleccionDocumentos('factura', [{ value: '7' }]);
    rechaza.contexto.cambiarEstadoDocumentos('factura');
    rechaza.peticiones[1].success(JSON.stringify({ temporales: ['7'], pregunta: 'Se están editando: 7.' }));
    error.contexto.cambioEstadoSeleccionDocumentos('factura', [{ value: '7' }]);
    error.contexto.cambiarEstadoDocumentos('factura');
    error.peticiones[1].success(JSON.stringify({ error: 'El estado no es válido.' }));

    expect(rechaza.peticiones).toHaveLength(2);
    expect(rechaza.recargas).toBe(0);
    expect(error.modales[0]).toEqual(['Cambiar estado', 'El estado no es válido.']);
    expect(error.recargas).toBe(0);
  });
});
