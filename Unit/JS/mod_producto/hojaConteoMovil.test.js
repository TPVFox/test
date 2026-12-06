/**
 * La tarjeta de contar desde el móvil (`modulos/mod_producto/funciones.js`, `TQB/CC-2026-013`): «Guardar y siguiente»
 * solo guarda lo que la persona anotó —el campo vacío no guarda ni avanza, y el 0 se digita o lo pone «No queda», sin guardar—, el
 * aviso de que el producto ya constaba, deslizar a la izquierda salta y a la derecha vuelve sin guardar nada, y la
 * imagen es una ayuda que puede faltar.
 *
 * Se ejecuta en un contexto propio de Node, con un jQuery de prueba que guarda el valor de cada caja por su `#id` y
 * apunta las peticiones sin enviarlas: el caso responde por la petición.
 */

'use strict';

const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_producto/funciones.js');

const LINEA = { id: 31, idArticulo: 9, articulo_name: 'Tomate', codBarras: '8410000000017' };

function tarjetaDePrueba({ valores = {}, confirmar = true } = {}) {
  const pagina = { peticiones: [], html: {}, avisos: [], precargadas: [] };
  const envoltorio = (id) => new Proxy({}, {
    get: (_, metodo) => {
      if (metodo === 'val') return (valor) => (valor === undefined ? valores[id] ?? '' : (valores[id] = valor));
      if (metodo === 'html' || metodo === 'text') return (contenido) => { if (contenido !== undefined) pagina.html[id] = contenido; };
      if (metodo === 'attr') return (nombre, valor) => { if (valor !== undefined) pagina.html[id + '@' + nombre] = valor; };
      return () => envoltorio(id);
    },
  });
  const $ = (selector) => envoltorio(typeof selector === 'string' && selector.startsWith('#') ? selector.slice(1) : '');
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    document: {},
    alert: (texto) => { pagina.avisos.push(String(texto)); },
    confirm: jest.fn(() => confirmar),
    prompt: jest.fn(),
    abrirModal: jest.fn(),
    cerrarPopUp: jest.fn(),
    focusAlLanzarModal: jest.fn(),
    location: { reload: jest.fn() },
    window: { location: { href: '' }, open: jest.fn() },
    console: { log() {} },
    // La precarga de las imágenes (`TQB/CC-2026-034`) crea un `Image` por dirección: aquí solo se apunta
    Image: class { set src(direccion) { pagina.precargadas.push(direccion); } },
  });
  // La imagen se pide aparte, al enseñar cada tarjeta: las demás peticiones van sin ella
  pagina.llamadas = () => pagina.peticiones.filter((p) => p.data.pulsado !== 'imagenConteoMovil');
  pagina.imagenes = () => pagina.peticiones.filter((p) => p.data.pulsado === 'imagenConteoMovil');
  pagina.valores = valores;
  pagina.responder = (respuesta, indice = pagina.llamadas().length - 1) => pagina.llamadas()[indice].success(JSON.stringify(respuesta));
  pagina.ordenes = () => pagina.llamadas().map((p) => p.data.pulsado);
  // Abre la tarjeta con un producto, como al pedir el siguiente
  pagina.abrir = (linea = LINEA) => {
    const anotado = valores.cantidadMovil;
    pagina.contexto.siguienteConteoMovil(5);
    pagina.responder({ ok: true, linea });
    // Pintar la tarjeta deja la caja vacía: lo anotado lo escribe la persona después
    if (anotado !== undefined) { valores.cantidadMovil = anotado; }
  };
  return pagina;
}

