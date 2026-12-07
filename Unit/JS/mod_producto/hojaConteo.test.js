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
function hojaDePrueba({ valores = {}, marcadas = [], confirmar = true, respuestas = [], cajas = null } = {}) {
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
    // Las cajas «Contado» de la hoja, si el caso las da: cada una con su valor, el que traía la página y su línea
    if (cajas && selector === '.contadoHojaConteo') return { each: (funcion) => cajas.forEach((c) => funcion.call(c)) };
    if (selector && typeof selector === 'object') return { data: () => selector.linea, val: () => selector.value };
    if (typeof selector === 'function') {
      selector();
      return envoltorio('');
    }
    return envoltorio(typeof selector === 'string' && selector.startsWith('#') ? selector.slice(1).split(' ')[0] : '');
  };
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.post = (url, data, success) => { pagina.peticiones.push({ url, data, success }); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    document: {},
    alert: jest.fn(),
    confirm: jest.fn(() => confirmar),
    prompt: jest.fn(() => (respuestas.length ? respuestas.shift() : null)),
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

describe('el motivo de la hoja de conteo', () => {
  /** @comportamiento Al cambiar el motivo, se manda la orden con la hoja y lo escrito. */
  test('guardar el motivo', () => {
    const pagina = hojaDePrueba({ valores: { motivoHojaConteo: 'Merma del lunes' } });

    pagina.contexto.guardarMotivoHojaConteo(7);

    expect(pagina.peticion()).toEqual({ pulsado: 'guardarMotivoHojaConteo', id: 7, motivo: 'Merma del lunes' });
  });
});

describe('imprimir la hoja de conteo', () => {
  /** @comportamiento La hoja se imprime con los dos modelos de la hoja rápida: «Para contar», ciega, y «Con el stock». */
  test('imprime la hoja rápida con la hoja y su modelo', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.imprimirHojaConteo('ciega', '12,15', 'Hoja de conteo nº 7', 7);
    pagina.contexto.imprimirHojaConteo('normal', '12,15', 'Hoja de conteo nº 7', 7);

    expect(pagina.peticiones[0].url).toBe('../mod_informes/tareas.php');
    expect(pagina.peticiones[0].data).toEqual({
      pulsado: 'imprimirHojaRapidaConteoPDF', ids_articulos: '12,15', solo_activos: '0', titulo: 'Hoja de conteo nº 7', id_hoja: 7, mostrar_stock: '0',
    });
    expect(pagina.peticiones[1].data).toMatchObject({ mostrar_stock: '1' });
  });
});

describe('el conteo se inicia desde la hoja con «Iniciar conteo» (TQB/CC-2026-053, antes TQB/CC-2026-049)', () => {
  /** @comportamiento La función del antiguo «Empezar conteo» no vuelve: iniciar es la suya propia, e imprimir sigue. */
  test('no queda empezarHojaConteo', () => {
    const pagina = hojaDePrueba();

    expect(pagina.contexto.empezarHojaConteo).toBeUndefined();
    expect(typeof pagina.contexto.iniciarConteoHojaConteo).toBe('function');
    expect(typeof pagina.contexto.imprimirHojaConteo).toBe('function');
  });

  /** @comportamiento Iniciar avisa de imprimir o usar tarjetas; confirmado, inicia desde la hoja y la abre para contar. */
  test('confirmado, inicia y abre la hoja para contar', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.iniciarConteoHojaConteo(7);

    expect(pagina.contexto.confirm).toHaveBeenCalledWith(expect.stringContaining('Imprime la hoja o usa tarjetas'));
    expect(pagina.peticion()).toEqual({ pulsado: 'empezarHojaConteo', id: 7, desde: 'hoja' });
    pagina.responder({ ok: true });
    expect(pagina.contexto.window.location.href).toBe('hojaConteo.php?id=7&accion=editar');
    expect(pagina.contexto.window.open).not.toHaveBeenCalled();
  });

  /** @comportamiento Cancelado, no manda nada. */
  test('cancelado, no hace nada', () => {
    const pagina = hojaDePrueba({ confirmar: false });

    pagina.contexto.iniciarConteoHojaConteo(7);

    expect(pagina.peticiones).toHaveLength(0);
  });
});

