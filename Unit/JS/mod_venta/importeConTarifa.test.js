/**
 * El importe de la línea que se añade a mano a un documento de cliente, en `modulos/mod_venta/funciones.js`
 * (`buscarProductos()`): con tarifa del cliente, al precio de la tarifa, el mismo que enseña la línea; sin ella, al PVP.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba; la fila pintada y la ventana son de pega.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_venta/funciones.js');

function anadir(datos) {
  const pagina = { peticiones: [] };
  const $ = () => ({ val: () => '', html: () => '', focus: () => {}, select: () => {} });
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    console: { log() {} },
    cabecera: { idCliente: 5 },
    productos: [],
    adjuntos: [],
    cerrarPopUp: () => {},
    AgregarFilaProductosAl: () => {},
    resetCampo: () => {},
    ponerFocus: () => {},
    document: { getElementById: () => ({ value: '' }) },
  });
  pagina.contexto.buscarProductos('idArticulo', 'a.idArticulo', 'idArticulo', '9', 'pedido');
  pagina.peticiones[0].success(JSON.stringify({ Nitems: 1, datos: [datos] }));

  return pagina.contexto.productos[0];
}

const producto = { codBarras: '', articulo_name: 'Pan', crefTienda: 'P', idArticulo: '9', iva: '4.00', pvpCiva: '2.08', pvpSiva: '2.00' };

describe('el importe de la línea añadida a mano', () => {
  /** @comportamiento Con tarifa del cliente, el precio y el importe de la línea son los de la tarifa. */
  test('con tarifa, el importe a la tarifa', () => {
    const linea = anadir({ ...producto, pvpCivaCLI: '1.56', pvpSivaCLI: '1.50' });

    expect([linea.precioCiva, linea.pvpSiva, linea.importe]).toEqual(['1.56', '1.50', '1.50']);
  });

  /** @comportamiento Sin tarifa, el precio y el importe son los del PVP, como hoy. */
  test('sin tarifa, el importe al PVP', () => {
    const linea = anadir({ ...producto, pvpCivaCLI: null, pvpSivaCLI: null });

    expect([linea.precioCiva, linea.pvpSiva, linea.importe]).toEqual(['2.08', '2.00', '2.00']);
  });
});
