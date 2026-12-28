<?php

declare(strict_types=1);

namespace App\Services\Structure;

use App\Core\HttpError;
use App\Repositories\StructureRepository;

/** La proyección de coordinación se utiliza para consultas, nunca para conceder acceso. */
final class SharedCoordination
{
    public function __construct(private StructureRepository $db) {}

    public static function reach(array $ancestors = []): string
    {
        // MySQL puede materializar un UNION antes de filtrar. Acotar las dos ramas
        // evita recorrer el cierre de otras organizaciones al abrir una ficha.
        $ids = implode(',',array_map('intval',$ancestors));
        $primary = $ids!=='' ? "r.ancestro IN ($ids) AND " : '';
        $shared = $ids!=='' ? " WHERE ancestro IN ($ids)" : '';
        return "(SELECT r.ancestro,r.descendiente,r.profundidad FROM estructura_relaciones r
            WHERE $primary NOT EXISTS (SELECT 1 FROM estructura_alcance_compartido s
                WHERE s.ancestro=r.ancestro AND s.descendiente=r.descendiente)
            UNION ALL SELECT ancestro,descendiente,profundidad FROM estructura_alcance_compartido$shared)";
    }

    public function validate(int $container): void
    {
        $invalid = $this->db->rows("SELECT 1 FROM estructura_coordinadores c
            JOIN estructura e ON e.id=c.integrante JOIN estructura boss ON boss.id=c.superior
            JOIN estructuras_procesos pe ON pe.estructura=e.contenedor AND pe.activo=1
            LEFT JOIN estructura_integrantes_procesos ep ON ep.integrante=e.id AND ep.proceso=pe.proceso AND ep.activo=1
            LEFT JOIN estructura_integrantes_procesos bp ON bp.integrante=boss.id AND bp.proceso=pe.proceso AND bp.activo=1
            LEFT JOIN niveles_organizacionales n ON n.id=ep.nivel AND n.activo=1
            LEFT JOIN niveles_organizacionales b ON b.id=bp.nivel AND b.activo=1
            WHERE e.contenedor=? AND (e.nodo_padre IS NULL OR e.nodo_padre=boss.id OR e.activo=0 OR boss.activo=0
                OR e.contenedor<>boss.contenedor OR n.id IS NULL OR b.id IS NULL OR n.varios_superiores=0
                OR b.puede_reclutar=0 OR b.orden>n.orden OR (b.orden=n.orden AND b.permite_mismo_nivel=0)) LIMIT 1",[$container]);
        if ($invalid) {
            throw new HttpError('Abre el organigrama para resolver los superiores adicionales. Cada integrante necesita un superior principal distinto y niveles compatibles en todas las elecciones asociadas.',409);
        }
    }

    public function rebuild(int $container): void
    {
        $this->db->execute('DELETE FROM estructura_alcance_compartido WHERE contenedor=?',[$container]);
        $links = $this->db->rows('SELECT c.* FROM estructura_coordinadores c JOIN estructura e ON e.id=c.integrante WHERE e.contenedor=?',[$container]);
        if (!$links) return;

        // Sólo los superiores adicionales y sus ancestros pueden ganar alcance.
        $children = $parents = $affected = [];
        foreach ($this->db->rows('SELECT id,nodo_padre FROM estructura WHERE contenedor=? AND activo=1',[$container]) as $member) {
            if ($member['nodo_padre'] === null) continue;
            $children[$member['nodo_padre']][$member['id']] = false;
            $parents[$member['id']][] = $member['nodo_padre'];
        }
        foreach ($links as $link) {
            $children[$link['superior']][$link['integrante']] = true;
            $parents[$link['integrante']][] = $link['superior'];
            $affected[$link['superior']] = true;
        }
        $queue = array_keys($affected);
        for ($i=0; $i<count($queue); $i++) {
            foreach ($parents[$queue[$i]] ?? [] as $parent) {
                if (isset($affected[$parent])) continue;
                $affected[$parent] = true;
                $queue[] = $parent;
            }
        }
        // Dos estados por nodo distinguen la ruta principal y cualquier recorrido
        // con un enlace adicional. Sólo se persiste el segundo, con la distancia mínima.
        $batch = [];
        foreach ($queue as $root) {
            $depth = [[$root=>0],[]];
            $pending = [[$root,0]];
            for ($i=0; $i<count($pending); $i++) {
                [$node,$via] = $pending[$i];
                foreach ($children[$node] ?? [] as $child=>$additional) {
                    if ($child==$root) throw new HttpError('La coordinación produciría un ciclo. Revisa los superiores del equipo.',409);
                    $kind = (int)($via || $additional);
                    if (isset($depth[$kind][$child])) continue;
                    $depth[$kind][$child] = $depth[$via][$node]+1;
                    $pending[] = [$child,$kind];
                }
            }
            foreach ($depth[1] as $child=>$distance) {
                $batch[] = [$container,$root,$child,min($distance,$depth[0][$child] ?? $distance)];
                if (count($batch)===500) {
                    $this->insert($batch);
                    $batch = [];
                }
            }
        }
        if ($batch) $this->insert($batch);
    }

    private function insert(array $rows): void
    {
        $places = implode(',',array_fill(0,count($rows),'(?,?,?,?)'));
        $this->db->execute("INSERT INTO estructura_alcance_compartido (contenedor,ancestro,descendiente,profundidad)
            VALUES $places",array_merge(...$rows));
    }
}