describe('imprimir una hoja en conteo desde la hoja (TQB/CC-2026-053)', () => {
  /** @comportamiento Primero pide volver a tomar el inicio y luego imprime; si se tomó, recarga al recibir el PDF. */
  test('con nueva toma, imprime y recarga', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.imprimirHojaConteo('ciega', '12,15', 'Hoja de conteo nº 7', 7, false, true);

    expect(pagina.contexto.confirm).not.toHaveBeenCalled();
    expect(pagina.peticion()).toEqual({ pulsado: 'reimprimirHojaConteo', id: 7 });
    pagina.responder({ ok: true, tomado: true });
    expect(pagina.peticiones[1].data).toMatchObject({ pulsado: 'imprimirHojaRapidaConteoPDF', id_hoja: 7, mostrar_stock: '0' });
    pagina.peticiones[1].success({ url: 'hoja.pdf' });
    expect(pagina.contexto.window.open).toHaveBeenCalledWith('hoja.pdf', '_blank');
    expect(pagina.contexto.location.reload).toHaveBeenCalled();
  });

  /** @comportamiento Sin nueva toma (algo contado), imprime sin recargar: lo tecleado sin guardar no se pierde. */
  test('sin nueva toma, imprime sin recargar', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.imprimirHojaConteo('normal', '12,15', 'Hoja de conteo nº 7', 7, false, true);
    pagina.responder({ ok: true, tomado: false });
    pagina.peticiones[1].success({ url: 'hoja.pdf' });

    expect(pagina.contexto.window.open).toHaveBeenCalledWith('hoja.pdf', '_blank');
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });
});

describe('imprimir una hoja en creación empieza el conteo (TQB/CC-2026-042)', () => {
  /** @comportamiento Con la hoja en creación, imprimir avisa; confirmado, empieza el conteo, imprime y recarga al recibir el PDF. */
  test('confirmado, empieza el conteo e imprime', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.imprimirHojaConteo('ciega', '12,15', 'Hoja de conteo nº 7', 7, true);

    expect(pagina.contexto.confirm).toHaveBeenCalledWith(expect.stringContaining('Solo imprime si vas a contar ahora'));
    expect(pagina.peticion()).toEqual({ pulsado: 'empezarHojaConteo', id: 7 });
    expect(pagina.peticiones).toHaveLength(1);
    pagina.responder({ ok: true });
    expect(pagina.peticiones[1].data).toMatchObject({ pulsado: 'imprimirHojaRapidaConteoPDF', id_hoja: 7, mostrar_stock: '0' });
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
    pagina.peticiones[1].success({ url: 'hoja.pdf' });
    expect(pagina.contexto.window.open).toHaveBeenCalledWith('hoja.pdf', '_blank');
    expect(pagina.contexto.location.reload).toHaveBeenCalled();
  });

  /** @comportamiento Con la hoja en creación, cancelar el aviso no empieza el conteo ni imprime. */
  test('cancelado, no hace nada', () => {
    const pagina = hojaDePrueba({ confirmar: false });

    pagina.contexto.imprimirHojaConteo('normal', '12,15', 'Hoja de conteo nº 7', 7, true);

    expect(pagina.peticiones).toHaveLength(0);
  });

  /** @comportamiento Si el programa no deja empezar el conteo (sin el permiso Contar), dice por qué y no imprime. */
  test('sin empezar el conteo, no imprime', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.imprimirHojaConteo('ciega', '12,15', 'Hoja de conteo nº 7', 7, true);
    expect(pagina.peticion()).toEqual({ pulsado: 'empezarHojaConteo', id: 7 });
    pagina.responder({ ok: false, motivo: 'No tiene permiso para esta acción de la hoja de conteo.' });

    expect(pagina.peticiones).toHaveLength(1);
    expect(pagina.contexto.window.open).not.toHaveBeenCalled();
  });

  /** @comportamiento Con la hoja en otro estado, imprime sin aviso, sin empezar el conteo y sin recargar. */
  test('en otro estado, imprime sin aviso', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.imprimirHojaConteo('ciega', '12,15', 'Hoja de conteo nº 7', 7, false);

    expect(pagina.contexto.confirm).not.toHaveBeenCalled();
    expect(pagina.peticion()).toMatchObject({ pulsado: 'imprimirHojaRapidaConteoPDF', id_hoja: 7 });
    pagina.peticiones[0].success({ url: 'hoja.pdf' });
    expect(pagina.contexto.window.open).toHaveBeenCalledWith('hoja.pdf', '_blank');
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });
});

