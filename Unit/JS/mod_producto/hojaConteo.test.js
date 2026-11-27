/**
 * El JavaScript de la hoja de conteo (`modulos/mod_producto/funciones.js` y `js/AccionesDirectas.js`):
 * añadir productos de uno en uno con la fila de entrada, como en un albarán —un resultado se añade, varios
 * abren el modal, el elegido en el modal se añade—, en bloque por identificadores, familia o proveedor, el
 * proveedor elegido en su modal, y borrar un ajuste antiguo de la lista.
 *
 * Los dos ficheros se ejecutan en un mismo contexto propio de Node, con un jQuery de prueba que guarda el
 * valor de cada caja por su `#id` y apunta las peticiones sin enviarlas: el caso responde por la petición.
 */

'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_producto/funciones.js');
const ACCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_producto/js/AccionesDirectas.js');

/** Una hoja de prueba: `valores` da el valor de cada caja por su id, y `marcadas`, las casillas marcadas. */
function hojaDePrueba({ valores = {}, marcadas = [], confirmar = true } = {}) {
  const pagina = { peticiones: [], html: {} };
  const envoltorio = (id) => new Proxy({}, {
    get: (_, metodo) => {
      if (metodo === 'val') return (valor) => (valor === undefined ? valores[id] ?? '' : (valores[id] = valor));
      if (metodo === 'is') return () => marcadas.includes(id);
      if (metodo === 'html' || metodo === 'text') return (contenido) => { if (contenido !== undefined) pagina.html[id] = contenido; };
      return () => envoltorio(id);
    },
  });
  const $ = (selector) => {
    if (typeof selector === 'function') {
      selector();
      return envoltorio('');
    }
    return envoltorio(typeof selector === 'string' && selector.startsWith('#') ? selector.slice(1).split(' ')[0] : '');
  };
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.post = (url, data) => { pagina.peticiones.push({ url, data }); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    document: {},
    alert: jest.fn(),
    confirm: jest.fn(() => confirmar),
    abrirModal: jest.fn(),
    cerrarPopUp: jest.fn(),
    focusAlLanzarModal: jest.fn(),
    location: { reload: jest.fn() },
    window: { location: { href: '' }, open: jest.fn() },
    console: { log() {} },
    idHojaConteo: 7,
  });
  vm.runInContext(fs.readFileSync(ACCIONES, 'utf8'), pagina.contexto, { filename: ACCIONES });
  pagina.peticion = (indice = pagina.peticiones.length - 1) => pagina.peticiones[indice].data;
  pagina.responder = (respuesta) => pagina.peticiones[pagina.peticiones.length - 1].success(JSON.stringify(respuesta));
  return pagina;
}

/** Una caja de la fila de entrada, como la crea el control de teclado. */
function caja(idInput, valor, campo) {
  return {
    id_input: idInput,
    name_cja: idInput,
    darValor: () => valor,
    darParametro: (nombre) => ({ dedonde: 'hojaConteo', campo })[nombre],
  };
}

describe('la fila de entrada de la hoja de conteo', () => {
  /** @comportamiento Buscar desde una caja pide la búsqueda de la hoja con la caja, el campo y lo escrito. */
  test('buscar pide la búsqueda de la hoja', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.AccionBuscarProductos(caja('Codbarras', '8410', 'ac.codBarras'), 13);

    expect(pagina.peticion()).toEqual({
      pulsado: 'buscarProductosHojaConteo', id: 7, id_input: 'Codbarras', valorCampo: '8410',
      campo: 'ac.codBarras', idcaja: 'Codbarras', dedonde: 'hojaConteo',
    });
  });

  /** @comportamiento Con un solo resultado, el producto se añade a la hoja. */
  test('un resultado se añade a la hoja', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.AccionBuscarProductos(caja('idArticulo', '12', 'a.idArticulo'), 13);
    pagina.responder({ Nitems: 1, datos: [{ idArticulo: '12', estadoTabla: 'Activo' }] });

    expect(pagina.peticion()).toMatchObject({ pulsado: 'anadirProductosHojaConteo', id: 7, ids_articulos: '12' });
  });

  /** @comportamiento Un producto de baja no se añade, y se avisa, como en los albaranes. */
  test('un producto de baja no se añade', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.AccionBuscarProductos(caja('idArticulo', '12', 'a.idArticulo'), 13);
    pagina.responder({ Nitems: 1, datos: [{ idArticulo: '12', estadoTabla: 'Baja' }] });

    expect(pagina.peticiones).toHaveLength(1);
    expect(pagina.contexto.alert).toHaveBeenCalled();
  });

  /** @comportamiento Con varios resultados se abre el modal «Listado productos encontrados». */
  test('varios resultados abren el modal', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.AccionBuscarProductos(caja('Descripcion', 'kiwi', 'a.articulo_name'), 13);
    pagina.responder({ Nitems: 2, html: '<table></table>' });

    expect(pagina.contexto.abrirModal).toHaveBeenCalledWith('Listado productos encontrados ', '<table></table>');
    expect(pagina.peticiones).toHaveLength(1);
  });

  /** @comportamiento El producto elegido en el modal cierra el modal y se añade a la hoja. */
  test('el elegido en el modal se añade', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.escribirProductoSeleccionado('Descripcion', 'K1', 'Kiwi', '21.00', '', '1', 12, 'hojaConteo', '', '', '');

    expect(pagina.contexto.cerrarPopUp).toHaveBeenCalled();
    expect(pagina.peticion()).toMatchObject({ pulsado: 'anadirProductosHojaConteo', id: 7, ids_articulos: 12 });
  });
});

