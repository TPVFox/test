/**
 * «Cambiar estado» del listado de pedidos de proveedor, en `modulos/mod_compras/funciones.js`: con pedidos marcados
 * pide la ventana y la abre; «Cambiar» manda los marcados y el estado, pregunta si alguno tiene temporal y avisa de un
 * error.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba; `alert`, `confirm`, la ventana modal y la
 * recarga son de pega, y los marcados los pone el caso.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_compras/funciones.js');

function paginaDePrueba(marcados, { estado = 'Facturado', acepta = true } = {}) {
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
    location: { reload: () => { pagina.recargas += 1; } },
    window: { location: { href: '' } },
    abrirModal: (titulo, html) => { pagina.modales.push([titulo, html]); },
    cerrarPopUp: () => { pagina.cerradas += 1; },
    VerIdSeleccionado: () => { pagina.contexto.checkID = marcados; },
  });

  return pagina;
}

describe('cambiar el estado de los pedidos de proveedor marcados', () => {
  /** @comportamiento Con pedidos marcados pide la ventana y la abre; si la orden lo rechaza, avisa. */
  test('el botón abre la ventana o avisa', () => {
    const bien = paginaDePrueba(['3', '5']);
    const mal = paginaDePrueba(['3']);

    bien.contexto.metodoClick('cambiarEstado', 'pedidos');
    bien.peticiones[0].success(JSON.stringify({ html: '<select id="Nuevo_estado_pedidos"></select>' }));
    mal.contexto.metodoClick('cambiarEstado', 'pedidos');
    mal.peticiones[0].success(JSON.stringify({ error: 'No tiene permiso para cambiar el estado.' }));

    expect(bien.peticiones[0].data).toEqual({ pulsado: 'modalPedidosCambioEstado' });
    expect(bien.modales).toEqual([['Cambiar estado de pedidos', '<select id="Nuevo_estado_pedidos"></select>']]);
    expect(mal.modales).toEqual([['Cambiar estado de pedidos', 'No tiene permiso para cambiar el estado.']]);
  });

  /** @comportamiento «Cambiar» manda los marcados; con temporales pregunta y, aceptado, repite confirmado y recarga. */
  test('cambiar pregunta por los temporales y recarga', () => {
    const pagina = paginaDePrueba(['3', '5']);

    pagina.contexto.cambiarEstadoVariosPedidos();
    pagina.peticiones[0].success(JSON.stringify({ temporales: ['5'], pregunta: 'Se están editando: 5. <button>Cambiar igualmente</button>' }));
    // El botón «Cambiar igualmente» de la pregunta
    pagina.contexto.cambiarEstadoVariosPedidos(1);
    pagina.peticiones[1].success(JSON.stringify({}));

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'cambiarEstadoVariosPedidos', ids: ['3', '5'], estado: 'Facturado', confirmado: 0 });
    expect(pagina.modales[0]).toEqual(['Cambiar estado de pedidos', 'Se están editando: 5. <button>Cambiar igualmente</button>']);
    expect(pagina.peticiones[1].data.estado).toBe('Facturado');
    expect(pagina.peticiones[1].data.confirmado).toBe(1);
    expect(pagina.recargas).toBe(1);
  });

  /** @comportamiento Sin aceptar la pregunta no se repite; con un error de la orden, avisa y no recarga. */
  test('sin aceptar no cambia, y el error se avisa', () => {
    const rechaza = paginaDePrueba(['7'], { acepta: false });
    const error = paginaDePrueba(['7']);

    rechaza.contexto.cambiarEstadoVariosPedidos();
    rechaza.peticiones[0].success(JSON.stringify({ temporales: ['7'], pregunta: 'Se están editando: 7.' }));
    error.contexto.cambiarEstadoVariosPedidos();
    error.peticiones[0].success(JSON.stringify({ error: 'El estado no es válido.' }));

    expect(rechaza.peticiones).toHaveLength(1);
    expect(rechaza.recargas).toBe(0);
    expect(error.modales).toEqual([['Cambiar estado de pedidos', 'El estado no es válido.']]);
    expect(error.recargas).toBe(0);
  });
});
