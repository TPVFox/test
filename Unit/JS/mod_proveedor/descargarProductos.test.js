/**
 * La descarga de los productos de un proveedor desde su listado (`modulos/mod_proveedor/funciones.js`,
 * `descargarProductosCsv`): un formulario oculto que se envía por POST a la petición de fondo, como la de
 * las facturas.
 *
 * Se ejecuta en un contexto propio de Node con un `document` de pega que apunta los elementos que se
 * crean, lo que se añade a la página y los formularios que se envían.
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

describe('la descarga de los productos', () => {
  /**
   * @estado rojo
   * @codigo-afectado modulos/mod_proveedor/funciones.js
   *
   * @que-ocurre-hoy El listado de productos de un proveedor no se puede descargar.
   * @que-deberia-ocurrir Que el botón envíe la orden y el proveedor a la petición de fondo.
   * @por-que-ocurre La descarga es nueva (`TQO/CC-2026-005`).
   * @como-deberia-funcionar Un formulario oculto, como la descarga de facturas.
   */
  test('el botón envía la orden de descargar y el proveedor en un formulario oculto', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.descargarProductosCsv(15);

    expect(pagina.enviados).toHaveLength(1);
    const formulario = pagina.enviados[0];
    expect([formulario.etiqueta, formulario.method, formulario.action]).toEqual(['form', 'POST', '../tareas.php']);
    expect(formulario.hijos.map((campo) => [campo.type, campo.name, String(campo.value)])).toEqual([
      ['hidden', 'pulsado', 'exportarProductosCsv'],
      ['hidden', 'idProveedor', '15'],
    ]);
    expect(pagina.enLaPagina).toHaveLength(0);
  });
});
