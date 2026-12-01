/**
 * Cambiar la descripción de una línea del pedido de cliente, en `modulos/mod_venta/js/AccionesDirectas.js`: Enter en
 * su caja guarda el texto en la línea y graba el temporal, como en el pedido de proveedor.
 *
 * Se ejecuta en un contexto propio de Node; la caja, los productos y la grabación del temporal son de pega.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const ACCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_venta/js/AccionesDirectas.js');

describe('cambiar la descripción de una línea del pedido', () => {
  /** @comportamiento Enter en la caja de la fila 2 cambia la descripción de esa línea y graba el temporal del pedido. */
  test('Enter guarda la descripción y graba el temporal', () => {
    const grabados = [];
    const contexto = cargarScriptGlobal(ACCIONES, {
      console: { log() {} },
      productos: [{ cdetalle: 'Pan' }, { cdetalle: 'Leche' }],
      addTemporal: (dedonde) => { grabados.push(dedonde); },
    });
    const caja = { fila: '2', darValor: () => 'Leche sin lactosa', darParametro: (nombre) => (nombre === 'dedonde' ? 'pedido' : '') };

    contexto.controladorAcciones(caja, 'cambio_descripcion', 13);

    expect(contexto.productos.map((p) => p.cdetalle)).toEqual(['Pan', 'Leche sin lactosa']);
    expect(grabados).toEqual(['pedido']);
  });

  /** @comportamiento Antes de la acción, la caja de la descripción toma su identificador del evento y saca su fila, como las de unidades y precio. */
  test('la caja sabe su fila', () => {
    const contexto = cargarScriptGlobal(ACCIONES, { console: { log() {} }, productos: [{}, {}, {}] });

    // Como teclado.js: after_constructor con el evento de la caja, y before_constructor
    const padre = contexto.after_constructor({ id_input: 'Descripcion_Fila', parametros: {} }, { target: { id: 'Descripcion_Fila_3' } });
    const caja = contexto.before_constructor(padre);

    expect(caja.fila).toBe('3');
  });
});