describe('la tarjeta de contar desde el móvil', () => {
  /** @comportamiento Abrir la tarjeta pide el siguiente producto de la hoja y lo enseña. */
  test('pide el siguiente y lo enseña', () => {
    const pagina = tarjetaDePrueba();

    pagina.abrir();

    expect(pagina.llamadas()[0].data).toEqual({ pulsado: 'siguienteConteoMovil', id: 5 });
    expect(JSON.stringify(pagina.html)).toContain('Tomate');
  });

  /** @comportamiento Con el campo vacío, «Guardar y siguiente» no guarda ni avanza, y avisa. */
  test('con el campo vacío no guarda', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '  ' } });
    pagina.abrir();
    const antes = pagina.llamadas().length;

    pagina.contexto.guardarConteoMovil(false);

    expect(pagina.llamadas().length).toBe(antes);
    expect(pagina.avisos.length).toBe(1);
  });

  /** @comportamiento Lo anotado se envía con la línea, y al guardar pide el siguiente. */
  test('guardar envía lo anotado y pide el siguiente', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '8' } });
    pagina.abrir();

    pagina.contexto.guardarConteoMovil(false);
    pagina.responder({ ok: true });

    expect(pagina.llamadas()[1].data).toEqual({ pulsado: 'guardarConteoMovil', id: 5, idLinea: 31, cantidad: '8', confirmar: 0 });
    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil', 'guardarConteoMovil', 'siguienteConteoMovil']);
  });

  /**
   * @comportamiento «No queda» solo pone el 0 en el campo, sin guardar: un toque sin querer no registra nada. Se guarda
   *   con «Guardar y siguiente».
   */
  test('No queda pone 0 y no guarda', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '' } });
    pagina.abrir();
    const antes = pagina.llamadas().length;

    pagina.contexto.noQuedaConteoMovil();

    expect(pagina.valores.cantidadMovil).toBe('0');
    expect(pagina.llamadas()).toHaveLength(antes);

    pagina.contexto.guardarConteoMovil(false);

    expect(pagina.llamadas()[antes].data.pulsado).toBe('guardarConteoMovil');
    expect(pagina.llamadas()[antes].data.cantidad).toBe('0');
  });

  /** @comportamiento Deslizar a la izquierda salta el producto y pide el siguiente. */
  test('izquierda salta', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    pagina.contexto.deslizarConteoMovil(-120);
    pagina.responder({ ok: true });

    expect(pagina.llamadas()[1].data).toEqual({ pulsado: 'saltarConteoMovil', id: 5, idLinea: 31 });
    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil', 'saltarConteoMovil', 'siguienteConteoMovil']);
  });

  /** @comportamiento Deslizar a la derecha vuelve a la tarjeta anterior, sin pedir nada al servidor. */
  test('derecha vuelve', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();
    pagina.contexto.deslizarConteoMovil(-120);
    pagina.responder({ ok: true });
    pagina.responder({ ok: true, linea: { id: 32, idArticulo: 10, articulo_name: 'Lechuga', codBarras: '' } });
    const antes = pagina.llamadas().length;

    pagina.contexto.deslizarConteoMovil(120);

    expect(pagina.llamadas().length).toBe(antes);
    expect(pagina.html.nombreMovil).toBe('Tomate');
  });

  /** @comportamiento Ningún gesto guarda: un deslizamiento corto no hace nada y ninguno envía lo contado. */
  test('ningún gesto guarda', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '8' } });
    pagina.abrir();

    pagina.contexto.deslizarConteoMovil(20);
    pagina.contexto.deslizarConteoMovil(-120);
    pagina.contexto.deslizarConteoMovil(120);

    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil', 'saltarConteoMovil']);
  });

  /** @comportamiento Si el producto ya constaba, el aviso enseña quién, cuándo y cuánto; al confirmar se reenvía confirmado. */
  test('el aviso de que ya constaba', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '6' }, confirmar: true });
    pagina.abrir();
    pagina.contexto.guardarConteoMovil(false);

    pagina.responder({ ok: false, yaConstaba: { quien: 'Ana', cuando: '2026-12-04 10:15:00', cantidad: 5 } });

    expect(pagina.contexto.confirm).toHaveBeenCalledTimes(1);
    expect(pagina.contexto.confirm.mock.calls[0][0]).toContain('Ana');
    expect(pagina.contexto.confirm.mock.calls[0][0]).toContain('5');
    expect(pagina.llamadas()[2].data).toEqual({ pulsado: 'guardarConteoMovil', id: 5, idLinea: 31, cantidad: '6', confirmar: 1 });
  });

  /** @comportamiento Si no se confirma el aviso, no se reenvía nada. */
  test('sin confirmar no se reenvía', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '6' }, confirmar: false });
    pagina.abrir();
    pagina.contexto.guardarConteoMovil(false);

    pagina.responder({ ok: false, yaConstaba: { quien: 'Ana', cuando: '2026-12-04 10:15:00', cantidad: 5 } });

    expect(pagina.llamadas().length).toBe(2);
  });

  /** @comportamiento Un doble toque en «Guardar y siguiente» manda una sola orden; al responder, la tarjeta sigue (`TQB/CC-2026-015`). */
  test('un doble toque no repite el guardado', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '8' } });
    pagina.abrir();

    pagina.contexto.guardarConteoMovil(false);
    pagina.contexto.guardarConteoMovil(false);

    expect(pagina.ordenes().filter((orden) => orden === 'guardarConteoMovil')).toHaveLength(1);
    pagina.responder({ ok: true });
    expect(pagina.ordenes().pop()).toBe('siguienteConteoMovil');
  });

  /** @comportamiento Dos «Saltar» seguidos piden un solo siguiente (`TQB/CC-2026-015`). */
  test('un doble saltar no apila dos veces', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    pagina.contexto.saltarConteoMovil();
    pagina.contexto.saltarConteoMovil();

    expect(pagina.ordenes().filter((orden) => orden === 'saltarConteoMovil')).toHaveLength(1);
  });

  /** @comportamiento Una respuesta que no es JSON se avisa, y la tarjeta no se queda bloqueada (`TQB/CC-2026-015`). */
  test('una respuesta no válida se avisa y no bloquea', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '8' } });
    pagina.abrir();

    pagina.contexto.guardarConteoMovil(false);
    pagina.llamadas()[pagina.llamadas().length - 1].success('<br />Warning: algo en PHP');

    expect(pagina.avisos.join(' ')).toContain('Respuesta no válida');
    pagina.contexto.guardarConteoMovil(false);
    expect(pagina.ordenes().filter((orden) => orden === 'guardarConteoMovil')).toHaveLength(2);
  });

  /** @comportamiento Si falla la red, avisa y deja volver a pulsar (`TQB/CC-2026-015`). */
  test('un fallo de red deja volver a pulsar', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '8' } });
    pagina.abrir();

    pagina.contexto.guardarConteoMovil(false);
    pagina.llamadas()[pagina.llamadas().length - 1].error();
    pagina.contexto.guardarConteoMovil(false);

    expect(pagina.ordenes().filter((orden) => orden === 'guardarConteoMovil')).toHaveLength(2);
  });

  /** @comportamiento La imagen se pide aparte y, si no hay, la tarjeta funciona igual. */
  test('sin imagen la tarjeta funciona', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '8' } });
    pagina.abrir();

    expect(pagina.imagenes()[0].data).toEqual({ pulsado: 'imagenConteoMovil', idArticulo: 9 });
    pagina.imagenes()[0].success(JSON.stringify({ ok: true, imagen: '' }));
    pagina.contexto.guardarConteoMovil(false);

    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil', 'guardarConteoMovil']);
    expect(pagina.html['imagenMovil@src']).toBeUndefined();
  });

  /** @comportamiento La precarga pide la lista y después las imágenes de 10 en 10, una tanda cada vez, y las precarga en el navegador. */
  test('la precarga pide la lista y las tandas de una en una', () => {
    const pagina = tarjetaDePrueba();
    const ids = Array.from({ length: 12 }, (_, n) => n + 1);

    pagina.contexto.precargarImagenesConteoMovil(5);
    expect(pagina.peticiones.map((p) => p.data)).toEqual([{ pulsado: 'imagenesConteoMovil', id: 5 }]);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, productos: ids }));

    expect(pagina.peticiones).toHaveLength(2);
    expect(pagina.peticiones[1].data.ids).toBe('1,2,3,4,5,6,7,8,9,10');
    pagina.peticiones[1].success(JSON.stringify({ ok: true, imagenes: { 1: 'https://web/1.jpg', 2: '' } }));

    expect(pagina.peticiones).toHaveLength(3);
    expect(pagina.peticiones[2].data.ids).toBe('11,12');
    expect(pagina.precargadas).toEqual(['https://web/1.jpg']);
  });

  /** @comportamiento La tarjeta usa la imagen ya precargada —también si no tiene— y no la pide otra vez. */
  test('la tarjeta usa la imagen precargada sin pedirla', () => {
    const pagina = tarjetaDePrueba();
    pagina.contexto.precargarImagenesConteoMovil(5);
    pagina.peticiones[0].success(JSON.stringify({ ok: true, productos: [9, 10] }));
    pagina.peticiones[1].success(JSON.stringify({ ok: true, imagenes: { 9: 'https://web/9.jpg', 10: '' } }));

    pagina.abrir();
    pagina.abrir({ ...LINEA, id: 32, idArticulo: 10 });

    expect(pagina.imagenes()).toHaveLength(0);
    expect(pagina.html['imagenMovil@src']).toBe('https://web/9.jpg');
  });

  /** @comportamiento Una imagen que no se ha precargado se pide aparte, como siempre. */
  test('sin precarga la tarjeta pide la suya', () => {
    const pagina = tarjetaDePrueba();

    pagina.abrir();

    expect(pagina.imagenes()).toHaveLength(1);
  });

  /** @comportamiento Una respuesta que falla detiene la precarga sin avisar, y la tarjeta funciona. */
  test('un fallo de la precarga no avisa ni bloquea', () => {
    const pagina = tarjetaDePrueba();
    pagina.contexto.precargarImagenesConteoMovil(5);
    pagina.peticiones[0].success('Error: no es JSON');
    pagina.contexto.precargarImagenesConteoMovil(5);
    pagina.peticiones[1].success(JSON.stringify({ ok: true, productos: [9] }));
    pagina.peticiones[2].success(JSON.stringify({ ok: false, motivo: 'Solo se cuenta una hoja en creación o en conteo.' }));

    pagina.abrir();

    expect(pagina.avisos).toEqual([]);
    expect(pagina.imagenes()).toHaveLength(1);
  });

  /** @comportamiento Al volver a una tarjeta se pone su imagen guardada, sin pedirla otra vez. */
  test('volver pone la imagen sin pedirla', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();
    pagina.imagenes()[0].success(JSON.stringify({ ok: true, imagen: 'https://web/9.jpg' }));
    pagina.contexto.siguienteConteoMovil(5, 31);
    pagina.responder({ ok: true, linea: { ...LINEA, id: 32, idArticulo: 10 } });
    pagina.imagenes()[1].success(JSON.stringify({ ok: true, imagen: '' }));
    delete pagina.html['imagenMovil@src'];

    pagina.contexto.volverConteoMovil();

    expect(pagina.imagenes()).toHaveLength(2);
    expect(pagina.html['imagenMovil@src']).toBe('https://web/9.jpg');
  });

  /** @comportamiento Cuando no quedan productos, lo dice y no pide más. */
  test('sin más productos lo dice', () => {
    const pagina = tarjetaDePrueba();

    pagina.contexto.siguienteConteoMovil(5);
    pagina.responder({ ok: true, linea: null });

    expect(JSON.stringify(pagina.html)).toContain('No quedan');
    expect(pagina.llamadas().length).toBe(1);
  });
});
