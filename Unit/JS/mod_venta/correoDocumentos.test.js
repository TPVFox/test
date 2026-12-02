/**
 * Enviar por correo al cliente su pedido, albarán o factura, en `modulos/mod_venta/funciones.js`: el sobre pide la
 * ventana y la abre, o avisa del error; enviar manda el formulario y dice si se envió.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba; `alert` y la ventana modal son de pega.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_venta/funciones.js');

function paginaDePrueba() {
  const pagina = { peticiones: [], envios: [], avisos: [], modales: [], cerradas: 0 };
  const $ = () => ({ serialize: () => 'pulsado=enviarEmail&id=7' });
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.post = (url, datos, alTerminar) => { pagina.envios.push({ url, datos, alTerminar }); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    alert: (texto) => { pagina.avisos.push(String(texto)); },
    console: { log() {} },
    window: { location: { href: '' } },
    document: { getElementById: () => ({ value: '' }) },
    abrirModal: (titulo, html) => { pagina.modales.push([titulo, html]); },
    cerrarPopUp: () => { pagina.cerradas += 1; },
  });

  return pagina;
}

describe('enviar un documento de cliente por correo', () => {
  /** @comportamiento El sobre pide la ventana del documento y la abre; si la orden lo rechaza, avisa. */
  test('el sobre abre la ventana o avisa', () => {
    const bien = paginaDePrueba();
    const mal = paginaDePrueba();

    bien.contexto.formularioEnvioEmail(7, 'albaran');
    bien.peticiones[0].success(JSON.stringify({ html: '<form id="FormEmail"></form>' }));
    mal.contexto.formularioEnvioEmail(7, 'factura');
    mal.peticiones[0].success(JSON.stringify({ error: 'El cliente no tiene correo en su ficha.' }));

    expect(bien.peticiones[0].data).toEqual({ pulsado: 'obtenerFormularioEmail', dedonde: 'albaran', id: 7 });
    expect(bien.modales).toEqual([['Enviar por email el albaran', '<form id="FormEmail"></form>']]);
    expect(mal.modales).toEqual([['Enviar por email el factura', 'El cliente no tiene correo en su ficha.']]);
  });

  /** @comportamiento Enviar cierra la ventana, manda el formulario y dice si se envió o qué falló. */
  test('enviar dice si se envió', () => {
    const pagina = paginaDePrueba();

    pagina.contexto.enviarCorreo();
    pagina.envios[0].alTerminar(JSON.stringify({ envio_destinatario: 'OK', subido_enviados: 'OK' }));
    pagina.contexto.enviarCorreo();
    pagina.envios[1].alTerminar(JSON.stringify({ error: 'No tiene permiso para enviar documentos por correo.' }));

    expect(pagina.envios[0].datos).toBe('pulsado=enviarEmail&id=7');
    expect(pagina.cerradas).toBe(2);
    expect(pagina.modales[0][1]).toContain('Fue enviado correctamente');
    expect(pagina.modales[1][1]).toContain('No tiene permiso para enviar documentos por correo.');
  });
});