describe('anular una hoja de conteo', () => {
  /** @comportamiento Anular pide confirmación; confirmado, manda la orden con la hoja y recarga; cancelado, no manda nada. */
  test('anular con confirmación', () => {
    const confirmado = hojaDePrueba();
    const cancelado = hojaDePrueba({ confirmar: false });

    confirmado.contexto.anularHojaConteo(12);
    confirmado.responder({ ok: true });
    cancelado.contexto.anularHojaConteo(12);

    expect(confirmado.peticion()).toEqual({ pulsado: 'anularHojaConteo', id: 12 });
    expect(confirmado.contexto.location.reload).toHaveBeenCalled();
    expect(cancelado.peticiones).toHaveLength(0);
  });

  /**
   * @comportamiento Deshacer la anulación pide la razón; con ella, manda la orden con la hoja y la razón y recarga;
   *   sin ella o cancelada, no manda nada (`TQB/CC-2026-044`).
   */
  test('deshacer la anulación pide la razón', () => {
    const conRazon = hojaDePrueba({ respuestas: ['  Se anuló por error  '] });
    const vacia = hojaDePrueba({ respuestas: ['   '] });
    const cancelada = hojaDePrueba({ respuestas: [null] });

    conRazon.contexto.deshacerAnulacionHojaConteo(12);
    conRazon.responder({ ok: true });
    vacia.contexto.deshacerAnulacionHojaConteo(12);
    cancelada.contexto.deshacerAnulacionHojaConteo(12);

    expect(conRazon.contexto.prompt).toHaveBeenCalledWith(expect.stringContaining('razón'));
    expect(conRazon.peticion()).toEqual({ pulsado: 'deshacerAnulacionHojaConteo', id: 12, razon: 'Se anuló por error' });
    expect(conRazon.contexto.location.reload).toHaveBeenCalled();
    expect(vacia.peticiones).toHaveLength(0);
    expect(vacia.contexto.alert).toHaveBeenCalled();
    expect(cancelada.peticiones).toHaveLength(0);
  });

  /** @comportamiento Si se rechaza, se dice por qué en el aviso de la hoja y no se recarga. */
  test('un rechazo al anular se avisa', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.anularHojaConteo(12);
    pagina.responder({ ok: false, motivo: 'Solo se anula una hoja en creación, en conteo o contada.' });

    expect(pagina.html['avisoHojaConteo']).toBe('Solo se anula una hoja en creación, en conteo o contada.');
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });
});

