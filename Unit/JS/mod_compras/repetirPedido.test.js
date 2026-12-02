/**
 * Repetir un pedido de proveedor desde el listado, en `modulos/mod_compras/funciones.js`: con un solo pedido marcado
 * pide la orden y abre el temporal nuevo, avisando de los productos de baja; si no, el aviso de «Ver».
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba; `alert` y la dirección son de pega, y los
 * marcados los pone el caso.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_compras/funciones.js');

function paginaDePrueba(marcados) {
  const pagina = { peticiones: [], avisos: [], modales: [], window: { location: { href: '' } } };
  const $ = () => ({ val: () => '' });
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    alert: (texto) => { pagina.avisos.push(String(texto)); },
    console: { log() {} },
    window: pagina.window,
    VerIdSeleccionado: () => { pagina.contexto.checkID = marcados; },
    abrirModal: (titulo, html) => { pagina.modales.push([titulo, html]); },
  });

  return pagina;
}

describe('repetir un pedido de proveedor', () => {
  /** @comportamiento Con un pedido marcado pide la orden y abre el temporal; avisa de los productos de baja. */
  test('repite el pedido marcado y abre su temporal', () => {
    const pagina = paginaDePrueba(['12']);

    pagina.contexto.metodoClick('Repetir', 'pedido');
    pagina.peticiones[0].success(JSON.stringify({ id: 40, bajas: ['Ciruela de baja'], avisoBajas: 'Ciruela de baja <a href="./pedido.php?tActual=40">Abrir el pedido</a>' }));
    const sinBajas = paginaDePrueba(['12']);
    sinBajas.contexto.metodoClick('Repetir', 'pedido');
    sinBajas.peticiones[0].success(JSON.stringify({ id: 41, bajas: [] }));

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'repetirPedido', id: '12' });
    // Con productos de baja, el aviso y su botón para abrir el pedido; sin ellos, se abre
    expect(pagina.modales).toEqual([['Repetir pedido', 'Ciruela de baja <a href="./pedido.php?tActual=40">Abrir el pedido</a>']]);
    expect(sinBajas.window.location.href).toBe('./pedido.php?tActual=41');
  });

  /** @comportamiento Sin un solo pedido marcado avisa y no pide nada; un error de la orden se avisa y no se sale. */
  test('sin un solo marcado o con error, avisa', () => {
    const ninguno = paginaDePrueba([]);
    const error = paginaDePrueba(['12']);

    ninguno.contexto.metodoClick('Repetir', 'pedido');
    error.contexto.metodoClick('Repetir', 'pedido');
    error.peticiones[0].success(JSON.stringify({ error: 'No tiene permiso para crear pedidos.' }));

    expect(ninguno.peticiones).toHaveLength(0);
    expect(ninguno.avisos[0]).toContain('Solo puedes tener uno seleccionado');
    expect(error.modales).toEqual([['Repetir pedido', 'No tiene permiso para crear pedidos.']]);
    expect(error.window.location.href).toBe('');
  });
});
