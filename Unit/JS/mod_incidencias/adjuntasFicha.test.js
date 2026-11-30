/**
 * El botón «Incidencias Adjuntas» de las fichas de proveedor y de cliente (`abrirIncidenciasAdjuntas()` de
 * `modulos/mod_proveedor/funciones.js` y `modulos/mod_cliente/funciones.js`), como el de los documentos: pide la
 * ventana a las tareas de su módulo y la abre.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const MODULOS = path.resolve(__dirname, '../../../../TPVFox/modulos');

/** Un jQuery mínimo que guarda la petición, y un `abrirModal` de prueba. */
function fichaDe(modulo) {
  const ficha = { peticion: null };
  const $ = () => ({ ready: () => {}, on: () => {}, val: () => '', click: () => {} });
  $.ajax = (opciones) => { ficha.peticion = opciones; };
  $.parseJSON = JSON.parse;
  ficha.abrirModal = jest.fn();
  ficha.contexto = cargarScriptGlobal(path.join(MODULOS, modulo, 'funciones.js'), {
    $, jQuery: $, abrirModal: ficha.abrirModal, alert: jest.fn(), console: { log() {} }, document: {}, window: {},
  });

  return ficha;
}

describe('el botón de incidencias adjuntas de las fichas', () => {
  /**
   * @etiquetas defecto
   *
   * @comportamiento Pulsar «Incidencias Adjuntas» en la ficha de un proveedor o de un cliente pide la ventana a las
   *   tareas de su módulo y la abre con el título de los documentos.
   */
  test.each([
    ['mod_proveedor', 7, 'mod_proveedores', 'proveedor'],
    ['mod_cliente', 8, 'mod_clientes', 'cliente'],
  ])('en %s pide la ventana y la abre', (modulo, id, origen, vista) => {
    const ficha = fichaDe(modulo);

    ficha.contexto.abrirIncidenciasAdjuntas(id, origen, vista);
    ficha.peticion.success(JSON.stringify({ html: '<table></table>' }));

    expect(ficha.peticion.url).toBe('tareas.php');
    expect(ficha.peticion.data).toEqual({ pulsado: 'abrirIncidenciasAdjuntas', id, modulo: origen, dedonde: vista });
    expect(ficha.abrirModal).toHaveBeenCalledWith('Listado de incidencias ', '<table></table>');
  });
});
