/**
 * La descarga de las facturas de un proveedor desde su ficha (`modulos/mod_proveedor/funciones.js`,
 * `descargarFacturasCsv`): un formulario oculto que se envía por POST a la petición de fondo.
 *
 * Se ejecuta en un contexto propio de Node con un `document` de pega que apunta los elementos que se
 * crean, lo que se añade a la página y los formularios que se envían.
 *
 * @etiquetas estado-actual
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_proveedor/funciones.js');

function paginaDePrueba() {
  const pagina = { enviados: [], enLaPagina: [] };
  const crear = (etiqueta) => {
    const el = { etiqueta, hijos: [] };
    el.appendChild = (hijo) => { el.hijos.push(hijo); };
    el.submit = () => { pagina.enviados.push(el); };
    return el;
  };
  pagina.document = {
    createElement: crear,
    body: {
      appendChild: (el) => { pagina.enLaPagina.push(el); },
      removeChild: (el) => { pagina.enLaPagina = pagina.enLaPagina.filter((otro) => otro !== el); },
    },
  };
  pagina.contexto = cargarScriptGlobal(FUNCIONES, { console: { log() {} }, document: pagina.document, $: () => ({}) });
  return pagina;
}

describe('la descarga de las facturas', () => {
  test('el botón envía la orden de descargar y el proveedor en un formulario oculto', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.descargarFacturasCsv(15);

    expect(pagina.enviados).toHaveLength(1);
    const formulario = pagina.enviados[0];
    expect(formulario.etiqueta).toBe('form');
    expect(formulario.method).toBe('POST');
    expect(formulario.action).toBe('tareas.php');
    expect(formulario.hijos.map((campo) => [campo.type, campo.name, String(campo.value)])).toEqual([
      ['hidden', 'pulsado', 'exportarFacturasCsv'],
      ['hidden', 'idProveedor', '15'],
    ]);
    expect(pagina.enLaPagina).toHaveLength(0);
  });
});
