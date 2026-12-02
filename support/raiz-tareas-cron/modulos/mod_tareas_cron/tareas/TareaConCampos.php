<?php
/*
 * Tarea de prueba que declara su descripción y sus campos, para el selector de la ficha.
 */

class TareaConCampos
{
    const DESCRIPCION = 'Tarea de prueba con campos';
    const CAMPOS = array(
        array('nombre' => 'dias', 'etiqueta' => 'Días', 'tipo' => 'numero', 'defecto' => 0),
        array('nombre' => 'estados', 'etiqueta' => 'Estados', 'tipo' => 'varios', 'opciones' => array('Guardado', 'Sin guardar', 'Procesado')),
        array('nombre' => 'texto', 'etiqueta' => 'Texto', 'tipo' => 'texto', 'defecto' => ''),
    );

    public function __construct(int $idTarea = 0)
    {
    }

    public function execute(): void
    {
        \TPVFox\Test\RegistroDeTareas::anotar(0);
    }
}
