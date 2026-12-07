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

const fs = require('fs');
const path = require('path');
const { cargarScriptGlobal } = require('../../../support/js/cargarScriptGlobal');

const FUNCIONES = path.resolve(__dirname, '../../../../TPVFox/modulos/mod_producto/funciones.js');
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

const LINEA = { id: 31, idArticulo: 9, articulo_name: 'Tomate', codBarras: '8410000000017' };

function tarjetaDePrueba({ valores = {}, confirmar = true, extras = {} } = {}) {
  const pagina = { peticiones: [], html: {}, avisos: [], precargadas: [], estilos: {}, plazos: [], fallaCss: false };
  const envoltorio = (id) => new Proxy({}, {
    get: (_, metodo) => {
      if (metodo === 'val') return (valor) => (valor === undefined ? valores[id] ?? '' : (valores[id] = valor));
      // Leer el HTML de una plantilla de la vista da su contenido; escribir, lo apunta. Los avisos son lo que se pone en
      // el aviso de la pantalla
      if (metodo === 'html' || metodo === 'text') {
        return (contenido) => {
          if (contenido === undefined) return PLANTILLAS[id];
          pagina.html[id] = contenido;
          if (id === 'avisoHojaConteo' && contenido !== '') pagina.avisos.push(String(contenido));
          return undefined;
        };
      }
      if (metodo === 'attr') return (nombre, valor) => { if (valor !== undefined) pagina.html[id + '@' + nombre] = valor; };
      // El movimiento de las tarjetas (`TQB/CC-2026-035`): se apuntan los estilos puestos, y puede fallar al aplicarse
      if (metodo === 'css') return (estilos) => { if (pagina.fallaCss) throw new Error('estilo'); pagina.estilos[id] = { ...pagina.estilos[id], ...estilos }; return envoltorio(id); };
      return () => envoltorio(id);
    },
  });
  // Un selector con otro dentro (lo de la ventana, `.modal-body .x`) se apunta entero
  const $ = (selector) => envoltorio(typeof selector === 'string' && selector.startsWith('#') && !selector.includes(' ') ? selector.slice(1) : String(selector));
  $.ajax = (opciones) => { pagina.peticiones.push(opciones); };
  $.parseJSON = JSON.parse;
  pagina.contexto = cargarScriptGlobal(FUNCIONES, {
    $,
    jQuery: $,
    document: {},
    alert: jest.fn(),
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
    // Los plazos no corren solos: el caso los cumple cuando quiere
    setTimeout: (accion, ms) => { pagina.plazos.push({ accion, ms }); return pagina.plazos.length; },
    clearTimeout: () => {},
    ...extras,
  });
  pagina.cumplir = (ms) => { pagina.plazos.filter((p) => p.ms === ms).forEach((p) => { pagina.plazos.splice(pagina.plazos.indexOf(p), 1); p.accion(); }); };
  pagina.transformacion = () => (pagina.estilos.tarjetaMovil || {}).transform || '';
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

  /**
   * @comportamiento Si el producto ya constaba, una ventana pregunta enseñando quién, cuándo y cuánto; con «Guardar el
   *   mío» se reenvía confirmado.
   */
  test('el aviso de que ya constaba', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '6' } });
    pagina.abrir();
    pagina.contexto.guardarConteoMovil(false);

    pagina.responder({ ok: false, yaConstaba: { quien: 'Ana', cuando: '2026-12-04 10:15:00', cantidad: 5 } });

    expect(pagina.contexto.confirm).not.toHaveBeenCalled();
    expect(pagina.contexto.abrirModal).toHaveBeenCalledWith('Ya estaba contado', expect.stringContaining('guardarConteoMovil(true)'));
    expect(pagina.html['.modal-body .quienYaConstaba']).toBe('Ana');
    expect(pagina.html['.modal-body .cantidadYaConstaba']).toBe(5);
    pagina.contexto.guardarConteoMovil(true);
    expect(pagina.llamadas()[2].data).toEqual({ pulsado: 'guardarConteoMovil', id: 5, idLinea: 31, cantidad: '6', confirmar: 1 });
  });

  /** @comportamiento Si no se acepta la ventana, no se reenvía nada. */
  test('sin confirmar no se reenvía', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '6' } });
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

  /** @comportamiento Un fallo de red al pedir la imagen no avisa; al guardar, sí (`TQB/CC-2026-055`, DEV-170). */
  test('un fallo de red con la imagen no avisa', () => {
    const pagina = tarjetaDePrueba({ valores: { cantidadMovil: '8' } });
    pagina.abrir();

    pagina.imagenes()[0].error();
    expect(pagina.avisos).toEqual([]);

    pagina.contexto.guardarConteoMovil(false);
    pagina.llamadas()[pagina.llamadas().length - 1].error();
    expect(pagina.avisos).toHaveLength(1);
    expect(pagina.avisos[0]).toContain('No se pudo comunicar con el servidor. Lo ya guardado se conserva.');
    expect(pagina.contexto.alert).not.toHaveBeenCalled();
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

describe('el movimiento de las tarjetas al deslizar (TQB/CC-2026-035)', () => {
  const DIV = { tagName: 'DIV', parentNode: null };
  // Un arrastre completo: empieza en (200, 300), se mueve y se suelta en el mismo punto
  const arrastrar = (pagina, dx, dy = 0, objetivo = DIV) => {
    pagina.contexto.empezarGestoConteoMovil(200, 300, objetivo);
    pagina.contexto.moverGestoConteoMovil(200 + dx, 300 + dy);
    pagina.contexto.soltarGestoConteoMovil(200 + dx, 300 + dy);
  };
  // Con una tarjeta anterior a la que volver
  const conAnterior = (pagina) => {
    pagina.abrir();
    pagina.contexto.siguienteConteoMovil(5, 31);
    pagina.responder({ ok: true, linea: { ...LINEA, id: 32, idArticulo: 10, articulo_name: 'Lechuga' } });
  };
  const sinMovimiento = { window: { location: { href: '' }, open: jest.fn(), matchMedia: () => ({ matches: true }) } };

  /** @comportamiento El gesto sale de la distancia: 60 píxeles o más a un lado, y a la derecha solo si hay tarjeta anterior. */
  test('el gesto decide por el umbral y el lado', () => {
    const { contexto } = tarjetaDePrueba();

    expect(contexto.decidirGestoConteoMovil(-60, 0, true)).toBe('saltar');
    expect(contexto.decidirGestoConteoMovil(-200, 10, false)).toBe('saltar');
    expect(contexto.decidirGestoConteoMovil(60, 0, true)).toBe('volver');
    expect(contexto.decidirGestoConteoMovil(-59, 0, true)).toBe('nada');
    expect(contexto.decidirGestoConteoMovil(59, 0, true)).toBe('nada');
  });

  /** @comportamiento Un arrastre que va más en vertical que en horizontal —desplazar la página— no es un gesto. */
  test('un arrastre más vertical que horizontal no hace nada', () => {
    const { contexto } = tarjetaDePrueba();

    expect(contexto.decidirGestoConteoMovil(-80, 300, true)).toBe('nada');
    expect(contexto.decidirGestoConteoMovil(80, -90, true)).toBe('nada');
    expect(contexto.decidirGestoConteoMovil(-100, 99, true)).toBe('saltar');
  });

  /** @comportamiento Sin tarjeta anterior, un arrastre a la derecha no es un gesto. */
  test('a la derecha sin tarjeta anterior no hace nada', () => {
    const { contexto } = tarjetaDePrueba();

    expect(contexto.decidirGestoConteoMovil(200, 0, false)).toBe('nada');
  });

  /** @comportamiento El arrastre no empieza sobre el campo, los selectores ni los enlaces, ni dentro de ellos; sobre un botón sí. */
  test('el arrastre no empieza sobre el campo pero sí sobre los botones', () => {
    ['INPUT', 'SELECT', 'TEXTAREA', 'A'].forEach((etiqueta) => {
      const pagina = tarjetaDePrueba();
      pagina.abrir();
      arrastrar(pagina, -120, 0, { tagName: etiqueta, parentNode: null });
      pagina.cumplir(200);
      expect(pagina.ordenes()).toEqual(['siguienteConteoMovil']);
      expect(pagina.transformacion()).toBe('');
    });
    const dentro = tarjetaDePrueba();
    dentro.abrir();
    arrastrar(dentro, -120, 0, { tagName: 'SPAN', parentNode: { tagName: 'A', parentNode: null } });
    dentro.cumplir(200);
    expect(dentro.ordenes()).toEqual(['siguienteConteoMovil']);
    const boton = tarjetaDePrueba();
    boton.abrir();
    arrastrar(boton, -120, 0, { tagName: 'BUTTON', parentNode: null });
    boton.cumplir(200);
    expect(boton.ordenes()).toEqual(['siguienteConteoMovil', 'saltarConteoMovil']);
  });

  /** @comportamiento Mientras se arrastra, la tarjeta sigue al dedo con un giro y enseña lo que hará según el lado. */
  test('al arrastrar la tarjeta sigue al dedo y enseña lo que hará', () => {
    const pagina = tarjetaDePrueba();
    conAnterior(pagina);

    pagina.contexto.empezarGestoConteoMovil(200, 300, DIV);
    pagina.contexto.moverGestoConteoMovil(150, 300);
    expect(pagina.transformacion()).toContain('translateX(-50px)');
    expect(pagina.transformacion()).toContain('rotate(-2.5deg)');
    expect(pagina.html.etiquetaGestoMovil).toBe('Saltar');

    pagina.contexto.moverGestoConteoMovil(260, 300);
    expect(pagina.transformacion()).toContain('translateX(60px)');
    expect(pagina.html.etiquetaGestoMovil).toBe('Volver');
  });

  /** @comportamiento Un arrastre sobre todo vertical no mueve la tarjeta. */
  test('un arrastre vertical no mueve la tarjeta', () => {
    const pagina = tarjetaDePrueba();
    conAnterior(pagina);

    pagina.contexto.empezarGestoConteoMovil(200, 300, DIV);
    pagina.contexto.moverGestoConteoMovil(150, 450);

    expect(pagina.transformacion()).toBe('');
    expect(pagina.html.etiquetaGestoMovil || '').toBe('');
  });

  /** @comportamiento Un gesto corto devuelve la tarjeta a su sitio y no ejecuta ninguna orden. */
  test('un gesto corto devuelve la tarjeta a su sitio sin ejecutar nada', () => {
    const pagina = tarjetaDePrueba();
    conAnterior(pagina);
    const antes = pagina.ordenes().length;

    arrastrar(pagina, -40);
    pagina.cumplir(200);

    expect(pagina.transformacion()).toBe('');
    expect(pagina.html.etiquetaGestoMovil).toBe('');
    expect(pagina.ordenes().length).toBe(antes);
  });

  /** @comportamiento Sin tarjeta —no quedan productos o se preparan las imágenes—, un gesto largo a la izquierda no saca la pantalla ni deja plazos (`TQB/CC-2026-054`). */
  test('sin tarjeta un gesto a la izquierda no hace nada', () => {
    const pagina = tarjetaDePrueba();
    pagina.contexto.siguienteConteoMovil(5);
    pagina.responder({ ok: true, linea: null });

    arrastrar(pagina, -120);

    expect(pagina.transformacion()).not.toContain('110%');
    expect(pagina.plazos.filter((p) => p.ms === 200 || p.ms === 10000)).toHaveLength(0);
    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil']);
  });

  /** @comportamiento Un gesto largo a la izquierda saca la tarjeta; tras la salida se salta, y la nueva entra por el lado contrario. */
  test('un gesto largo a la izquierda saca la tarjeta, salta y la nueva entra por el otro lado', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    arrastrar(pagina, -120);
    expect(pagina.transformacion()).toContain('translateX(-110%)');
    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil']);

    pagina.cumplir(200);
    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil', 'saltarConteoMovil']);
    pagina.responder({ ok: true });
    pagina.responder({ ok: true, linea: { ...LINEA, id: 32, idArticulo: 10, articulo_name: 'Lechuga' } });

    expect(pagina.html.nombreMovil).toBe('Lechuga');
    expect(pagina.transformacion()).toContain('translateX(110%)');
    pagina.cumplir(0);
    expect(pagina.transformacion()).toBe('');
  });

  /** @comportamiento Un gesto largo a la derecha, con tarjeta anterior, saca la tarjeta, vuelve a la anterior y esta entra por la izquierda. */
  test('un gesto largo a la derecha vuelve y la anterior entra por el otro lado', () => {
    const pagina = tarjetaDePrueba();
    conAnterior(pagina);
    const antes = pagina.ordenes().length;

    arrastrar(pagina, 120);
    expect(pagina.transformacion()).toContain('translateX(110%)');
    pagina.cumplir(200);

    expect(pagina.html.nombreMovil).toBe('Tomate');
    expect(pagina.ordenes().length).toBe(antes);
    expect(pagina.transformacion()).toContain('translateX(-110%)');
    pagina.cumplir(0);
    expect(pagina.transformacion()).toBe('');
  });

  /** @comportamiento A la derecha sin tarjeta anterior la tarjeta no sale: vuelve a su sitio y no se ejecuta nada. */
  test('a la derecha sin tarjeta anterior la tarjeta vuelve a su sitio', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    arrastrar(pagina, 120);
    pagina.cumplir(200);

    expect(pagina.transformacion()).toBe('');
    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil']);
  });

  /** @comportamiento Si la orden de saltar falla, se avisa como hoy y la tarjeta vuelve a su sitio. */
  test('si la orden de saltar falla la tarjeta vuelve a su sitio y se avisa', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    arrastrar(pagina, -120);
    pagina.cumplir(200);
    pagina.responder({ ok: false, motivo: 'La hoja ya no admite contar', error: '<div class="alert">La hoja ya no admite contar</div>' });

    expect(pagina.avisos).toEqual(['<div class="alert">La hoja ya no admite contar</div>']);
    expect(pagina.transformacion()).toBe('');
    expect(pagina.html.etiquetaGestoMovil).toBe('');
  });

  /** @comportamiento Mientras hay un gesto en curso, o una orden en camino, otro gesto no empieza ni repite la orden. */
  test('un segundo gesto mientras hay otro en curso no hace nada', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    arrastrar(pagina, -120);
    arrastrar(pagina, -120);
    pagina.cumplir(200);
    expect(pagina.ordenes().filter((o) => o === 'saltarConteoMovil')).toHaveLength(1);

    // Con la orden aún en camino, otro gesto después del plazo tampoco la repite
    pagina.cumplir(10000);
    arrastrar(pagina, -120);
    pagina.cumplir(200);
    expect(pagina.ordenes().filter((o) => o === 'saltarConteoMovil')).toHaveLength(1);
    expect(pagina.transformacion()).toBe('');
  });

  /** @comportamiento El plazo propio deja la tarjeta en su sitio aunque el navegador no avise del fin de la transición. */
  test('el plazo propio deja la tarjeta en su sitio sin esperar a la transición', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    arrastrar(pagina, -120);
    expect(pagina.transformacion()).not.toBe('');
    pagina.cumplir(10000);

    expect(pagina.transformacion()).toBe('');
    expect(pagina.html.etiquetaGestoMovil).toBe('');
  });

  /** @comportamiento Con menos movimiento pedido no hay transiciones ni desplazamiento: el gesto largo cambia la tarjeta como hoy. */
  test('con menos movimiento no hay transiciones y el gesto cambia la tarjeta', () => {
    const pagina = tarjetaDePrueba({ extras: sinMovimiento });
    pagina.abrir();

    arrastrar(pagina, -120);

    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil', 'saltarConteoMovil']);
    expect(pagina.estilos.tarjetaMovil).toBeUndefined();
    expect(pagina.plazos).toHaveLength(0);
  });

  /** @comportamiento Con una red lenta, la tarjeta que salió espera fuera a la nueva: no vuelve a su sitio a los 400 ms, que se vería entrar la vieja por la izquierda. */
  test('una respuesta lenta no devuelve la tarjeta vieja', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    arrastrar(pagina, -120);
    pagina.cumplir(200);
    pagina.cumplir(400);
    expect(pagina.transformacion()).toContain('translateX(-110%)');
    pagina.responder({ ok: true });
    pagina.responder({ ok: true, linea: { ...LINEA, id: 32, idArticulo: 10, articulo_name: 'Lechuga' } });

    expect(pagina.html.nombreMovil).toBe('Lechuga');
    expect(pagina.transformacion()).toContain('translateX(110%)');
    pagina.cumplir(250);
    expect(pagina.transformacion()).toBe('');
  });

  /** @comportamiento Si tras el gesto no quedan productos, la tarjeta con el aviso queda en su sitio. */
  test('sin más productos tras el gesto el aviso queda en su sitio', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();

    arrastrar(pagina, -120);
    pagina.cumplir(200);
    pagina.responder({ ok: true });
    pagina.responder({ ok: true, linea: null });

    expect(JSON.stringify(pagina.html)).toContain('No quedan');
    expect(pagina.transformacion()).toBe('');
  });

  /** @comportamiento La tarjeta nueva fija su punto de entrada leyendo su posición antes de moverse; si no, el navegador no lo pinta y entra desde donde salió la anterior. */
  test('la tarjeta nueva fija su punto de entrada antes de moverse', () => {
    let lecturas = 0;
    const tarjeta = { get offsetWidth() { lecturas += 1; return 300; } };
    const pagina = tarjetaDePrueba({ extras: { document: { getElementById: () => tarjeta } } });
    pagina.abrir();

    arrastrar(pagina, -120);
    pagina.cumplir(200);
    pagina.responder({ ok: true });
    pagina.responder({ ok: true, linea: { ...LINEA, id: 32, idArticulo: 10 } });

    expect(lecturas).toBe(1);
    expect(pagina.transformacion()).toContain('translateX(110%)');
  });

  /** @comportamiento El movimiento es una capa: si el estilo falla al aplicarse, la orden se ejecuta igual. */
  test('si el movimiento falla la orden se ejecuta igual', () => {
    const pagina = tarjetaDePrueba();
    pagina.abrir();
    pagina.fallaCss = true;

    arrastrar(pagina, -120);
    pagina.cumplir(200);

    expect(pagina.ordenes()).toEqual(['siguienteConteoMovil', 'saltarConteoMovil']);
  });
});

