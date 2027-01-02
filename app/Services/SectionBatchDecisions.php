<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\{Auth,HttpError};
use App\Repositories\CommonRepository;
use App\Services\Common\{AuditService,Values};
use App\Services\Operations\OperationalTime;

final class SectionBatchDecisions
{
    private array $key;
    public function __construct(private CommonRepository $db,array $input,?array $rows,int $process,int $version)
    {
        $operation=$input['operation'] ?? '';
        if ($operation!=='' && (!is_string($operation) || !preg_match('/^[a-f0-9-]{36}$/D',$operation))) throw new HttpError('Operación inválida.',422);
        $criteria=$input['criteria'] ?? [];ksort($criteria);
        foreach ($criteria as &$codes) {if (is_array($codes)) sort($codes);}unset($codes);
        $context=hash('sha256',serialize([$input['method'],$input['state'],$version,$input['all'] ?? false,$criteria,$rows]));
        $this->key=[$operation,$context,$process,Auth::id(),$version];
    }

    public static function provisionalValues(array $item,?array $old): ?array
    {
        if (empty($item['section']) || !empty($item['ambiguous'])) return null;
        $values=['municipality'=>!empty($item['municipality']) && !empty($item['stateName']) ? (int)$item['municipality'] : null,
            'local'=>isset($item['local']) && ctype_digit($item['local']) ? (int)$item['local'] : null,
            'federal'=>isset($item['federal']) && ctype_digit($item['federal']) ? (int)$item['federal'] : null];
        foreach (['local','federal'] as $key) {
            if (array_key_exists('operative'.ucfirst($key),$item)) $values[$key]=$item['operative'.ucfirst($key)];
            if ($values[$key]!==null && ($values[$key]<1 || $values[$key]>32767)) $values[$key]=null;
        }
        return SectionEquivalences::physicalConflict($old,$values) ? null : $values;
    }

    public function listing(): array
    {
        if (!$this->key[0]) return [];
        return array_column($this->db->rows('SELECT * FROM secciones_altas_decisiones WHERE operacion=? AND contexto=? AND proceso=? AND usuario=? AND version=?',$this->key),null,'area');
    }

    public function save(array $input,array $item,array $record,?array $old,int $organization,string $signature): array
    {
        if (!$this->key[0]) throw new HttpError('Falta identificar esta operación de alta.',422);
        if (($input['preview'] ?? '')!==$signature) throw new HttpError('Cambió la vista previa. Actualízala antes de decidir.',409);
        if (($input['acknowledged'] ?? false)!==true) throw new HttpError('Confirma la decisión.',422);
        $decision=$input['decision'] ?? '';
        if (!in_array($decision,['discard','provisional','revert'],true) || $record['status']==='registered' || !empty($old['activo'])) throw new HttpError('Decisión no disponible para esta sección.',422);
        if ($decision==='provisional' && ($record['status']!=='review' || self::provisionalValues($item,$old)===null ||
            array_intersect($record['causes'],['file_mismatch','municipality_state','ambiguous']))) throw new HttpError('Hay conflictos que impiden un registro provisional seguro. Puedes descartar esta sección.',422);
        $reason=Values::text($input['justification'] ?? '',1000,true);
        $before=$this->listing()[$item['id']] ?? null;
        if ($decision==='revert' && !$before) return ['message'=>'La decisión ya estaba revertida.'];
        if ($before && $before['decision']===$decision && $before['justificacion']===$reason) return ['message'=>'La decisión ya estaba guardada.'];
        $instant=OperationalTime::now();
        if ($decision==='revert') $this->db->execute('DELETE FROM secciones_altas_decisiones WHERE operacion=? AND contexto=? AND proceso=? AND usuario=? AND version=? AND area=?',[...$this->key,$item['id']]);
        else $this->db->execute('INSERT INTO secciones_altas_decisiones(operacion,contexto,proceso,usuario,version,area,decision,justificacion,fecha_utc)
            VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE decision=VALUES(decision),justificacion=VALUES(justificacion),fecha_utc=VALUES(fecha_utc)',
            [...$this->key,$item['id'],$decision,$reason,$instant]);
        (new AuditService($this->db))->record($organization,$this->key[2],'decision_alta_seccion','secciones_altas_decisiones',(int)$item['id'],
            before:$before,after:['decision'=>$decision,'section'=>$item['code']],information:['operation'=>$this->key[0],'context'=>$this->key[1],'edition_id'=>$this->key[4],'justification'=>$reason],instant:$instant);
        return ['message'=>'Decisión guardada y auditada.'];
    }
}
