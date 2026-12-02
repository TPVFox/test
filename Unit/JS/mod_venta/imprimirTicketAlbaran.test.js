/**
 * El albarán de cliente por la impresora de tickets, en `modulos/mod_venta/funciones.js`: la acción del listado, que
 * exige un solo albarán marcado; la ventana que elige el modelo; y la orden que lo imprime.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba que apunta las peticiones; `alert`, la ventana
 * modal y `leerChecked` son de pega.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_venta/funciones.js');

function paginaDePrueba(marcados = ['7']) {
  const pagina = { peticiones: [], avisos: [], modales: [], cerradas: 0 };
  const $ = () => ({});
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    alert: (texto) => { pagina.avisos.push(String(texto)); },
    console: { log() {} },
    window: { location: { href: '' } },
    document: { getElementById: () => ({ value: '' }) },
    leerChecked: () => marcados.map((valor) => ({ value: valor })),
    abrirModal: (titulo, html) => { pagina.modales.push([titulo, html]); },
    cerrarPopUp: () => { pagina.cerradas += 1; },
  });
  pagina.responder = (respuesta, n = pagina.peticiones.length - 1) => pagina.peticiones[n].success(JSON.stringify(respuesta));

  return pagina;
}

describe('el albarán por la impresora de tickets', () => {
  /** @comportamiento Desde el listado, con un solo albarán marcado, pide la ventana y la abre; sin uno solo, avisa. */
  test('la acción del listado abre la ventana del albarán marcado', () => {
    const uno = paginaDePrueba();
    const dos = paginaDePrueba(['7', '8']);

    uno.contexto.metodoClick('imprimirTicket', 'albaran');
    uno.responder({ html: '<button>Como ticket</button>' });
    dos.contexto.metodoClick('imprimirTicket', 'albaran');

    expect(uno.peticiones[0].data).toEqual({ pulsado: 'abrirImprimirTicket', id: '7' });
    expect(uno.modales).toEqual([['Imprimir ticket', '<button>Como ticket</button>']]);
    expect(dos.modales).toHaveLength(1);
    expect(dos.peticiones).toHaveLength(0);
  });

  /** @comportamiento Imprimir manda el albarán y el modelo, cierra la ventana y avisa del error si lo hay. */
  test('imprimir manda el modelo y avisa del error', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.imprimirTicketAlbaran(7, 'entrega');
    pagina.responder({ error: 'No se encuentra la impresora de tickets.' });

    expect(pagina.peticiones[0].data).toEqual({ pulsado: 'imprimirTicketAlbaran', id: 7, modelo: 'entrega' });
    expect(pagina.cerradas).toBe(1);
    expect(pagina.modales).toEqual([['Imprimir ticket', 'No se encuentra la impresora de tickets.']]);
  });
});