describe('la pantalla de carga al entrar en las tarjetas (TQB/CC-2026-036)', () => {
  const ids = (n) => Array.from({ length: n }, (_, i) => i + 1);
  const lista = (pagina, productos, extra = {}) => pagina.peticiones[0].success(JSON.stringify({ ok: true, productos, conImagenes: true, ...extra }));
  const tanda = (pagina, indice, desde, cuantas) => pagina.peticiones[indice].success(JSON.stringify({ ok: true, imagenes: Object.fromEntries(ids(cuantas).map((n) => [desde + n - 1, ''])) }));
  const ordenesPedidas = (pagina) => pagina.peticiones.map((p) => p.data.pulsado);

  /** @comportamiento Al entrar no se pide la primera tarjeta: se pide la lista de la precarga. */
  test('al entrar se pide la lista y no la primera tarjeta', () => {
    const pagina = tarjetaDePrueba();

    pagina.contexto.entrarConteoMovil(5);

    expect(pagina.peticiones.map((p) => p.data)).toEqual([{ pulsado: 'imagenesConteoMovil', id: 5 }]);
  });

  /** @comportamiento Con imágenes que cargar se enseña la espera con su avance, y la primera tarjeta sale al llegar la última tanda. */
  test('con imágenes que esperar enseña el avance y al terminar sale la primera tarjeta', () => {
    const pagina = tarjetaDePrueba();
    pagina.contexto.entrarConteoMovil(5);

    lista(pagina, ids(12));
    expect(pagina.html.tarjetaMovil).toContain('Preparando las imágenes');
    expect(pagina.html.tarjetaMovil).toContain('Empezar sin esperar');
    expect(ordenesPedidas(pagina)).not.toContain('siguienteConteoMovil');

    tanda(pagina, 1, 1, 10);
    expect(pagina.html.avanceCargaMovil).toBe('10 de 12');
    expect(ordenesPedidas(pagina)).not.toContain('siguienteConteoMovil');

    tanda(pagina, 2, 11, 2);
    expect(ordenesPedidas(pagina)).toContain('siguienteConteoMovil');
  });

  /** @comportamiento «Empezar sin esperar» pide la primera tarjeta ya y detiene la precarga: no se pide ninguna tanda más. */
  test('empezar sin esperar pide la primera tarjeta y detiene la precarga', () => {
    const pagina = tarjetaDePrueba();
    pagina.contexto.entrarConteoMovil(5);
    lista(pagina, ids(25));

    pagina.contexto.empezarSinEsperarConteoMovil();
    expect(ordenesPedidas(pagina)).toContain('siguienteConteoMovil');
    const antes = pagina.peticiones.length;
    tanda(pagina, 1, 1, 10);

    expect(pagina.peticiones.length).toBe(antes);
  });

  /** @comportamiento El fallo de una tanda —rechazo, respuesta no válida o red— termina la espera y sale la primera tarjeta. */
  test('un fallo de una tanda termina la espera', () => {
    ['{"ok":false,"motivo":"x"}', 'no es json'].forEach((respuesta) => {
      const pagina = tarjetaDePrueba();
      pagina.contexto.entrarConteoMovil(5);
      lista(pagina, ids(25));
      pagina.peticiones[1].success(respuesta);
      expect(ordenesPedidas(pagina)).toContain('siguienteConteoMovil');
    });
    const red = tarjetaDePrueba();
    red.contexto.entrarConteoMovil(5);
    lista(red, ids(25));
    red.peticiones[1].error();
    expect(ordenesPedidas(red)).toContain('siguienteConteoMovil');
    expect(red.avisos).toEqual([]);
  });

  /** @comportamiento Un rechazo o un error de la lista termina la espera y sale la primera tarjeta, sin tandas. */
  test('un fallo de la lista termina la espera', () => {
    const rechazo = tarjetaDePrueba();
    rechazo.contexto.entrarConteoMovil(5);
    rechazo.peticiones[0].success(JSON.stringify({ ok: false, motivo: 'No tiene permiso' }));
    expect(ordenesPedidas(rechazo)).toEqual(['imagenesConteoMovil', 'siguienteConteoMovil']);

    const red = tarjetaDePrueba();
    red.contexto.entrarConteoMovil(5);
    red.peticiones[0].error();
    expect(ordenesPedidas(red)).toEqual(['imagenesConteoMovil', 'siguienteConteoMovil']);
    expect(red.avisos).toEqual([]);
  });

  /** @comportamiento Sin imágenes configuradas no hay espera ni se piden tandas. */
  test('sin imágenes configuradas no hay espera', () => {
    const pagina = tarjetaDePrueba();
    pagina.contexto.entrarConteoMovil(5);

    lista(pagina, ids(12), { conImagenes: false });

    expect(ordenesPedidas(pagina)).toEqual(['imagenesConteoMovil', 'siguienteConteoMovil']);
    expect(pagina.html.tarjetaMovil || '').not.toContain('Preparando');
  });

  /** @comportamiento Sin productos, o con todas las imágenes ya guardadas, no hay espera. */
  test('sin nada que cargar no hay espera', () => {
    const vacia = tarjetaDePrueba();
    vacia.contexto.entrarConteoMovil(5);
    lista(vacia, []);
    expect(ordenesPedidas(vacia)).toContain('siguienteConteoMovil');

    const guardadas = tarjetaDePrueba();
    ids(3).forEach((n) => { guardadas.contexto.conteoMovil.imagenes[n] = ''; });
    guardadas.contexto.entrarConteoMovil(5);
    lista(guardadas, ids(3));
    expect(ordenesPedidas(guardadas)).toContain('siguienteConteoMovil');
    expect(guardadas.html.tarjetaMovil || '').not.toContain('Preparando');
  });

  /** @comportamiento Una segunda entrada mientras hay una precarga en marcha no lanza otra. */
  test('una sola precarga a la vez', () => {
    const pagina = tarjetaDePrueba();

    pagina.contexto.entrarConteoMovil(5);
    pagina.contexto.entrarConteoMovil(5);

    expect(pagina.peticiones).toHaveLength(1);
  });
});

describe('los gestos de la tarjeta', () => {
  /** @comportamiento Al entrar, la página pone en la tarjeta los cuatro oyentes del arrastre, y arrastrar la mueve. */
  test('iniciar los gestos pone los cuatro oyentes en la tarjeta', () => {
    const oyentes = {};
    const tarjeta = { addEventListener: (evento, oyente) => { oyentes[evento] = oyente; } };
    const pagina = tarjetaDePrueba({ extras: { document: { getElementById: (id) => (id === 'tarjetaMovil' ? tarjeta : null) } } });

    pagina.contexto.iniciarGestosConteoMovil();

    expect(Object.keys(oyentes).sort()).toEqual(['touchcancel', 'touchend', 'touchmove', 'touchstart']);
    oyentes.touchstart({ changedTouches: [{ clientX: 200, clientY: 300 }], target: { tagName: 'DIV', parentNode: null } });
    oyentes.touchmove({ changedTouches: [{ clientX: 150, clientY: 300 }] });
    expect(pagina.transformacion()).toContain('translateX(-50px)');
  });
});
