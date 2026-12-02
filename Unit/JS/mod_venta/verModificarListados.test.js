/**
 * «Ver» y «Modificar» de los listados de pedidos, albaranes y facturas de ventas, en `modulos/mod_venta/funciones.js`:
 * abren el documento marcado como los iconos de su fila; sin un solo marcado, avisan.
 *
 * Se ejecuta en un contexto propio de Node; `alert`, la dirección y los marcados son de pega.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_venta/funciones.js');

function paginaDePrueba(marcados) {
  const pagina = { avisos: [], modales: [], window: { location: { href: '' } } };
  const $ = () => ({ val: () => '' });
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    alert: (texto) => { pagina.avisos.push(String(texto)); },
    console: { log() {} },
    window: pagina.window,
    leerChecked: () => marcados.map((value) => ({ value })),
    abrirModal: (titulo, html) => { pagina.modales.push([titulo, html]); },
  });

  return pagina;
}

describe('ver y modificar desde los listados de ventas', () => {
  /** @comportamiento Con un documento marcado, «Ver» y «Modificar» abren su pantalla como los iconos de su fila. */
  test.each([
    ['pedido', 'Ver', './pedido.php?id=7&estado=ver'],
    ['pedido', 'Modificar', './pedido.php?id=7&accion=editar'],
    ['albaran', 'Ver', './albaran.php?id=7&estado=ver'],
    ['albaran', 'Modificar', './albaran.php?id=7&accion=editar'],
    ['factura', 'Ver', './factura.php?id=7&accion=ver'],
    ['factura', 'Modificar', './factura.php?id=7&accion=editar'],
  ])('%s: %s', (dedonde, pulsado, direccion) => {
    const pagina = paginaDePrueba(['7']);

    pagina.contexto.metodoClick(pulsado, dedonde);

    expect(pagina.window.location.href).toBe(direccion);
  });

  /** @comportamiento Sin un solo documento marcado, avisan y no se van. */
  test('sin un solo marcado, avisa', () => {
    const ninguno = paginaDePrueba([]);
    const dos = paginaDePrueba(['7', '8']);

    ninguno.contexto.metodoClick('Ver', 'pedido');
    dos.contexto.metodoClick('Modificar', 'factura');

    expect(ninguno.modales[0][1]).toContain('Solo puedes tener uno seleccionado');
    expect(dos.modales[0][1]).toContain('Solo puedes tener uno seleccionado');
    expect([ninguno.window.location.href, dos.window.location.href]).toEqual(['', '']);
  });
});
