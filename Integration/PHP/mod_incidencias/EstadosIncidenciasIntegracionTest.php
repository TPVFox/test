<?php

/**
 * Los estados de las incidencias con sus nombres: Abierta, En espera y Resuelta. La ventana los propone y los ofrece,
 * y el parche convierte los de antes.
 */

declare(strict_types=1);

namespace TPVFox\Test\Integration\ModIncidencias;

use TPVFox\Test\CasoIntegracion;
use TPVFox\Test\Siembra\Siembra;

final class EstadosIncidenciasIntegracionTest extends CasoIntegracion
{
    private const PARCHE = '/BD/Update/install_update_v0.4.4.159.sql';

    private int $idUsuario;

    /** @var array<string,mixed>|null */
    private ?array $sesionOriginal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->incluirTPVFox('/modulos/mod_incidencias/clases/ClaseIncidencia.php');
        $this->idUsuario = (new Siembra($this->db))->usuarioPorDefecto();
        $this->sesionOriginal = $_SESSION ?? null;
        $_SESSION = ['usuarioTpv' => ['id' => $this->idUsuario, 'nombre' => 'Persona de pruebas']];
    }

    protected function tearDown(): void
    {
        if ($this->sesionOriginal === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sesionOriginal;
        }
        parent::tearDown();
    }

    /**
     * @estado verde
     * @codigo-afectado modulos/mod_incidencias/clases/ClaseIncidencia.php
     *
     * @group defecto
     * @group estados
     * @group bajo
     *
     * @que-ocurre-hoy La ventana de una incidencia nueva propone «No resuelto», y al responder ofrece «No resuelto»,
     *   «Resuelto» y «Pendiente», dos nombres que se confunden.
     * @que-deberia-ocurrir Que proponga «Abierta» y ofrezca «Abierta», «Resuelta» y «En espera».
     * @por-que-ocurre Los nombres de hoy.
     * @como-deberia-funcionar Los tres nombres nuevos, en un solo sitio de la clase.
     */
    public function test_laVentanaProponeYOfreceLosNombresNuevos(): void
    {
        $incidencias = new \ClaseIncidencia($this->db);
        $nueva = $incidencias->abrirDesde('mod_compras', ['dedonde' => 'albaran', 'idReal' => '31'], $this->permisos());
        $respuesta = $incidencias->abrirDesde('mod_incidencia', ['dedonde' => 'incidencia', 'numIncidencia' => '5'], $this->permisos());

        self::assertStringContainsString('<select name="inci_estado" id="inci_estado" disabled><option value=0 selected>Abierta</option>', (string) ($nueva['html'] ?? ''));
        foreach (['<option value=0 selected>Abierta</option>', '<option value=1>Resuelta</option>', '<option value=2>En espera</option>'] as $opcion) {
            self::assertStringContainsString($opcion, (string) ($respuesta['html'] ?? ''));
        }
    }

    /**
     * @estado verde
     * @codigo-afectado BD/Update/install_update_v0.4.4.159.sql
     *
     * @group defecto
     * @group estados
     * @group medio
     *
     * @que-ocurre-hoy Las incidencias guardadas tienen los nombres de hoy.
     * @que-deberia-ocurrir Que el parche los convierta, en las anotaciones y en las cabeceras, y que aplicarlo otra vez
     *   no cambie nada.
     * @por-que-ocurre Los nombres nuevos no existen.
     * @como-deberia-funcionar Una conversión en el parche, que se puede aplicar más de una vez.
     */
    public function test_elParcheConvierteLosEstadosDeHoy(): void
    {
        $numero = 900000 + (int) $this->db->query('SELECT COALESCE(MAX(num_incidencia), 0) FROM modulo_incidencia')->fetch_row()[0];
        $u = $this->idUsuario;
        $ids = [];
        foreach (['No resuelto', 'Pendiente', 'Resuelto'] as $n => $estado) {
            $this->db->query("INSERT INTO modulo_incidencia (num_incidencia, fecha_creacion, id_usuario, dedonde, mensaje, datos, estado) VALUES (" . ($numero + $n) . ", NOW(), $u, 'mod_compras', 'De antes', '{}', '$estado')");
            $ids[] = (int) $this->db->insert_id;
        }

        $this->aplicarParche();
        $this->aplicarParche();

        $anotaciones = $this->db->query('SELECT estado FROM modulo_incidencia WHERE id IN (' . implode(',', $ids) . ') ORDER BY id')->fetch_all();
        $cabeceras = $this->db->query('SELECT estado FROM modulo_incidenciat WHERE id BETWEEN ' . $numero . ' AND ' . ($numero + 2) . ' ORDER BY id')->fetch_all();
        self::assertSame([['Abierta'], ['En espera'], ['Resuelta']], $anotaciones, 'Las anotaciones');
        self::assertSame([['Abierta'], ['En espera'], ['Resuelta']], $cabeceras, 'Las cabeceras');
    }

    /** Los permisos del usuario de pruebas, con crear y responder. */
    private function permisos(): object
    {
        require_once RUTA_TPVFOX . '/clases/ClasePermisos.php';
        foreach (['ListadoIncidencias.php' => 'crear', 'incidencia.php' => 'responder'] as $vista => $accion) {
            $this->db->query("DELETE FROM permisos WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_incidencias' AND vista = '$vista' AND accion = '$accion'");
            $this->db->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES ({$this->idUsuario}, 'mod_incidencias', '$vista', '$accion', 1)");
        }
        // Como un encargado: ve todas y escribe en cualquiera
        $this->db->query("DELETE FROM permisos WHERE idUsuario = {$this->idUsuario} AND modulo = 'mod_incidencias' AND accion = 'VerTodas'");
        $this->db->query("INSERT INTO permisos (idUsuario, modulo, vista, accion, permiso) VALUES ({$this->idUsuario}, 'mod_incidencias', 'ListadoIncidencias.php', 'VerTodas', 1)");

        return new \ClasePermisos(['id' => $this->idUsuario, 'group_id' => 1], $this->db);
    }

    /** Las sentencias del parche que cambian datos, en orden: las de estructura ya están aplicadas. */
    private function aplicarParche(): void
    {
        foreach (preg_split('/;\s*\n/', (string) file_get_contents(RUTA_TPVFOX . self::PARCHE)) as $sentencia) {
            $sentencia = trim((string) preg_replace('/^--.*$/m', '', $sentencia));
            if (preg_match('/^(UPDATE|INSERT)\b/i', $sentencia) === 1) {
                $this->db->query($sentencia);
            }
        }
    }
}