describe('aplicar al stock una hoja contada', () => {
  /** @comportamiento Aplicar un producto pide confirmación y manda la línea con el motivo elegido; cancelado, nada. */
  test('aplicar un producto, con su motivo', () => {
    const confirmado = hojaDePrueba({ valores: { origenAplicado: 'Investigación' } });
    const cancelado = hojaDePrueba({ valores: { origenAplicado: 'Directo' }, confirmar: false });

    confirmado.contexto.aplicarConteoHoja(31);
    confirmado.responder({ ok: true });
    cancelado.contexto.aplicarConteoHoja(31);

    expect(confirmado.peticion()).toEqual({ pulsado: 'aplicarConteoHoja', idLinea: 31, origen: 'Investigación' });
    expect(confirmado.contexto.location.reload).toHaveBeenCalled();
    expect(cancelado.peticiones).toHaveLength(0);
  });

  /** @comportamiento Aplicar la hoja manda la hoja con el motivo y, al acabar, dice cuántos aplicó y cuántos saltó. */
  test('aplicar la hoja dice cuántos aplica y cuántos salta', () => {
    const pagina = hojaDePrueba({ valores: { origenAplicado: 'Validación' } });

    pagina.contexto.aplicarHojaConteo(12);
    pagina.responder({ ok: true, aplicados: 3, saltados: 1 });

    expect(pagina.peticion()).toEqual({ pulsado: 'aplicarHojaConteo', id: 12, origen: 'Validación' });
    expect(pagina.contexto.alert).toHaveBeenCalledWith('Aplicados: 3. Saltados: 1.');
    expect(pagina.contexto.location.reload).toHaveBeenCalled();
  });

  /** @comportamiento Los saltados salen con su motivo: cada motivo, con los productos a los que les pasa. */
  test('aplicar la hoja dice por qué salta cada producto', () => {
    const pagina = hojaDePrueba({ valores: { origenAplicado: 'Directo' } });

    pagina.contexto.aplicarHojaConteo(12);
    pagina.responder({
      ok: true, aplicados: 1, saltados: 3,
      saltadosPorMotivo: {
        'El producto no tiene diferencia que aplicar.': ['Pera', 'Uva'],
        'El producto tiene un aplicado abierto: hay que resolverlo antes de aplicar otro.': ['Higo'],
      },
    });

    expect(pagina.contexto.alert).toHaveBeenCalledWith('Aplicados: 1. Saltados: 3.'
      + '\n\nEl producto no tiene diferencia que aplicar.\n  Pera, Uva'
      + '\n\nEl producto tiene un aplicado abierto: hay que resolverlo antes de aplicar otro.\n  Higo');
  });

  /** @comportamiento Si se rechaza, se dice por qué en el aviso de la hoja y no se recarga. */
  test('un rechazo al aplicar se avisa', () => {
    const pagina = hojaDePrueba({ valores: { origenAplicado: 'Directo' } });

    pagina.contexto.aplicarConteoHoja(31);
    pagina.responder({ ok: false, motivo: 'El producto tiene un aplicado abierto: hay que resolverlo antes de aplicar otro.' });

    expect(pagina.html['avisoHojaConteo']).toBe('El producto tiene un aplicado abierto: hay que resolverlo antes de aplicar otro.');
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });
});

/**
 * El mayor de prueba: un jQuery que apunta qué se pide a cada selector, la casilla «Ver conteos» marcada o no,
 * y la dirección de la página.
 */
function mayorDePrueba({ marcada = true } = {}) {
  const mayor = { llamadas: [], destino: '' };
  const $ = (selector) => new Proxy({}, {
    get: (_, metodo) => (...argumentos) => {
      mayor.llamadas.push({ selector, metodo, argumentos });
      return metodo === 'is' ? marcada : undefined;
    },
  });
  const cajas = {
    id_producto: { value: '12' }, fecha_inicial: { value: '2026-10-01' }, fecha_final: { value: '2026-10-31' }, verConteos: { checked: marcada },
  };
  mayor.contexto = cargarScriptGlobal(FUNCIONES, {
    $, jQuery: $, alert: jest.fn(), confirm: jest.fn(() => true), console: { log() {} },
    document: { getElementById: (id) => cajas[id] },
    window: { location: 'http://tienda/modulos/mod_producto/DetalleMayor.php?idArticulo=12&fecha_inicial=2026-10-01&fecha_final=2026-10-31' },
    location: { replace: (destino) => { mayor.destino = destino; } },
    id: 12, fechaInicio: '2026-10-01', fechaFin: '2026-10-31',
  });
  vm.runInContext(fs.readFileSync(ACCIONES, 'utf8'), mayor.contexto, { filename: ACCIONES });
  return mayor;
}