describe('añadir en bloque a la hoja de conteo', () => {
  /** @comportamiento Por identificadores manda solo los identificadores, con «solo activos». */
  test('por identificadores', () => {
    const pagina = hojaDePrueba({ valores: { idsHojaConteo: '12, 15' }, marcadas: ['soloActivosHojaConteo'] });

    pagina.contexto.anadirProductosHojaConteo('ids');

    expect(pagina.peticion()).toEqual({ pulsado: 'anadirProductosHojaConteo', id: 7, solo_activos: '1', ids_articulos: '12, 15' });
  });

  /** @comportamiento Por familia manda solo la familia elegida. */
  test('por familia', () => {
    const pagina = hojaDePrueba({ valores: { familiaHojaConteo: '4', idsHojaConteo: '12' } });

    pagina.contexto.anadirProductosHojaConteo('familia');

    expect(pagina.peticion()).toEqual({ pulsado: 'anadirProductosHojaConteo', id: 7, solo_activos: '0', id_familia: '4' });
  });

  /** @comportamiento Intro en la caja del proveedor: con su ID añade sus productos; con el nombre, lo busca. */
  test('por proveedor, con su ID o buscándolo', () => {
    const conId = hojaDePrueba({ valores: { id_proveedor: '9' } });
    const conNombre = hojaDePrueba({ valores: { id_proveedor: '', Proveedor: 'huerta' } });

    conId.contexto.controladorAcciones(caja('id_proveedor', '9'), 'buscarProveedorHojaConteo');
    conNombre.contexto.controladorAcciones(caja('Proveedor', 'huerta'), 'buscarProveedorHojaConteo');

    expect(conId.peticion()).toMatchObject({ pulsado: 'anadirProductosHojaConteo', id: 7, id_proveedor: '9' });
    expect(conNombre.peticion()).toMatchObject({ pulsado: 'HtmlCajaBuscarProveedor', dedonde: 'hojaConteo', busqueda: 'huerta' });
  });

  /** @comportamiento El proveedor elegido en su modal, desde la hoja, añade sus productos y no toca la ficha. */
  test('el proveedor elegido en el modal añade sus productos', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.seleccionProveedor('hojaConteo', '9');

    expect(pagina.contexto.cerrarPopUp).toHaveBeenCalled();
    expect(pagina.peticion()).toMatchObject({ pulsado: 'anadirProductosHojaConteo', id_proveedor: '9' });
  });

  /** @comportamiento Intro en la caja del modal de proveedores, desde la hoja, busca para la hoja. */
  test('buscar en el modal de proveedores sigue siendo para la hoja', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.controladorAcciones(caja('cajaBusquedaproveedor', 'huerta'), 'buscarProveedor');

    expect(pagina.peticion()).toMatchObject({ pulsado: 'HtmlCajaBuscarProveedor', dedonde: 'hojaConteo' });
  });

  /** @comportamiento Si la orden se rechaza, se dice por qué y la hoja no se recarga. */
  test('un rechazo se avisa', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.anadirProductosHojaConteo('ids');
    pagina.responder({ ok: false, motivo: 'Elige una familia' });

    expect(pagina.html['avisoHojaConteo']).toBe('Elige una familia');
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });
});

describe('los ajustes antiguos de la lista de hojas', () => {
  /** @comportamiento Borrar un ajuste pide confirmación; confirmado, manda la orden y recarga. */
  test('borrar con confirmación', () => {
    const confirmado = hojaDePrueba();
    const cancelado = hojaDePrueba({ confirmar: false });

    confirmado.contexto.borrarAjusteAntiguo(31);
    confirmado.responder({ ok: true });
    cancelado.contexto.borrarAjusteAntiguo(31);

    expect(confirmado.peticion()).toEqual({ pulsado: 'borrarAjusteAntiguo', idLinea: 31 });
    expect(confirmado.contexto.location.reload).toHaveBeenCalled();
    expect(cancelado.peticiones).toHaveLength(0);
  });
});
