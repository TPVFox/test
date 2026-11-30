/**
 * El botón de las incidencias de una ficha de proveedor o de cliente (`mostrarIncidenciasFicha()` de
 * `modulos/mod_incidencias/funciones.js`): enseña la tabla oculta y, al volver a pulsarlo, la oculta.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_incidencias/funciones.js');

/** Un jQuery mínimo con el bloque de la tabla, oculto o no. */
function fichaConBloque(oculto) {
  const bloque = { hidden: oculto };
  const $ = () => ({
    prop: (nombre, valor) => {
      if (valor === undefined) {
        return bloque[nombre];
      }
      bloque[nombre] = valor;
      return undefined;
    },
  });
  const contexto = cargarScriptGlobal(FUNCIONES, { $, console: { log() {} } });

  return { contexto, bloque };
}

describe('el botón de las incidencias de una ficha', () => {
  /**
   * @etiquetas defecto
   *
   * @comportamiento Pulsar «Mostrar incidencias» enseña la tabla si está oculta y la oculta si se ve.
   */
  test('pulsarlo enseña la tabla oculta, y volver a pulsarlo la oculta', () => {
    const oculta = fichaConBloque(true);
    const visible = fichaConBloque(false);

    oculta.contexto.mostrarIncidenciasFicha();
    visible.contexto.mostrarIncidenciasFicha();

    expect(oculta.bloque.hidden).toBe(false);
    expect(visible.bloque.hidden).toBe(true);
  });
});
