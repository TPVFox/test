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
const VISTA_AVISOS = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_producto/template/view_avisosHojaConteo.php');

/** Los avisos, preguntas y ventanas de la vista, por su id: lo que la página guarda en cada `<template>`. */
function plantillasDeLaVista() {
  const vista = fs.existsSync(VISTA_AVISOS) ? fs.readFileSync(VISTA_AVISOS, 'utf8') : '';
  const plantillas = {};
  for (const [, id, contenido] of vista.matchAll(/<template id="(\w+)">([\s\S]*?)<\/template>/g)) {
    plantillas[id] = contenido;
  }
  return plantillas;
}

const PLANTILLAS = plantillasDeLaVista();

/** El código de la hoja de conteo en `funciones.js`: desde su primera función hasta el final del fichero. */
function codigoDeLaHoja() {
  const codigo = fs.readFileSync(FUNCIONES, 'utf8');
  return codigo.slice(codigo.indexOf('function peticionHojaConteo('));
}

/** Una hoja de prueba: `valores` da el valor de cada caja por su id, y `marcadas`, las casillas marcadas. */
function hojaDePrueba({ valores = {}, marcadas = [], confirmar = true, respuestas = [], cajas = null } = {}) {
  const pagina = { peticiones: [], html: {} };
  const envoltorio = (id) => new Proxy({}, {
    get: (_, metodo) => {
      if (metodo === 'val') return (valor) => (valor === undefined ? valores[id] ?? '' : (valores[id] = valor));
      if (metodo === 'is') return () => marcadas.includes(id);
      // Leer el HTML de una plantilla de la vista da su contenido; escribir, lo apunta
      if (metodo === 'html' || metodo === 'text') return (contenido) => { if (contenido !== undefined) { pagina.html[id] = contenido; return undefined; } return PLANTILLAS[id]; };
      return () => envoltorio(id);
    },
  });
  const $ = (selector) => {
    // Un selector con otro dentro (lo de la ventana, `.modal-body .x`) se apunta entero
    if (typeof selector === 'string' && selector.includes(' ')) return envoltorio(selector);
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
  pagina.valores = valores;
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

  /** @comportamiento Un producto de baja no se añade, y se avisa en la hoja, como en los albaranes. */
  test('un producto de baja no se añade', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.AccionBuscarProductos(caja('idArticulo', '12', 'a.idArticulo'), 13);
    pagina.responder({ Nitems: 1, datos: [{ idArticulo: '12', estadoTabla: 'Baja' }] });

    expect(pagina.peticiones).toHaveLength(1);
    expect(pagina.html.avisoHojaConteo).toContain('está de baja');
    expect(pagina.contexto.alert).not.toHaveBeenCalled();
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

  /** @comportamiento Si la orden se rechaza, la hoja enseña el aviso que compuso el servidor y no se recarga. */
  test('un rechazo se avisa', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.anadirProductosHojaConteo('ids');
    pagina.responder({ ok: false, motivo: 'Elige una familia', error: '<div class="alert alert-warning">Elige una familia</div>' });

    expect(pagina.html['avisoHojaConteo']).toBe('<div class="alert alert-warning">Elige una familia</div>');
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

  /** @comportamiento Iniciar pregunta en una ventana, que avisa de imprimir o usar tarjetas; aceptada, inicia desde la hoja y la abre para contar. */
  test('confirmado, inicia y abre la hoja para contar', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.iniciarConteoHojaConteo(7);
    expect(pagina.contexto.abrirModal).toHaveBeenCalledWith('Iniciar el conteo', expect.stringContaining('Imprime la hoja o usa tarjetas'));
    expect(pagina.peticiones).toHaveLength(0);
    pagina.contexto.iniciarConteoHojaConteoConfirmado();

    expect(pagina.contexto.confirm).not.toHaveBeenCalled();
    expect(pagina.contexto.cerrarPopUp).toHaveBeenCalled();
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
  /** @comportamiento Con la hoja en creación, imprimir pregunta en una ventana; aceptada, empieza el conteo, imprime y recarga al recibir el PDF. */
  test('confirmado, empieza el conteo e imprime', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.imprimirHojaConteo('ciega', '12,15', 'Hoja de conteo nº 7', 7, true);
    expect(pagina.contexto.abrirModal).toHaveBeenCalledWith('Imprimir la hoja', expect.stringContaining('Solo imprime si vas a contar ahora'));
    expect(pagina.peticiones).toHaveLength(0);
    pagina.contexto.imprimirHojaConteoConfirmado();

    expect(pagina.contexto.confirm).not.toHaveBeenCalled();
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
    pagina.contexto.imprimirHojaConteoConfirmado();
    expect(pagina.peticion()).toEqual({ pulsado: 'empezarHojaConteo', id: 7 });
    pagina.responder({ ok: false, motivo: 'No tiene permiso para esta acción de la hoja de conteo.', error: '<div>No tiene permiso</div>' });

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
  /** @comportamiento Anular pregunta en una ventana; aceptada, manda la orden con la hoja y recarga; solo abierta, no manda nada. */
  test('anular con confirmación', () => {
    const confirmado = hojaDePrueba();
    const cancelado = hojaDePrueba();

    confirmado.contexto.anularHojaConteo(12);
    confirmado.contexto.anularHojaConteoConfirmada();
    confirmado.responder({ ok: true });
    cancelado.contexto.anularHojaConteo(12);

    expect(cancelado.contexto.abrirModal).toHaveBeenCalledWith('Anular la hoja', expect.stringContaining('¿Anular esta hoja de conteo?'));
    expect(confirmado.peticion()).toEqual({ pulsado: 'anularHojaConteo', id: 12 });
    expect(confirmado.contexto.location.reload).toHaveBeenCalled();
    expect(cancelado.peticiones).toHaveLength(0);
    expect(confirmado.contexto.confirm).not.toHaveBeenCalled();
  });

  /**
   * @comportamiento Deshacer la anulación pide la razón en una ventana; con ella, manda la orden con la hoja y la razón y
   *   recarga; sin ella, lo dice en la ventana y no manda nada; solo abierta, no manda nada (`TQB/CC-2026-044`).
   */
  test('deshacer la anulación pide la razón', () => {
    const conRazon = hojaDePrueba({ valores: { razonDeshacer: '  Se anuló por error  ' } });
    const vacia = hojaDePrueba({ valores: { razonDeshacer: '   ' } });
    const cancelada = hojaDePrueba();

    conRazon.contexto.deshacerAnulacionHojaConteo(12);
    conRazon.contexto.deshacerAnulacionHojaConteoConfirmada();
    conRazon.responder({ ok: true });
    vacia.contexto.deshacerAnulacionHojaConteo(12);
    vacia.contexto.deshacerAnulacionHojaConteoConfirmada();
    cancelada.contexto.deshacerAnulacionHojaConteo(12);

    expect(cancelada.contexto.abrirModal).toHaveBeenCalledWith('Deshacer la anulación', expect.stringContaining('razón'));
    expect(conRazon.contexto.prompt).not.toHaveBeenCalled();
    expect(conRazon.peticion()).toEqual({ pulsado: 'deshacerAnulacionHojaConteo', id: 12, razon: 'Se anuló por error' });
    expect(conRazon.contexto.location.reload).toHaveBeenCalled();
    expect(vacia.peticiones).toHaveLength(0);
    expect(vacia.html.avisoVentanaHojaConteo).toContain('Escribe la razón');
    expect(vacia.contexto.alert).not.toHaveBeenCalled();
    expect(cancelada.peticiones).toHaveLength(0);
  });

  /** @comportamiento Si se rechaza, la hoja enseña el aviso que compuso el servidor y no se recarga. */
  test('un rechazo al anular se avisa', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.anularHojaConteo(12);
    pagina.contexto.anularHojaConteoConfirmada();
    pagina.responder({ ok: false, motivo: 'Solo se anula una hoja en creación, en conteo o contada.', error: '<div class="alert">Solo se anula</div>' });

    expect(pagina.html['avisoHojaConteo']).toBe('<div class="alert">Solo se anula</div>');
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });
});

describe('aplicar al stock una hoja contada', () => {
  /** @comportamiento Aplicar un producto pregunta en una ventana, con el motivo elegido; aceptada, manda la línea con su motivo; solo abierta, nada. */
  test('aplicar un producto, con su motivo', () => {
    const confirmado = hojaDePrueba({ valores: { origenAplicado: 'Investigación' } });
    const cancelado = hojaDePrueba({ valores: { origenAplicado: 'Directo' } });

    confirmado.contexto.aplicarConteoHoja(31);
    confirmado.contexto.aplicarConteoHojaConfirmado();
    confirmado.responder({ ok: true });
    cancelado.contexto.aplicarConteoHoja(31);

    expect(cancelado.contexto.abrirModal).toHaveBeenCalledWith('Aplicar al stock', expect.stringContaining('la diferencia de este producto'));
    expect(cancelado.html['.modal-body .origenPregunta']).toBe('Directo');
    expect(confirmado.peticion()).toEqual({ pulsado: 'aplicarConteoHoja', idLinea: 31, origen: 'Investigación' });
    expect(confirmado.contexto.location.reload).toHaveBeenCalled();
    expect(cancelado.peticiones).toHaveLength(0);
  });

  /** @comportamiento Aplicar la hoja pregunta en una ventana y manda la hoja con el motivo; al acabar, enseña en la ventana el aviso del servidor, sin recargar hasta «Ver la hoja». */
  test('aplicar la hoja dice cuántos aplica y cuántos salta', () => {
    const pagina = hojaDePrueba({ valores: { origenAplicado: 'Validación' } });

    pagina.contexto.aplicarHojaConteo(12);
    expect(pagina.contexto.abrirModal).toHaveBeenCalledWith('Aplicar al stock', expect.stringContaining('cada producto de la hoja'));
    expect(pagina.html['.modal-body .origenPregunta']).toBe('Validación');
    pagina.contexto.aplicarHojaConteoConfirmado();
    pagina.responder({ ok: true, aplicados: 3, saltados: 1, aviso: '<div class="alert alert-info">Aplicados: 3. Saltados: 1.</div>' });

    expect(pagina.peticion()).toEqual({ pulsado: 'aplicarHojaConteo', id: 12, origen: 'Validación' });
    expect(pagina.contexto.abrirModal).toHaveBeenLastCalledWith('Aplicar la hoja', expect.stringContaining('Ver la hoja'));
    expect(pagina.html['.modal-body .avisoResultado']).toBe('<div class="alert alert-info">Aplicados: 3. Saltados: 1.</div>');
    expect(pagina.contexto.alert).not.toHaveBeenCalled();
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });

  /** @comportamiento Los saltados, con su motivo, van en el aviso del servidor: la hoja lo enseña tal cual. */
  test('aplicar la hoja dice por qué salta cada producto', () => {
    const pagina = hojaDePrueba({ valores: { origenAplicado: 'Directo' } });
    const aviso = '<div class="alert alert-info">Aplicados: 1. Saltados: 3.<br>El producto no tiene diferencia que aplicar.: Pera, Uva</div>';

    pagina.contexto.aplicarHojaConteo(12);
    pagina.contexto.aplicarHojaConteoConfirmado();
    pagina.responder({ ok: true, aplicados: 1, saltados: 3, aviso });

    expect(pagina.html['.modal-body .avisoResultado']).toBe(aviso);
  });

  /** @comportamiento Si se rechaza, la hoja enseña el aviso que compuso el servidor y no se recarga. */
  test('un rechazo al aplicar se avisa', () => {
    const pagina = hojaDePrueba({ valores: { origenAplicado: 'Directo' } });

    pagina.contexto.aplicarConteoHoja(31);
    pagina.contexto.aplicarConteoHojaConfirmado();
    pagina.responder({ ok: false, motivo: 'El producto tiene un aplicado abierto.', error: '<div class="alert">El producto tiene un aplicado abierto.</div>' });

    expect(pagina.html['avisoHojaConteo']).toBe('<div class="alert">El producto tiene un aplicado abierto.</div>');
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });
});

describe('dar por terminada la hoja de conteo', () => {
  /** @comportamiento «Dar por terminada» pregunta en una ventana; aceptada, guarda y, si va bien, termina y recarga. */
  test('pregunta, guarda y termina', () => {
    const pagina = hojaDePrueba({ valores: { fechaFinalHojaConteo: '2026-12-07T10:30' } });

    pagina.contexto.darPorTerminadaHojaConteo(7);
    expect(pagina.contexto.abrirModal).toHaveBeenCalledWith('Dar por terminada', expect.stringContaining('¿Terminar el conteo de la hoja?'));
    expect(pagina.peticiones).toHaveLength(0);
    pagina.contexto.darPorTerminadaHojaConteoConfirmada();
    pagina.responder({ ok: true });
    pagina.responder({ ok: true });

    expect(pagina.peticiones.map((p) => p.data.pulsado)).toEqual(['guardarHojaConteo', 'terminarHojaConteo']);
    expect(pagina.peticion(0)).toMatchObject({ id: 7, fechaFinal: '2026-12-07 10:30' });
    expect(pagina.contexto.location.reload).toHaveBeenCalled();
  });

  /**
   * @comportamiento Si guardar no guardó productos porque otra persona los cuenta, la hoja lo dice en una ventana con el
   *   aviso del servidor y no se da por terminada.
   */
  test('con productos reservados, lo dice y no termina', () => {
    const pagina = hojaDePrueba();
    const aviso = '<div class="alert alert-warning">No se guardó lo contado de: Pera</div>';

    pagina.contexto.darPorTerminadaHojaConteo(7);
    pagina.contexto.darPorTerminadaHojaConteoConfirmada();
    pagina.responder({ ok: true, reservadas: [2], aviso });

    expect(pagina.peticiones).toHaveLength(1);
    expect(pagina.contexto.abrirModal).toHaveBeenLastCalledWith('Guardar la hoja', expect.stringContaining('Ver la hoja'));
    expect(pagina.html['.modal-body .avisoResultado']).toBe(aviso);
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });

  /** @comportamiento Guardar sin terminar, con productos reservados, también lo dice y no recarga hasta «Ver la hoja». */
  test('guardar con productos reservados lo dice', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.guardarHojaConteo(7, false);
    pagina.responder({ ok: true, reservadas: [2], aviso: '<div>Pera</div>' });

    expect(pagina.html['.modal-body .avisoResultado']).toBe('<div>Pera</div>');
    expect(pagina.contexto.location.reload).not.toHaveBeenCalled();
  });
});

describe('los avisos de la hoja salen en la pantalla', () => {
  /** @comportamiento El código de la hoja no usa los cuadros del navegador: ni alert, ni confirm, ni prompt. */
  test('sin alert, confirm ni prompt', () => {
    expect(codigoDeLaHoja()).not.toMatch(/\b(alert|confirm|prompt)\(/);
  });

  /** @comportamiento Una respuesta que no es válida enseña el aviso de la vista en la hoja. */
  test('una respuesta no válida enseña el aviso de la vista', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.guardarMotivoHojaConteo(7);
    pagina.peticiones[0].success('<b>Fatal error</b>');

    expect(pagina.html.avisoHojaConteo).toContain('Respuesta no válida del servidor.');
  });

  /** @comportamiento Sin comunicación con el servidor, la hoja enseña el aviso de la vista. */
  test('sin comunicación enseña el aviso de la vista', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.guardarMotivoHojaConteo(7);
    pagina.peticiones[0].error();

    expect(pagina.html.avisoHojaConteo).toContain('No se pudo comunicar con el servidor.');
  });

  /** @comportamiento Si no se pueden leer las incidencias de la hoja, se enseña el aviso del servidor, sin la consulta. */
  test('las incidencias que no se pueden leer enseñan el aviso', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.abrirIncidenciasHojaConteo(7);
    pagina.responder({ error: '<div class="alert alert-danger">No se pudieron leer las incidencias de la hoja.</div>' });

    expect(pagina.html.avisoHojaConteo).toBe('<div class="alert alert-danger">No se pudieron leer las incidencias de la hoja.</div>');
    expect(pagina.contexto.alert).not.toHaveBeenCalled();
    expect(pagina.contexto.abrirModal).not.toHaveBeenCalled();
  });

  /** @comportamiento Si no se puede imprimir, el motivo de informes sale en el aviso de la vista, como texto. */
  test('un fallo al imprimir se avisa como texto', () => {
    const pagina = hojaDePrueba();

    pagina.contexto.imprimirHojaConteo('ciega', '12,15', 'Hoja de conteo nº 7', 7, false);
    pagina.peticiones[0].success({ error: 'No se encontraron <b>artículos</b>' });

    expect(pagina.html.avisoHojaConteo).toContain('textoAviso');
    expect(pagina.html['#avisoHojaConteo .textoAviso']).toBe('No se encontraron <b>artículos</b>');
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
  const lista = { peticiones: [], destino: '', ventana: null, html: {} };
  // `valores` da lo que devuelve `.val()` de cada selector, como las cajas de la ventana del reconteo; el HTML que se
  // escribe se apunta, y el que se lee de una plantilla de la vista es su contenido
  const $ = (selector) => new Proxy({}, {
    get: (_, metodo) => (contenido) => {
      if (metodo === 'val') {
        if (contenido !== undefined) valores[selector] = contenido;
        return valores[selector];
      }
      if (metodo === 'html' || metodo === 'text') {
        if (contenido !== undefined) {
          lista.html[selector] = contenido;
          return undefined;
        }
        return PLANTILLAS[String(selector).slice(1)];
      }
      return undefined;
    },
  });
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
  /** @comportamiento Ver y Modificar abren la hoja marcada para ver o para editar; sin una sola marcada, lo dicen en la lista. */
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
    expect(ninguna.html['#avisoHojaConteo']).toContain('Marca una sola hoja');
    expect(ninguna.contexto.alert).not.toHaveBeenCalled();
    expect(dos.destino).toBe('');
  });

  /** @comportamiento Anular las marcadas pregunta en una ventana, con cuántas son; aceptada, manda la orden de cada una y al acabar recarga. */
  test('anular las marcadas', () => {
    const lista = listaDePrueba({ marcadas: ['7', '8'] });
    const cancelada = listaDePrueba({ marcadas: ['7'] });
    const ninguna = listaDePrueba();

    lista.contexto.anularHojasConteoMarcadas();
    lista.contexto.anularHojasConteoMarcadasConfirmada();
    lista.responder({ ok: true }, 0);
    lista.responder({ ok: true }, 1);
    cancelada.contexto.anularHojasConteoMarcadas();
    ninguna.contexto.anularHojasConteoMarcadas();

    expect(lista.ventana.titulo).toBe('Anular las hojas');
    expect(lista.ventana.contenido).toContain('hojas marcadas?');
    expect(lista.html['.modal-body .numeroPregunta']).toBe(2);
    expect(lista.contexto.confirm).not.toHaveBeenCalled();
    expect(lista.peticiones.map((p) => p.data)).toEqual([{ pulsado: 'anularHojaConteo', id: '7' }, { pulsado: 'anularHojaConteo', id: '8' }]);
    expect(lista.contexto.location.reload).toHaveBeenCalled();
    expect(cancelada.peticiones).toHaveLength(0);
    expect(ninguna.peticiones).toHaveLength(0);
    expect(ninguna.html['#avisoHojaConteo']).toContain('Marca las hojas que quieres anular.');
    expect(ninguna.contexto.alert).not.toHaveBeenCalled();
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
    expect(sinMarcar.ventana.contenido).toMatch(/id="diasReconteo"[^>]*min="1" max="90"/);
    expect(sinMarcar.ventana.contenido).toMatch(/id="productosReconteo"[^>]*min="1" max="200"/);
    expect(sinMarcar.html['#diasReconteo']).toBeUndefined();
    expect(sinMarcar.contexto.$('#diasReconteo').val()).toBe(7);
    expect(sinMarcar.contexto.$('#productosReconteo').val()).toBe(30);
    expect(sinMarcar.ventana.contenido).toContain('enviarReconteoHojasConteo()');
    expect(marcadas.ventana.contenido).toContain('Solo las diferencias de las hojas marcadas');
    expect(marcadas.ventana.contenido).toContain('Las hojas enteras');
    expect(marcadas.ventana.contenido).toContain('enviarReconteoHojasConteo()');
    expect(sinMarcar.peticiones).toHaveLength(0);
    expect(marcadas.peticiones).toHaveLength(0);
  });

  /** @comportamiento Aceptar la ventana manda el reconteo de lo marcado al abrirla y abre la hoja creada para editar (`TQB/CC-2026-043`). */
  test('aceptar el reconteo', () => {
    const sinMarcar = listaDePrueba();
    const marcadas = listaDePrueba({ marcadas: ['7', '8'], valores: { 'input[name="modoReconteo"]:checked': 'completo' } });

    sinMarcar.contexto.reconteoHojasConteo();
    sinMarcar.contexto.$('#diasReconteo').val('14');
    sinMarcar.contexto.$('#productosReconteo').val('20');
    sinMarcar.contexto.enviarReconteoHojasConteo();
    sinMarcar.responder({ ok: true, id: 44 });
    marcadas.contexto.reconteoHojasConteo();
    marcadas.contexto.enviarReconteoHojasConteo();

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
    expect(pagina.valores.unidadesAnular).toBe(5);
    expect(pagina.html['.modal-body .quedanAnular']).toBe(5);
    expect(contenido).toContain('id="textoAnular"');
    expect(contenido).toMatch(/id="botonAnularAplicado"[^>]*disabled/);
  });

  /** @comportamiento Confirmar manda las unidades con el signo del aplicado: negativas para uno negativo y positivas para uno positivo. */
  test('confirmar manda las unidades con el signo del aplicado', () => {
    const negativo = hojaDePrueba({ valores: { unidadesAnular: '2', textoAnular: 'Faltaba el albarán' } });
    const positivo = hojaDePrueba({ valores: { unidadesAnular: '1,5', textoAnular: 'Sobraba' } });

    negativo.contexto.anularAplicado(31, -5);
    negativo.valores.unidadesAnular = '2';
    negativo.contexto.confirmarAnularAplicado();
    negativo.responder({ ok: true });
    positivo.contexto.anularAplicado(32, 4);
    positivo.valores.unidadesAnular = '1,5';
    positivo.contexto.confirmarAnularAplicado();

    expect(negativo.peticion()).toEqual({ pulsado: 'anularAplicado', idLinea: 31, unidades: '-2', texto: 'Faltaba el albarán' });
    expect(negativo.contexto.location.reload).toHaveBeenCalled();
    expect(positivo.peticion()).toEqual({ pulsado: 'anularAplicado', idLinea: 32, unidades: '1.5', texto: 'Sobraba' });
  });

  /** @comportamiento Sin texto, con unidades que no son un número mayor que 0 o con más de las que quedan, no manda nada y avisa en la ventana. */
  test('confirmar sin texto o con unidades no válidas no manda nada', () => {
    const casos = [
      { unidadesAnular: '2', textoAnular: '   ' },
      { unidadesAnular: '0', textoAnular: 'Texto' },
      { unidadesAnular: 'dos', textoAnular: 'Texto' },
      { unidadesAnular: '6', textoAnular: 'Texto' },
    ];

    for (const valores of casos) {
      const pagina = hojaDePrueba({ valores: { textoAnular: valores.textoAnular } });
      pagina.contexto.anularAplicado(31, -5);
      pagina.valores.unidadesAnular = valores.unidadesAnular;
      pagina.contexto.confirmarAnularAplicado();

      expect(pagina.peticiones).toHaveLength(0);
      expect(pagina.html.avisoVentanaHojaConteo).toMatch(/Escribe qué pasó|Las unidades tienen que ser/);
      expect(pagina.contexto.alert).not.toHaveBeenCalled();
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
