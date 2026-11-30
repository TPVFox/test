<?php

/**
 * Un documento de una incidencia que ya no está en la base se nombra así y sin enlace: con el año nuevo los
 * identificadores vuelven a empezar, y el suyo llevaría a otro documento.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class DocumentoQueYaNoEstaIncidenciasIntegracionTest extends CasoIntegracion
{
    private Siembra $siembra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->siembra = new Siembra($this->db);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group medio
     *
     * @que-ocurre-hoy Un documento que ya no está sale como «Albarán de proveedor nº 31», con su enlace: tras el
     *   reinicio del año, ese identificador es otro albarán.
     * @que-deberia-ocurrir «Albarán de proveedor que ya no está (id 31)», sin enlace; uno que está, con su número y su
     *   enlace.
     * @por-que-ocurre Sin el documento, el nombre se compone con su identificador.
     * @como-deberia-funcionar Decir que no está y no enlazarlo.
     */
    public function test_unDocumentoQueYaNoEstaSeDiceYNoSeEnlaza(): void
    {
        $noEsta = 1 + (int) $this->db->query('SELECT COALESCE(MAX(id), 0) FROM albprot')->fetch_row()[0];
        $albaran = $this->siembra->entradaProveedor($this->siembra->articulo('Kiwi ' . bin2hex(random_bytes(3))), 1, '2026-11-30');
        $incidencias = new \ClaseIncidencia($this->db);

        self::assertSame(['nombre' => 'Albarán de proveedor que ya no está (id ' . ($noEsta + 1) . ')', 'enlace' => null], $incidencias->nombreDocumento('mod_compras', 'albaran', $noEsta + 1));
        self::assertSame('modulos/mod_compras/albaran.php?id=' . $albaran, $incidencias->nombreDocumento('mod_compras', 'albaran', $albaran)['enlace']);
    }

    /**
     * @estado rojo
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group documentos
     * @group bajo
     *
     * @que-ocurre-hoy La ficha de un proveedor que ya no está sale como «Proveedor nº N», con su enlace.
     * @que-deberia-ocurrir «Proveedor que ya no está (id N)», sin enlace.
     * @por-que-ocurre Sin el documento, el nombre se compone con su identificador.
     * @como-deberia-funcionar Decir que no está y no enlazarlo.
     */
    public function test_unaFichaQueYaNoEstaSeDiceYNoSeEnlaza(): void
    {
        $noEsta = 1 + (int) $this->db->query('SELECT COALESCE(MAX(idProveedor), 0) FROM proveedores')->fetch_row()[0];

        self::assertSame(['nombre' => 'Proveedor que ya no está (id ' . $noEsta . ')', 'enlace' => null], (new \ClaseIncidencia($this->db))->nombreDocumento('mod_proveedores', 'proveedor', $noEsta));
    }
}
