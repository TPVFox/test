#!/bin/sh
# Intérprete de prueba de las tareas lanzadas aparte: no ejecuta nada, anota con qué argumentos se le llamó
# en el fichero que indica TPVFOX_TEST_INTERPRETE_SALIDA, una línea por llamada.
printf '%s\n' "$*" >> "$TPVFOX_TEST_INTERPRETE_SALIDA"