describe('la casilla «Ver conteos» del mayor', () => {
  /** @comportamiento Marcada, enseña las líneas de conteo; desmarcada, las oculta, sin volver a buscar. */
  test('oculta y enseña las líneas de conteo', () => {
    const marcada = mayorDePrueba();
    const desmarcada = mayorDePrueba({ marcada: false });

    marcada.contexto.verConteosMayor();
    desmarcada.contexto.verConteosMayor();

    expect(marcada.llamadas).toContainEqual({ selector: '.filaConteo', metodo: 'show', argumentos: [] });
    expect(desmarcada.llamadas).toContainEqual({ selector: '.filaConteo', metodo: 'hide', argumentos: [] });
    expect(marcada.destino).toBe('');
  });

  /** @comportamiento Al buscar, la dirección lleva `verConteos=0` solo con la casilla desmarcada. */
  test('buscar conserva lo elegido en la casilla', () => {
    const marcada = mayorDePrueba();
    const desmarcada = mayorDePrueba({ marcada: false });

    marcada.contexto.rehacerMayor();
    desmarcada.contexto.rehacerMayor();

    expect(marcada.destino).not.toContain('verConteos');
    expect(desmarcada.destino).toContain('&verConteos=0');
    expect(desmarcada.destino).toContain('idArticulo=12&fecha_inicial=2026-10-01&fecha_final=2026-10-31');
  });
});

/**
 * La lista de hojas de prueba: `marcadas` son los valores de las casillas marcadas, como los da `leerChecked`
 * de `controllers/global.js`; la página apunta adónde se va y las peticiones que se mandan.
 */
function listaDePrueba({ marcadas = [], confirmar = true, valores = {} } = {}) {
  const lista = { peticiones: [], destino: '', ventana: null };
  // `valores` da lo que devuelve `.val()` de cada selector, como las cajas de la ventana del reconteo
  const $ = (selector) => new Proxy({}, { get: (_, metodo) => () => (metodo === 'val' ? valores[selector] : undefined) });
  $.ajax = (opciones) => { lista.peticiones.push(opciones); };
  lista.contexto = cargarScriptGlobal(FUNCIONES, {
    $, jQuery: $, alert: jest.fn(), confirm: jest.fn(() => confirmar), console: { log() {} },
    leerChecked: (clase) => (clase === 'check_hoja' ? marcadas.map((value) => ({ value })) : []),
    abrirModal: (titulo, contenido) => { lista.ventana = { titulo, contenido }; },
    cerrarPopUp: jest.fn(),
    reconteoHojaConteo: { dias: 7, productos: 30 },
    location: { reload: jest.fn() },
    window: { location: { set href(destino) { lista.destino = destino; }, get href() { return lista.destino; } } },
  });
  lista.responder = (respuesta, indice = lista.peticiones.length - 1) => lista.peticiones[indice].success(JSON.stringify(respuesta));
  return lista;
}

