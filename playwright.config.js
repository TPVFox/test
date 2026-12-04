const { defineConfig } = require('@playwright/test');

// Las dos mitades de la suite leen su configuración del mismo sitio. Sin esto, PHP leía
// `test/.env` y Playwright no, de modo que una variable escrita en el fichero hacía fallar
// la pasada diciendo que faltaba.
require('./support/entorno').cargarEntorno();

// La base termina siempre en barra. Los recorridos navegan con rutas relativas
// —«modulos/…», sin barra inicial— y así es como las resuelve URL(): sin la barra
// final, el último tramo de la base se pierde, de modo que una aplicación servida
// en http://host/TPVFox acabaría pidiendo http://host/modulos/… y respondiendo 404
// sin que nada indique por qué.
function baseConBarraFinal(url) {
  return url.endsWith('/') ? url : url + '/';
}

// Los recorridos que corren de uno en uno: los de productos relacionados y el de aplicar una
// relación desde «Reorganizar».
const EN_SERIE = [/mod_relaciones[\\/].*\.spec\.js$/, /mod_reorganizacion[\\/]aplicar-relacion(-reunir)?\.spec\.js$/];

// Los que cambian la configuración de toda la instalación y corren cuando han terminado los demás, de uno en uno:
// el disparo de las tareas al iniciar sesión, que activado lanzaría las tareas en los inicios de sesión de los
// demás recorridos. Es el «teardown» de los otros dos proyectos: corre aunque alguno de ellos falle.
const AL_FINAL = [/mod_tareas_cron[\\/]esperado[\\/]tareas-sesion\.spec\.js$/];

// Requiere la aplicación en marcha, y en dos puertos: el resto de la suite corre contra el
// despliegue del ejercicio vigente, y los recorridos de `mod_reorganizacion` necesitan además
// el del anterior en `TPVFOX_URL_ANTERIOR`. `npm run entorno:preparar` deja la configuración
// puesta; los servidores se levantan aparte (docs/instalacion.md).
module.exports = defineConfig({
  testDir: './E2E/specs',
  globalSetup: require.resolve('./support/global-setup.js'),
  timeout: 30_000,
  retries: 0,
  use: {
    baseURL: baseConBarraFinal(process.env.TPVFOX_URL || 'http://localhost:8080'),
    trace: 'on',
    video: 'on',
    screenshot: 'on'
  },
  // El JSON no es para leerlo: lo consume el informe de pruebas unitarias y de integración para
  // poder decir quién cubre cada fichero del producto. Va fuera de `E2E/informe-ultimo` porque
  // el reporter HTML vacía esa carpeta antes de escribir y se lo llevaría por delante.
  // Los recorridos de productos relacionados escriben en la misma base, la del ejercicio
  // anterior, desde varios ficheros: corren de uno en uno para que la siembra de uno no pise lo
  // que está probando otro. Con ellos va el de aplicar una relación, que siembra una relación en
  // la base del vigente mientras el listado cuenta las suyas. El resto sigue en paralelo.
  projects: [
    { name: 'relaciones', testMatch: EN_SERIE, workers: 1, teardown: 'al-final' },
    { name: 'resto', testIgnore: [...EN_SERIE, ...AL_FINAL], teardown: 'al-final' },
    { name: 'al-final', testMatch: AL_FINAL, workers: 1 }
  ],
  reporter: [
    ['list'],
    ['html', { outputFolder: 'E2E/informe-ultimo', open: 'never' }],
    ['json', { outputFile: 'E2E/resultados.json' }]
  ]
});