describe('las opciones generales de la lista de hojas', () => {
  /** @comportamiento Ver y Modificar abren la hoja marcada para ver o para editar; sin una sola marcada, lo dicen. */
  test('ver o modificar la marcada', () => {
    const ver = listaDePrueba({ marcadas: ['7'] });
    const editar = listaDePrueba({ marcadas: ['7'] });
    const ninguna = listaDePrueba();
    const dos = listaDePrueba({ marcadas: ['7', '8'] });

    ver.contexto.verHojaConteoMarcada('ver');
    editar.contexto.verHojaConteoMarcada('editar');
    ninguna.contexto.verHojaConteoMarcada('ver');
    dos.contexto.verHojaConteoMarcada('editar');

    expect(ver.destino).toBe('./hojaConteo.php?id=7&accion=ver');
    expect(editar.destino).toBe('./hojaConteo.php?id=7&accion=editar');
    expect(ninguna.destino).toBe('');
    expect(ninguna.contexto.alert).toHaveBeenCalled();
    expect(dos.destino).toBe('');
  });

  /** @comportamiento Anular las marcadas pide una confirmación y manda la orden de cada una; al acabar, recarga. */
  test('anular las marcadas', () => {
    const lista = listaDePrueba({ marcadas: ['7', '8'] });
    const cancelada = listaDePrueba({ marcadas: ['7'], confirmar: false });
    const ninguna = listaDePrueba();

    lista.contexto.anularHojasConteoMarcadas();
    lista.responder({ ok: true }, 0);
    lista.responder({ ok: true }, 1);
    cancelada.contexto.anularHojasConteoMarcadas();
    ninguna.contexto.anularHojasConteoMarcadas();

    expect(lista.contexto.confirm).toHaveBeenCalledTimes(1);
    expect(lista.peticiones.map((p) => p.data)).toEqual([{ pulsado: 'anularHojaConteo', id: '7' }, { pulsado: 'anularHojaConteo', id: '8' }]);
    expect(lista.contexto.location.reload).toHaveBeenCalled();
    expect(cancelada.peticiones).toHaveLength(0);
    expect(ninguna.peticiones).toHaveLength(0);
    expect(ninguna.contexto.alert).toHaveBeenCalled();
  });

  /**
   * @comportamiento «Reconteo» abre una ventana: sin hojas marcadas, con los días y productos de la configuración;
   *   con hojas marcadas, para elegir entre sus diferencias y las hojas enteras (`TQB/CC-2026-043`).
   */
  test('la ventana del reconteo según lo marcado', () => {
    const sinMarcar = listaDePrueba();
    const marcadas = listaDePrueba({ marcadas: ['7', '8'] });

    sinMarcar.contexto.reconteoHojasConteo();
    marcadas.contexto.reconteoHojasConteo();

    expect(sinMarcar.ventana.titulo).toBe('Reconteo');
    expect(sinMarcar.ventana.contenido).toMatch(/id="diasReconteo"[^>]*min="1" max="90" value="7"/);
    expect(sinMarcar.ventana.contenido).toMatch(/id="productosReconteo"[^>]*min="1" max="200" value="30"/);
    expect(sinMarcar.ventana.contenido).toContain("enviarReconteoHojasConteo('')");
    expect(marcadas.ventana.contenido).toContain('Solo las diferencias de las hojas marcadas');
    expect(marcadas.ventana.contenido).toContain('Las hojas enteras');
    expect(marcadas.ventana.contenido).toContain("enviarReconteoHojasConteo('7,8')");
    expect(sinMarcar.peticiones).toHaveLength(0);
    expect(marcadas.peticiones).toHaveLength(0);
  });

  /** @comportamiento Aceptar la ventana manda el reconteo y abre la hoja creada para editar (`TQB/CC-2026-043`). */
  test('aceptar el reconteo', () => {
    const sinMarcar = listaDePrueba({ valores: { '#diasReconteo': '14', '#productosReconteo': '20' } });
    const marcadas = listaDePrueba({ valores: { 'input[name="modoReconteo"]:checked': 'completo' } });

    sinMarcar.contexto.enviarReconteoHojasConteo('');
    sinMarcar.responder({ ok: true, id: 44 });
    marcadas.contexto.enviarReconteoHojasConteo('7,8');

    expect(sinMarcar.peticiones[0].data).toEqual({ pulsado: 'reconteoHojaConteo', hojas: '', modo: 'diferencias', dias: '14', productos: '20' });
    expect(sinMarcar.destino).toBe('hojaConteo.php?id=44&accion=editar');
    expect(marcadas.peticiones[0].data).toEqual({ pulsado: 'reconteoHojaConteo', hojas: '7,8', modo: 'completo' });
  });

  /** @comportamiento Una hoja nueva se abre para editar. */
  test('la hoja nueva se abre para editar', () => {
    const lista = listaDePrueba();

    lista.contexto.nuevaHojaConteo();
    lista.responder({ ok: true, id: 9 });

    expect(lista.destino).toBe('hojaConteo.php?id=9&accion=editar');
  });
});

describe('los ajustes antiguos de la lista de hojas', () => {
  /** @comportamiento Anular abre una ventana con las unidades que quedan, en positivo, y el botón desactivado; no manda nada ni usa cuadros del navegador. */
  test('anular abre la ventana con las unidades en positivo', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.anularAplicado(31, -5);

    expect(pagina.contexto.prompt).not.toHaveBeenCalled();
    expect(pagina.peticiones).toHaveLength(0);
    const [titulo, contenido] = pagina.contexto.abrirModal.mock.calls[0];
    expect(titulo).toMatch(/Anular/);
    expect(contenido).toContain('id="unidadesAnular"');
    expect(contenido).toContain('value="5"');
    expect(contenido).toContain('id="textoAnular"');
    expect(contenido).toMatch(/id="botonAnularAplicado"[^>]*disabled/);
  });

  /** @comportamiento Confirmar manda las unidades con el signo del aplicado: negativas para uno negativo y positivas para uno positivo. */
  test('confirmar manda las unidades con el signo del aplicado', () => {
    const negativo = hojaDePrueba({ valores: { unidadesAnular: '2', textoAnular: 'Faltaba el albarán' } });
    const positivo = hojaDePrueba({ valores: { unidadesAnular: '1,5', textoAnular: 'Sobraba' } });

    negativo.contexto.confirmarAnularAplicado(31, -5);
    negativo.responder({ ok: true });
    positivo.contexto.confirmarAnularAplicado(32, 4);

    expect(negativo.peticion()).toEqual({ pulsado: 'anularAplicado', idLinea: 31, unidades: '-2', texto: 'Faltaba el albarán' });
    expect(negativo.contexto.location.reload).toHaveBeenCalled();
    expect(positivo.peticion()).toEqual({ pulsado: 'anularAplicado', idLinea: 32, unidades: '1.5', texto: 'Sobraba' });
  });

  /** @comportamiento Sin texto, con unidades que no son un número mayor que 0 o con más de las que quedan, no manda nada y avisa. */
  test('confirmar sin texto o con unidades no válidas no manda nada', () => {
    const casos = [
      { unidadesAnular: '2', textoAnular: '   ' },
      { unidadesAnular: '0', textoAnular: 'Texto' },
      { unidadesAnular: 'dos', textoAnular: 'Texto' },
      { unidadesAnular: '6', textoAnular: 'Texto' },
    ];

    for (const valores of casos) {
      const pagina = hojaDePrueba({ valores });
      pagina.contexto.confirmarAnularAplicado(31, -5);

      expect(pagina.peticiones).toHaveLength(0);
      expect(pagina.contexto.alert).toHaveBeenCalled();
    }
  });
});

describe('la hora de fin de la hoja', () => {
  /** @comportamiento «Ahora» calcula la hora del servidor más lo transcurrido, al minuto, también al cambiar de día (`TQB/CC-2026-040`). */
  test('la hora de ahora es la del servidor más lo transcurrido, al minuto', () => {
    const pagina = hojaDePrueba();

    expect(pagina.contexto.horaDeAhoraHojaConteo('2026-12-06 10:15:20', 30000)).toBe('2026-12-06T10:15');
    expect(pagina.contexto.horaDeAhoraHojaConteo('2026-12-06 23:59:30', 45000)).toBe('2026-12-07T00:00');
  });

  /** @comportamiento «Ahora» escribe esa hora en la caja de la hora de fin (`TQB/CC-2026-040`). */
  test('ahora escribe la hora en la caja de fin', () => {
    const valores = {};
    const pagina = hojaDePrueba({ valores });
    pagina.contexto.horaServidorHojaConteo = '2026-12-06 10:15:20';
    pagina.contexto.cargadaHojaConteo = Date.now();

    pagina.contexto.ponerAhoraHojaConteo();

    expect(valores.fechaFinalHojaConteo).toBe('2026-12-06T10:15');
  });
});
