<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\ScopeRepository;
use App\Services\Common\ApprovalService;
use App\Services\Common\Values;

class SurveyService extends BaseService
{
	protected function entity(): string { return 'encuestas'; }
	private function readPermission(int $process): string
	{
		foreach (['encuestas.ver','encuestas.crear','encuestas.aplicar','encuestas.ver_resultados','encuestas.corregir','encuestas.administrar','encuestas.aprobar'] as $permission) if ($this->context->allowed($permission,$process)) return $permission;
		throw new HttpError('No puedes consultar encuestas.',403);
	}
    public function criteria(array $filters): array
    {
        $process = $this->context->process($filters['process'] ?? null);
        $personCapture = ($filters['capture'] ?? '') === 'identificada';
        [$where,$parameters] = $this->context->predicate('encuestas',$process,$personCapture ? 'encuestas.aplicar' : $this->readPermission($process));
        $active = ($filters['state'] ?? '') === 'active';
        if ($personCapture || $active) {
            $where .= " AND r.estado='publicada'
                AND (r.inicio_utc<=? OR (r.inicio_utc IS NULL AND (r.inicio IS NULL OR r.inicio<=?)))
                AND (r.fin_utc>=? OR (r.fin_utc IS NULL AND (r.fin IS NULL OR r.fin>=?)))";
            $where .= $personCapture ? " AND r.privacidad='identificada'" : " AND r.privacidad<>'historica'";
            $now = OperationalTime::now();
            $wall = OperationalTime::local($now);
            array_push($parameters,$now,$wall,$now,$wall);
        }
        if (!empty($filters['search'])) {
            $where .= ' AND r.encuesta LIKE ?';
            $parameters[] = '%'.Values::text($filters['search'],150).'%';
        }
        if (!empty($filters['state']) && !$active) {
            $where .= ' AND r.estado=?';
            $parameters[] = Catalog::choice($filters['state'],['borrador','validacion','publicada','archivada']);
        }
        $where .= Catalog::period($parameters,$filters,'COALESCE(r.inicio,r.fecha)','COALESCE(r.fin,r.inicio,r.fecha)');
        return [$where,$parameters];
    }

    public function activeCount(): int
    {
        [$where,$args] = $this->criteria(['state'=>'active']);
        return (int)$this->repository->one("SELECT COUNT(DISTINCT r.serie) total FROM encuestas r WHERE $where",$args)['total'];
    }

    public function listing(array $filters): array
    {
        [$where,$parameters] = $this->criteria($filters);
        $ranked = "SELECT r.uuid,r.serie,r.encuesta titulo,r.estado,r.fecha,r.fecha_utc,r.version,r.numero_version,
            r.zona_vigencia,r.inicio_utc,r.fin_utc,
            COALESCE(r.inicio,r.fecha) inicio,COALESCE(r.fin,r.inicio,r.fecha) fin,
            ROW_NUMBER() OVER (PARTITION BY r.serie ORDER BY (r.estado='publicada') DESC,r.numero_version DESC,r.id DESC) orden
            FROM encuestas r WHERE $where";
        $result = $this->repository->page("SELECT uuid,serie,titulo,estado,fecha,fecha_utc,version,numero_version,inicio,fin,zona_vigencia,inicio_utc,fin_utc
            FROM ($ranked) available WHERE orden=1 ORDER BY fecha_utc DESC,fecha DESC,uuid",$parameters,$filters);
        $references = array_column($result['rows'],'serie');
        $counts = [];
        if ($references) {
            $process = $this->context->process($filters['process'] ?? null);
            [$from,$args] = $this->captureCriteria(['proceso'=>$process],[],null,$references);
            $counts = array_column($this->repository->rows("SELECT r.serie,COUNT(*) total $from GROUP BY r.serie",$args),'total','serie');
        }
        foreach ($result['rows'] as &$row) {
            $row['captures'] = $counts[$row['serie']] ?? null;
            unset($row['serie']);
            $row['uuid'] = Values::uuidText($row['uuid']);
            $row = OperationalTime::present($row,['fecha'=>'fecha_utc']);
            $row['inicio_utc'] = OperationalTime::iso($row['inicio_utc']);
            $row['fin_utc'] = OperationalTime::iso($row['fin_utc']);
        }
        return $result;
    }

    public function versions(string $uuid,array $filters): array
    {
        $row = $this->read($uuid);
        $process = (int) $row['proceso'];
        [$scope,$args] = $this->context->predicate('encuestas',$process,$this->readPermission($process));
        $page = $this->repository->page("SELECT r.uuid,r.numero_version,r.estado,r.inicio,r.fin FROM encuestas r
            WHERE r.serie=? AND ($scope) ORDER BY r.numero_version DESC",[$row['serie'],...$args],$filters);
        foreach ($page['rows'] as &$version) $version['uuid'] = Values::uuidText($version['uuid']);
        return $page;
    }

    private function read(string $uuid): array
    {
        $raw = $this->repository->raw('encuestas',$uuid);
        return $this->context->record('encuestas',$uuid,$this->readPermission((int) $raw['proceso']));
    }

    private function objective(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : Values::integer($value,1,1000000000);
    }

	public function create(array $data): array
	{
		return $this->createInZone($data,OperationalTime::zone());
	}

	private function createInZone(array $data,\DateTimeZone $zone): array
	{
		$process=$this->context->process($data['process'] ?? null); $context=$this->context->require('encuestas',$process,'encuestas.crear');
		return $this->repository->transaction(function() use($context,$process,$data,$zone) {
			$window = $this->window($data,zone:$zone);
			$instant = OperationalTime::now();
			$row=$this->newRow('encuestas',['organizacion'=>$context['organization'],'proceso'=>$process,'encuesta'=>Values::text($data['title'] ?? null,150),'descripcion'=>Values::text($data['description'] ?? '',500,true),'creado_por'=>$context['actor'],'fecha'=>OperationalTime::local($instant),'fecha_utc'=>$instant,'estado'=>'borrador','privacidad'=>Catalog::choice($data['privacy'] ?? 'identificada',['identificada','anonima','historica']),
                'objetivo'=>$this->objective($data['objective'] ?? null),...$window,'frecuencia'=>Catalog::choice($data['frequency'] ?? 'unica',['unica','multiple']),'intervalo'=>Values::integer($data['interval'] ?? 1,1,1000),'unidad'=>Catalog::choice($data['unit'] ?? 'dias',['horas','dias','semanas','meses'])],instant:$instant);
			$this->repository->execute('UPDATE encuestas SET serie=id WHERE id=?',[$row['id']]);
			$this->questions((int) $row['id'],$data['questions'] ?? []);
			return ['uuid'=>$row['uuid']];
		});
	}

	private function window(array $data,array $row = [],?\DateTimeZone $zone = null): array
	{
		$new = !$row;
		$neutral = new \DateTimeZone('UTC');
		$zone ??= isset($row['zona_vigencia']) ? new \DateTimeZone($row['zona_vigencia']) : null;
		$start = Catalog::dateTime(array_key_exists('start',$data) ? $data['start'] : ($row['inicio'] ?? null),true,$neutral);
		$end = Catalog::dateTime(array_key_exists('end',$data) ? $data['end'] : ($row['fin'] ?? null),true,$neutral);
		if ($start !== null && $end !== null && $end < $start) throw new \InvalidArgumentException('Periodo inválido.');
		$changes = ['inicio'=>$start,'fin'=>$end];
		$changedStart = $start !== ($row['inicio'] ?? null);
		$changedEnd = $end !== ($row['fin'] ?? null);
		if ($zone === null && ($changedStart || $changedEnd) && ($start === null || $changedStart) && ($end === null || $changedEnd)) {
			$zone = OperationalTime::zone();
		}
		if ($zone !== null) {
			$changes['zona_vigencia'] = $zone->getName();
			if ($new || $changedStart) $changes['inicio_utc'] = $start === null ? null : OperationalTime::utc($start,$zone);
			if ($new || $changedEnd) $changes['fin_utc'] = $end === null ? null : OperationalTime::utc($end,$zone);
		}
		return $changes;
	}
	private function questions(int $survey,mixed $definitions): void
	{
		$definitions=Catalog::list($definitions); $known=[];
		foreach ($definitions as $index=>$question) {
			if (!is_array($question)) throw new \InvalidArgumentException('Pregunta inválida.');
			$code=Values::text($question['key'] ?? 'p'.($index+1),60);
			if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D',$code) || isset($known[$code])) throw new \InvalidArgumentException('Cada pregunta necesita una clave única válida.');
			$type=$this->repository->one('SELECT id,codigo FROM encuestas_preguntas_tipos WHERE codigo=? AND activo=1',[$question['type'] ?? null]) ?? throw new \InvalidArgumentException('Tipo de pregunta inválido.');
			$config=$question['config'] ?? []; if (!is_array($config)) throw new \InvalidArgumentException('Configuración de pregunta inválida.');
			$clean=[];
			if (isset($config['when'])) {
				$when=$config['when'];
				if (!is_array($when) || !isset($known[$when['question'] ?? '']) || !array_key_exists('equals',$when) || !is_scalar($when['equals'])) throw new \InvalidArgumentException('La condición debe referirse a una pregunta anterior y a un valor simple.');
				if (is_string($when['equals'])) Values::text($when['equals'],500,true);
				$clean['when']=['question'=>$when['question'],'equals'=>$when['equals']];
			}
			if (in_array($type['codigo'],['NUMERO','ESCALA'],true)) {
				$min=$config['min'] ?? ($type['codigo']==='ESCALA' ? 1 : -1000000000); $max=$config['max'] ?? ($type['codigo']==='ESCALA' ? 5 : 1000000000);
				if (!is_numeric($min) || !is_numeric($max) || !is_finite((float) $min) || !is_finite((float) $max) || $min>$max || abs((float) $min)>1000000000000 || abs((float) $max)>1000000000000) throw new \InvalidArgumentException('Intervalo de pregunta inválido.');
				$clean['min']=(float) $min; $clean['max']=(float) $max;
			}
			$id=$this->repository->insert('INSERT INTO encuestas_preguntas (encuesta,codigo,pregunta,tipo,obligatorio,orden,configuracion) VALUES (?,?,?,?,?,?,?)',[$survey,$code,Values::text($question['title'] ?? null,500),$type['id'],Values::integer($question['required'] ?? 0,0,1),$index+1,Values::json($clean)]);
			$options=Catalog::list($question['options'] ?? [],50); $values=[];
			if (in_array($type['codigo'],['SELECCION_UNICA','SELECCION_MULTIPLE'],true) && count($options)<2) throw new \InvalidArgumentException('La selección requiere al menos dos opciones.');
			if (!in_array($type['codigo'],['SELECCION_UNICA','SELECCION_MULTIPLE'],true) && $options) throw new \InvalidArgumentException('Este tipo de pregunta no utiliza opciones.');
			foreach ($options as $position=>$option) {
				$label=is_array($option) ? Values::text($option['label'] ?? null,200) : Values::text($option,200);
				$value=is_array($option) ? Values::text($option['value'] ?? (string) ($position+1),100) : (string) ($position+1);
				if (isset($values[$value])) throw new \InvalidArgumentException('Las opciones deben tener valores únicos.'); $values[$value]=true;
				$this->repository->execute('INSERT INTO encuestas_opciones (pregunta,opcion,valor,orden) VALUES (?,?,?,?)',[$id,$label,$value,$position+1]);
			}
			$known[$code]=true;
		}
	}
	public function definition(array $row): array
	{
		$questions=$this->repository->rows('SELECT q.id,q.codigo `key`,q.pregunta title,t.codigo type,q.obligatorio required,q.configuracion config FROM encuestas_preguntas q JOIN encuestas_preguntas_tipos t ON t.id=q.tipo WHERE q.encuesta=? ORDER BY q.orden,q.id LIMIT 101',[$row['id']]);
		if (count($questions)>100) throw new HttpError('La encuesta excede cien preguntas; revisa su definición histórica.',422);
        $options = [];
        foreach ($this->repository->rows('SELECT o.pregunta,o.id,o.opcion label,COALESCE(o.valor,CAST(o.id AS CHAR)) value
            FROM encuestas_opciones o JOIN encuestas_preguntas q ON q.id=o.pregunta WHERE q.encuesta=? ORDER BY o.orden,o.id',[$row['id']]) as $option) {
            $question = $option['pregunta'];
            unset($option['pregunta']);
            $options[$question][] = $option;
        }
        foreach ($questions as &$question) {
            $question['config'] = json_decode($question['config'] ?? '{}',true) ?? [];
            $question['options'] = $options[$question['id']] ?? [];
            if (count($question['options']) > 50) throw new HttpError('La pregunta excede cincuenta opciones.',422);
        }
		return $questions;
	}
	public function detail(string $uuid): array
	{
		$row=$this->read($uuid); $row['questions']=$this->definition($row);
		$row['approval_uuid']=$row['aprobacion'] ? Values::uuidText($this->repository->one('SELECT uuid FROM aprobaciones WHERE id=?',[$row['aprobacion']])['uuid']) : null;
		$process = (int) $row['proceso'];
        $row['actions'] = $this->actions($uuid,['crear','publicar','administrar','aplicar','corregir','ver_resultados']);
        $row['actions']['aplicar'] = $row['actions']['aplicar'] && $this->openForCapture($row) && $row['privacidad'] !== 'historica';
        $row['responses'] = $row['privacidad'] === 'identificada' && $row['estado'] === 'borrador'
            && $this->repository->one('SELECT id FROM encuestas_aplicaciones WHERE encuesta=? LIMIT 1',[$row['id']]) ? 1 : 0;
		$row = OperationalTime::present($row,['fecha'=>'fecha_utc','publicada_en'=>'publicada_utc']);
		foreach (['inicio_utc','fin_utc','archivada_utc'] as $column) $row[$column] = OperationalTime::iso($row[$column]);
		return $row;
	}
	public function update(string $uuid,array $data): void
	{
		$this->repository->transaction(function() use($uuid,$data) {
			$row=$this->context->record('encuestas',$uuid,'encuestas.crear',null,true); $this->context->version($row,$data);
			if ($row['estado']!=='borrador' || $this->repository->one('SELECT id FROM encuestas_aplicaciones WHERE encuesta=? LIMIT 1',[$row['id']])) throw new HttpError('Crea una versión nueva para cambiar una encuesta publicada o con respuestas.',409);
			$this->repository->updateRecord('encuestas',(int) $row['id'],['encuesta'=>Values::text($data['title'] ?? $row['encuesta'],150),'descripcion'=>Values::text($data['description'] ?? $row['descripcion'] ?? '',500,true),'privacidad'=>Catalog::choice($data['privacy'] ?? $row['privacidad'],['identificada','anonima','historica']),
                'objetivo'=>$this->objective(array_key_exists('objective',$data) ? $data['objective'] : $row['objetivo']),...$this->window($data,$row),'frecuencia'=>Catalog::choice($data['frequency'] ?? $row['frecuencia'],['unica','multiple']),'intervalo'=>Values::integer($data['interval'] ?? $row['intervalo'],1,1000),'unidad'=>Catalog::choice($data['unit'] ?? $row['unidad'],['horas','dias','semanas','meses'])]);
			if (isset($data['questions'])) {
				$this->repository->execute('DELETE o FROM encuestas_opciones o JOIN encuestas_preguntas q ON q.id=o.pregunta WHERE q.encuesta=?',[$row['id']]);
				$this->repository->execute('DELETE FROM encuestas_preguntas WHERE encuesta=?',[$row['id']]); $this->questions((int) $row['id'],$data['questions']);
			}
			$this->context->history('encuestas',$row,'editar_version','',null,['version'=>$row['numero_version']]);
		});
	}
	public function administer(string $uuid,array $data): void
	{
		$this->repository->transaction(function() use($uuid,$data) {
			$row=$this->context->record('encuestas',$uuid,'encuestas.administrar',null,true); $this->context->version($row,$data);
			if (!in_array($row['estado'],['publicada','archivada'],true)) throw new HttpError('Administra el periodo después de publicar la encuesta.',409);
			$instant = OperationalTime::now();
			$changes=[...$this->window($data,$row),'estado'=>Catalog::choice($data['state'] ?? $row['estado'],['publicada','archivada'])];
			if ($changes['estado'] !== $row['estado']) $changes['archivada_utc'] = $changes['estado'] === 'archivada' ? $instant : null;
			$this->repository->updateRecord('encuestas',(int) $row['id'],$changes);
            if ($changes['estado'] === 'archivada') (new WorkMap($this->repository,'encuestas'))->publish($row);
            $this->context->history('encuestas',$row,'administrar_periodo','',array_intersect_key($row,$changes),$changes,$instant);
		});
	}
	public function newVersion(string $uuid,array $data): array
	{
		return $this->repository->transaction(function() use($uuid,$data) {
			$row=$this->context->record('encuestas',$uuid,'encuestas.crear');
			$this->repository->raw('encuestas',(int) $row['serie'],true);
			$number=(int) $this->repository->one('SELECT MAX(numero_version) number FROM encuestas WHERE serie=?',[$row['serie']])['number']+1;
			$questions=array_map(static fn($question)=>['key'=>$question['key'],'title'=>$question['title'],'type'=>$question['type'],'required'=>$question['required'],'config'=>$question['config'],'options'=>array_map(static fn($option)=>['label'=>$option['label'],'value'=>$option['value']],$question['options'])],$this->definition($row));
			$zone = $row['zona_vigencia'] === null ? OperationalTime::zone() : new \DateTimeZone($row['zona_vigencia']);
			$created=$this->createInZone(['process'=>$row['proceso'],'title'=>$data['title'] ?? $row['encuesta'],'description'=>$row['descripcion'] ?? '','privacy'=>$data['privacy'] ?? $row['privacidad'],'objective'=>$row['objetivo'],'frequency'=>$row['frecuencia'],'interval'=>$row['intervalo'],'unit'=>$row['unidad'],'start'=>$data['start'] ?? $row['inicio'],'end'=>$data['end'] ?? $row['fin'],'questions'=>$data['questions'] ?? $questions],$zone);
			$this->repository->execute('UPDATE encuestas SET serie=?,numero_version=? WHERE uuid=?',[$row['serie'],$number,Values::binary($created['uuid'])]);
			$this->context->history('encuestas',$row,'nueva_version','',null,['version'=>$number]); return $created;
		});
	}
	public function publish(string $uuid,array $data): array
	{
		return $this->repository->transaction(function() use($uuid,$data) {
			$row=$this->repository->raw('encuestas',$uuid,true); $process=(int) $row['proceso'];
			$direct=$this->context->allowed('encuestas.publicar',$process);
			$row=$this->context->record('encuestas',$uuid,$direct ? 'encuestas.publicar' : 'encuestas.crear');
			$this->context->version($row,$data);
			if ($row['estado']!=='borrador') throw new HttpError('Sólo se publica o solicita aprobación de un borrador.',409);
			if (!$this->definition($row)) throw new \InvalidArgumentException('Agrega al menos una pregunta.');
			if ($direct) {
				$instant = OperationalTime::now();
				$this->repository->updateRecord('encuestas',(int) $row['id'],['estado'=>'publicada','publicada_en'=>OperationalTime::local($instant),'publicada_utc'=>$instant]);
				$this->context->history('encuestas',$row,'publicar','',null,['version'=>$row['numero_version']],$instant); return ['state'=>'publicada'];
			}
			$approver=$this->context->approver('encuestas',$row,'encuestas.aprobar',$data['approver'] ?? null);
			$approval=(new ApprovalService($this->repository))->create((int) $row['organizacion'],$process,'encuestas',(int) $row['id'],$this->context->actor(),[$approver],['version'=>(int) $row['version']+1],['titulo'=>$row['encuesta'],'operacion'=>'Publicar encuesta','version'=>$row['numero_version']]);
			$id=$this->repository->one('SELECT id FROM aprobaciones WHERE uuid=?',[Values::binary($approval)])['id'];
			$this->repository->updateRecord('encuestas',(int) $row['id'],['estado'=>'validacion','aprobacion'=>$id]);
			return ['state'=>'validacion','approval'=>$approval];
		});
	}
	private function normalize(array $questions,mixed $answers,bool $draft): array
	{
		if (!is_array($answers) || count($answers)>100) throw new \InvalidArgumentException('Respuestas inválidas.');
		$known=array_column($questions,'key');
		foreach ($answers as $key=>$value) if (!in_array($key,$known,true)) throw new \InvalidArgumentException('La respuesta contiene una pregunta ajena a esta versión.');
		$clean=[];
		foreach ($questions as $question) {
			$key=$question['key']; $value=$answers[$key] ?? null; $when=$question['config']['when'] ?? null;
			if ($when!==null) {
				$previous=$clean[$when['question']] ?? null; $expected=$when['equals'];
				$expected=is_bool($expected) ? (int) $expected : $expected;
				$previous=is_bool($previous) ? (int) $previous : $previous;
				$visible=is_array($previous) ? in_array((string) $expected,$previous,true) : (is_scalar($previous) && (string) $previous===(string) $expected);
				if (!$visible) { if ($value!==null && $value!=='' && $value!==[]) throw new \InvalidArgumentException('No respondas preguntas que no aplican a esta respuesta.'); continue; }
			}
			if ($value===null || $value==='' || $value===[]) { if (!$draft && (int) $question['required']) throw new \InvalidArgumentException('Falta responder: '.$question['title']); continue; }
			$options=array_column($question['options'],'value');
			$value=match($question['type']) {
				'TEXTO'=>Values::text($value,500), 'TEXTO_LARGO'=>Values::text($value,4000),
				'FECHA'=>Values::date($value), 'SI_NO'=>(bool) Values::integer($value,0,1),
				'SELECCION_UNICA'=>Catalog::choice($value,$options),
				'SELECCION_MULTIPLE'=>$this->selection($value,$options),
				'NUMERO','ESCALA'=>$this->number($value,$question),
				default=>throw new \InvalidArgumentException('Tipo de pregunta no soportado.'),
			};
			$clean[$key]=$value;
		}
		return $clean;
	}
	private function selection(mixed $values,array $allowed): array
	{
		$values=Catalog::list($values,50); $clean=[]; foreach ($values as $value) $clean[]=Catalog::choice($value,$allowed); return array_values(array_unique($clean));
	}
	private function number(mixed $value,array $question): int|float
	{
		if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value) || !is_finite((float) $value) || $value<($question['config']['min'] ?? -1000000000) || $value>($question['config']['max'] ?? 1000000000) || ($question['type']==='ESCALA' && floor((float) $value)!=(float) $value)) throw new \InvalidArgumentException('Valor numérico fuera del intervalo.');
		return $question['type']==='ESCALA' ? (int) $value : (float) $value;
	}
    private function openForCapture(array $row,?string $instant = null): bool
    {
        $instant ??= OperationalTime::now();
        $wall = OperationalTime::local($instant);
        return $row['estado'] === 'publicada'
            && ($row['inicio_utc'] !== null ? $row['inicio_utc'] <= $instant : ($row['inicio'] === null || $row['inicio'] <= $wall))
            && ($row['fin_utc'] !== null ? $row['fin_utc'] >= $instant : ($row['fin'] === null || $row['fin'] >= $wall));
    }

    private function anonymousAnswer(string $uuid,array $data,?\DateTimeInterface $reference = null): array
    {
        if (!empty($data['person']) || !empty($data['response']) || !empty($data['draft'])) {
            throw new \InvalidArgumentException('La encuesta anónima admite únicamente envíos completos sin datos personales.');
        }
        $submission = Values::binary($data['submission'] ?? null);
        return $this->repository->transaction(function() use ($uuid,$data,$submission,$reference) {
            $row = $this->context->record('encuestas',$uuid,'encuestas.aplicar',null,true);
            $receipt = substr(hash('sha256',$row['uuid'].$submission,true),0,16);
            if ($row['privacidad'] !== 'anonima') throw new HttpError('La modalidad cambió. Vuelve a abrir la encuesta.',409);
            if ($this->repository->one('SELECT 1 FROM encuestas_envios_anonimos WHERE encuesta=? AND comprobante=?',[$row['id'],$receipt])) return ['state'=>'enviada'];
            $instant = OperationalTime::now($reference);
            if (!$this->openForCapture($row,$instant)) throw new HttpError('La encuesta está fuera de su periodo de aplicación.',409);
            $questions = $this->definition($row);
            $answers = $this->normalize($questions,$data['answers'] ?? [],false);
            $zone = isset($row['zona_vigencia']) ? new \DateTimeZone($row['zona_vigencia']) : OperationalTime::zone();
            // Sin persona, cuenta, historial individual ni instante. El mes permite publicar cohortes disjuntas.
            $this->repository->insert('INSERT INTO encuestas_envios_anonimos (encuesta,comprobante,mes,respuestas) VALUES (?,?,?,?)',
                [$row['id'],$receipt,OperationalTime::localIn($instant,$zone,'Y-m-01'),Values::json($answers)]);
            return ['state'=>'enviada'];
        });
    }

	public function answer(string $uuid,array $data,?\DateTimeInterface $reference = null): array
	{
		$survey=$this->context->record('encuestas',$uuid,'encuestas.aplicar');
        if ($survey['privacidad'] === 'anonima') return $this->anonymousAnswer($uuid,$data,$reference);
        if ($survey['privacidad'] !== 'identificada') throw new HttpError('Crea una versión con una modalidad de privacidad definida.',409);
		$subject=$this->context->person($data['person'] ?? null,'encuestas.aplicar',(int) $survey['proceso']);
		return (new \App\Services\Common\OperationLock($this->repository))->run('encuesta-respuesta:'.$survey['serie'].':'.$subject['id'],fn()=>$this->repository->transaction(function() use($uuid,$data,$reference) {
			$row=$this->context->record('encuestas',$uuid,'encuestas.aplicar'); $process=(int) $row['proceso'];
			$person=$this->context->person($data['person'] ?? null,'encuestas.aplicar',$process);
			// El lock común por serie/persona serializa capturistas; el recurso usa bloqueo compartido.
			$this->repository->one('SELECT id FROM personas WHERE id=? FOR UPDATE',[$person['id']]);
			$row=$this->repository->one('SELECT * FROM encuestas WHERE id=? LOCK IN SHARE MODE',[$row['id']]);
			$instant = OperationalTime::now($reference);
			if (!$this->openForCapture($row,$instant)) throw new HttpError('La encuesta no está publicada dentro de su periodo de aplicación.',409);
			$mode=Catalog::choice($data['mode'] ?? 'asistida',['autocaptura','asistida','observacion']);
			if ($mode==='autocaptura' && (int) ($this->repository->one('SELECT persona FROM usuarios WHERE id=?',[$this->context->actor()])['persona'] ?? 0)!==(int) $person['id']) throw new HttpError('La autocaptura corresponde únicamente a tu persona vinculada.',403);
			$draft=Values::integer($data['draft'] ?? 0,0,1)===1; $questions=$this->definition($row); $answers=$this->normalize($questions,$data['answers'] ?? [],$draft);
			$application=null;
			if (($data['response'] ?? '')!=='') {
				$application=$this->repository->one('SELECT * FROM encuestas_aplicaciones WHERE uuid=? AND encuesta=? FOR UPDATE',[Values::binary($data['response']),$row['id']]) ?? throw new HttpError('Borrador no disponible.',404);
				if ($application['estado']!=='borrador' || (int) ($application['persona_encuestada'] ?? $this->repository->one('SELECT persona FROM personas_procesos WHERE id=?',[$application['persona_proceso']])['persona'] ?? 0)!==(int) $person['id'] || (int) ($application['capturado_por'] ?? $application['aplicado_por'])!==$this->context->actor() || $application['modalidad']!==$mode) throw new HttpError('No puedes modificar ese borrador.',403);
			}
			if (!$draft) {
				$last=$this->repository->one("SELECT a.enviada_en,a.envio_utc FROM encuestas_aplicaciones a WHERE a.encuesta IN (SELECT id FROM encuestas WHERE serie=?) AND a.persona_encuestada=? AND a.estado='enviada' ORDER BY a.envio_utc IS NULL,a.envio_utc DESC,a.enviada_en DESC,a.id DESC LIMIT 1",[$row['serie'],$person['id']]);
				if ($last && !$this->allowsRepeat($row,$last,$instant)) throw new HttpError('Esta persona ya respondió; aún no corresponde una nueva aplicación.',409);
			}
			$reference=$application ? Values::uuidText($application['uuid']) : Values::uuid();
			$local = OperationalTime::local($instant);
			if (!$application) $id=$this->repository->insert('INSERT INTO encuestas_aplicaciones (uuid,encuesta,persona_proceso,aplicado_por,persona_encuestada,capturado_por,modalidad,estado,f_aplicacion,enviada_en,captura_utc,envio_utc) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[Values::binary($reference),$row['id'],$person['participation'],$this->context->actor(),$person['id'],$this->context->actor(),$mode,$draft ? 'borrador' : 'enviada',$local,$draft ? null : $local,$instant,$draft ? null : $instant]);
			else {
				$id=(int) $application['id'];
				$this->repository->execute('DELETE FROM encuestas_respuestas WHERE aplicacion=?',[$id]);
				$this->repository->execute('UPDATE encuestas_aplicaciones SET estado=?,enviada_en=?,envio_utc=?,revision=revision+1 WHERE id=?',[$draft ? 'borrador' : 'enviada',$draft ? null : $local,$draft ? null : $instant,$id]);
			}
			$this->storeAnswers($id,$questions,$answers);
			$this->context->history('encuestas',$row,$draft ? 'guardar_borrador' : 'aplicar','',null,['modalidad'=>$mode,'preguntas'=>count($answers)],$instant);
			return ['uuid'=>$reference,'state'=>$draft ? 'borrador' : 'enviada'];
		}));
	}

	private function allowsRepeat(array $row,array $last,string $instant): bool
	{
		if ($row['frecuencia'] === 'unica' || ($last['envio_utc'] === null && $last['enviada_en'] === null)) return false;
		$interval = (int) $row['intervalo'];
		$canonical = $last['envio_utc'] !== null;
		$zone = $row['zona_vigencia'] === null ? OperationalTime::zone() : new \DateTimeZone($row['zona_vigencia']);
		if ($canonical && $row['unidad'] === 'horas') {
			$next = OperationalTime::fromUtc($last['envio_utc'])->modify("+$interval hours");
			return OperationalTime::now($next) <= $instant;
		}
		$previous = $canonical ? OperationalTime::localIn($last['envio_utc'],$zone) : $last['enviada_en'];
		// Para valores heredados, calcular en la cuadrícula civil y conservar el reloj histórico de comparación.
		$civil = OperationalTime::fromUtc($previous);
		$next = match ($row['unidad']) {
			'dias' => $civil->modify("+$interval days")->format(OperationalTime::SQL),
			'semanas' => $civil->modify("+$interval weeks")->format(OperationalTime::SQL),
			'meses' => TaskService::occurrence($civil->format('Y-m-d'),$interval,['frequency'=>'mensual','every'=>1]).$civil->format(' H:i:s'),
			default => $civil->modify("+$interval hours")->format(OperationalTime::SQL),
		};
		return $canonical ? OperationalTime::now(OperationalTime::programmed($next,$zone,true)) <= $instant
			: $next <= OperationalTime::legacyLocal($instant);
	}
	private function storeAnswers(int $application,array $questions,array $answers): void
	{
		foreach ($questions as $question) if (array_key_exists($question['key'],$answers)) $this->repository->execute('INSERT INTO encuestas_respuestas (aplicacion,pregunta,respuesta) VALUES (?,?,?)',[$application,$question['id'],Values::json($answers[$question['key']])]);
	}
	private function storedAnswers(int $application): array
	{
		$answers=[];
		foreach ($this->repository->rows('SELECT q.codigo,t.codigo tipo,r.respuesta,COALESCE(o.valor,CAST(o.id AS CHAR)) opcion_valor FROM encuestas_respuestas r JOIN encuestas_preguntas q ON q.id=r.pregunta JOIN encuestas_preguntas_tipos t ON t.id=q.tipo LEFT JOIN encuestas_opciones o ON o.id=r.opcion WHERE r.aplicacion=? ORDER BY r.id',[$application]) as $answer) {
			$value=$answer['opcion_valor'] ?? (json_validate($answer['respuesta'] ?? '') ? json_decode($answer['respuesta'],true) : $answer['respuesta']);
			if ($answer['tipo']==='SELECCION_MULTIPLE') $answers[$answer['codigo']]=array_values(array_unique([...($answers[$answer['codigo']] ?? []),...(is_array($value) ? $value : [$value])]));
			else $answers[$answer['codigo']]=$value;
		}
		return $answers;
	}
    private function captureCriteria(array $row,array $filters,?int $actor = null,array $series = []): array
    {
        $process = (int) $row['proceso'];
        $actor ??= $this->context->actor();
        $parameters = [];
        $where = "r.privacidad='identificada'";
        if ($series) {
            $where .= ' AND r.serie IN ('.implode(',',array_fill(0,count($series),'?')).')';
            $parameters = $series;
        } else {
            $where .= ' AND r.serie=?';
            $parameters[] = $row['serie'];
            if (($filters['version'] ?? '') !== 'all') {
                $where .= ' AND r.uuid=?';
                $parameters[] = Values::binary(empty($filters['version']) ? $row['uuid'] : $filters['version']);
            }
        }
        $access = [];
        foreach (['encuestas.aplicar','encuestas.corregir'] as $permission) {
            if (!$this->context->allowed($permission,$process,$actor)) continue;
            [$records,$recordArgs] = $this->context->predicate('encuestas',$process,$permission,$actor);
            [$people,$peopleArgs] = (new ScopeRepository($this->repository->connection()))->predicate($permission,$process,'p',$actor);
            $own = $permission === 'encuestas.aplicar' ? ' AND COALESCE(a.capturado_por,a.aplicado_por)=?' : '';
            $access[$permission] = "($records AND ($people)$own)";
            array_push($parameters,...$recordArgs,...$peopleArgs);
            if ($own !== '') $parameters[] = $actor;
        }
        $where .= ' AND ('.($access ? implode(' OR ',$access) : '1=0').')';
        if (!empty($filters['search'])) {
            $where .= " AND CONCAT_WS(' ',p.nombre,p.paterno,p.materno) LIKE ?";
            $parameters[] = '%'.Values::text($filters['search'],150).'%';
        }
        if (!empty($filters['recorder'])) {
            $where .= ' AND u.uuid=?';
            $parameters[] = Values::binary($filters['recorder']);
        }
        $where .= Catalog::instantPeriod($parameters,$filters,'a.captura_utc','a.f_aplicacion');
        return ["FROM encuestas_aplicaciones a JOIN encuestas r ON r.id=a.encuesta
            JOIN personas_procesos pp ON pp.id=a.persona_proceso AND pp.proceso=r.proceso
            JOIN personas p ON p.id=COALESCE(a.persona_encuestada,pp.persona) AND p.organizacion=r.organizacion
            LEFT JOIN usuarios u ON u.id=COALESCE(a.capturado_por,a.aplicado_por) WHERE $where",$parameters];
    }

    public function response(string $uuid,string $response): array
    {
        $row = $this->read($uuid);
        [$from,$parameters] = $this->captureCriteria($row,[]);
        $application = $this->repository->one("SELECT a.*,p.uuid person_uuid,CONCAT_WS(' ',p.nombre,p.paterno,p.materno) person_name
            $from AND a.uuid=?",[...$parameters,Values::binary($response)]) ?? throw new HttpError('Respuesta no disponible.',404);
        $evidence = [];
        if ($this->context->allowed('archivos.ver',(int) $row['proceso'])) {
            try {
                $this->authorizeEvidence((int) $application['id'],(int) $row['organizacion'],(int) $row['proceso'],$this->context->actor(),'archivos.ver',false);
                $evidence = $this->repository->page("SELECT uuid,nombre_original name FROM archivos
                    WHERE entidad='encuestas_aplicaciones' AND entidad_id=? AND estado='activo' ORDER BY id DESC",[$application['id']])['rows'];
                foreach ($evidence as &$file) $file['uuid'] = Values::uuidText($file['uuid']);
            } catch (HttpError) {}
        }
        return ['uuid'=>$response,'evidence'=>$evidence,'survey'=>$row['encuesta'],'version'=>$row['numero_version'],
            'date'=>OperationalTime::local($application['captura_utc'],$application['f_aplicacion']),
            'utc'=>OperationalTime::iso($application['captura_utc']),'envio_utc'=>OperationalTime::iso($application['envio_utc']),
            'person'=>Values::uuidText($application['person_uuid']),'person_name'=>$application['person_name'],
            'state'=>$application['estado'],'mode'=>$application['modalidad'],'revision'=>$application['revision'],
            'questions'=>$this->definition($row),'answers'=>$this->storedAnswers((int) $application['id'])];
    }

    public function authorizeEvidence(int $id,int $organization,?int $process,int $actor,?string $permission,bool $write): void
    {
        $row = $this->repository->one('SELECT r.*,a.estado captura_estado,COALESCE(a.capturado_por,a.aplicado_por) autor
            FROM encuestas_aplicaciones a JOIN encuestas r ON r.id=a.encuesta WHERE a.id=?',[$id]);
        if (!$row || $row['privacidad'] !== 'identificada' || (int) $row['organizacion'] !== $organization || (int) $row['proceso'] !== $process) {
            throw new HttpError('Evidencia no disponible.',404);
        }
        $row['uuid'] = Values::uuidText($row['uuid']);
        [$from,$params] = $this->captureCriteria($row,[],$actor);
        $application = $this->repository->one("SELECT p.id persona $from AND a.id=?",[...$params,$id]);
        if (!$application) throw new HttpError('Evidencia no disponible.',404);
        if ($write && ((int) $row['autor'] !== $actor || $row['captura_estado'] !== 'borrador' || !$this->openForCapture($row))) {
            throw new HttpError('Sólo el capturista puede adjuntar evidencias a su borrador abierto.',409);
        }
        if ($write) $this->context->person((int) $application['persona'],'encuestas.aplicar',$process,false,$actor);
        if ($permission !== null) {
            $this->context->record('encuestas',$row['uuid'],$permission,$actor,false,$process);
            $this->context->person((int) $application['persona'],$permission,$process,false,$actor);
        }
    }

    public function history(string $uuid,array $filters): array
    {
        $row = $this->read($uuid);
        $restricted = $row['privacidad'] !== 'identificada' ? " AND h.accion NOT IN ('guardar_borrador','aplicar','corregir_respuesta')" : '';
        $page = $this->repository->page("SELECT h.accion,h.nota,h.fecha,h.fecha_utc,u.nombre usuario FROM operaciones_historial h
            JOIN usuarios u ON u.id=h.usuario WHERE h.entidad='encuestas' AND h.registro=? $restricted ORDER BY h.id DESC",[$row['id']],$filters);
        foreach ($page['rows'] as &$entry) $entry = OperationalTime::present($entry,['fecha'=>'fecha_utc']);
        return $page;
    }

    public function files(string $uuid,array $filters): array
    {
        if ($this->read($uuid)['privacidad'] !== 'identificada') throw new HttpError('Evidencias no disponibles.',404);
        return parent::files($uuid,$filters);
    }

    public function applications(string $uuid,array $filters): array
    {
        $row = $this->read($uuid);
        if ($row['privacidad'] !== 'identificada') return ['rows'=>[],'pagination'=>\App\Core\Pagination::response([],25,0),'indicators'=>null,'recorders'=>[]];
        [$from,$parameters] = $this->captureCriteria($row,$filters);
        $indicators = $this->repository->one("SELECT COUNT(*) total,COALESCE(SUM(a.estado='enviada'),0) completed,
            COALESCE(SUM(a.estado='borrador'),0) drafts,COUNT(DISTINCT p.id) people $from",$parameters);
        $page = ['rows'=>[],'pagination'=>\App\Core\Pagination::response([],25,0)];
        if ($row['privacidad'] === 'identificada') {
            $recorders = $this->repository->rows("SELECT DISTINCT u.uuid,u.nombre $from AND u.uuid IS NOT NULL ORDER BY u.nombre,u.uuid LIMIT 100",$parameters);
            foreach ($recorders as &$recorder) $recorder['uuid'] = Values::uuidText($recorder['uuid']);
            if (!empty($filters['state'])) {
                $from .= ' AND a.estado=?';
                $parameters[] = Catalog::choice($filters['state'],['borrador','enviada']);
            }
            $page = $this->repository->page("SELECT a.uuid,a.estado,a.modalidad,a.f_aplicacion,a.captura_utc,a.enviada_en,a.envio_utc,a.revision,
                r.uuid version_uuid,r.numero_version,u.nombre capturista_nombre,
                CONCAT_WS(' ',p.nombre,p.paterno,p.materno) persona_nombre,
                COALESCE(a.capturado_por,a.aplicado_por)=".(int) $this->context->actor()." es_propia,
                r.estado encuesta_estado
                $from ORDER BY a.id DESC",$parameters,$filters);
            foreach ($page['rows'] as &$application) {
                $application['uuid'] = Values::uuidText($application['uuid']);
                $application['version_uuid'] = Values::uuidText($application['version_uuid']);
                $application = OperationalTime::present($application,['f_aplicacion'=>'captura_utc','enviada_en'=>'envio_utc']);
            }
        }
        return [...$page,'indicators'=>$row['privacidad'] === 'identificada' ? array_map('intval',$indicators) : null,
            'recorders'=>$recorders ?? []];
    }

	public function correct(string $uuid,string $response,array $data): void
	{
		$this->repository->transaction(function() use($uuid,$response,$data) {
			$row=$this->context->record('encuestas',$uuid,'encuestas.corregir');
			$application=$this->repository->one("SELECT * FROM encuestas_aplicaciones WHERE uuid=? AND encuesta=? AND estado='enviada' FOR UPDATE",[Values::binary($response),$row['id']]) ?? throw new HttpError('Respuesta enviada no disponible.',404);
			if ($row['privacidad'] !== 'identificada') throw new HttpError('Respuesta no disponible.',404);
            $person = $application['persona_encuestada'] ?? $this->repository->one('SELECT persona FROM personas_procesos WHERE id=? AND proceso=?',[$application['persona_proceso'],$row['proceso']])['persona'] ?? 0;
            $this->context->person((int) $person,'encuestas.corregir',(int) $row['proceso'],false);
			if (isset($data['revision']) && Values::integer($data['revision'])!==(int) $application['revision']) throw new HttpError('La respuesta cambió; vuelve a consultarla.',409);
			$questions=$this->definition($row); $answers=$this->normalize($questions,$data['answers'] ?? [],false); $before=$this->storedAnswers((int) $application['id']); $reason=Values::text($data['reason'] ?? null,500);
			$instant = OperationalTime::now();
			$this->repository->execute('INSERT INTO encuestas_correcciones (aplicacion,usuario,motivo,antes,despues,fecha,fecha_utc) VALUES (?,?,?,?,?,?,?)',[$application['id'],$this->context->actor(),$reason,Values::json($before),Values::json($answers),OperationalTime::local($instant),$instant]);
			$this->repository->execute('DELETE FROM encuestas_respuestas WHERE aplicacion=?',[$application['id']]); $this->storeAnswers((int) $application['id'],$questions,$answers);
			$this->repository->execute('UPDATE encuestas_aplicaciones SET revision=revision+1 WHERE id=?',[$application['id']]);
			// Los valores permanecen en el historial privado; la auditoría universal registra referencia y revisión.
			$this->context->history('encuestas',$row,'corregir_respuesta',$reason,['revision'=>$application['revision']],['revision'=>(int) $application['revision']+1,'respuesta'=>$response],$instant);
		});
	}
    public function results(string $uuid,array $filters = [],?string $exportPermission = null): array
    {
        return (new SurveyResults($this->repository))->read($uuid,$filters,$exportPermission);
    }

    public function release(string $uuid,array $data): void
    {
        $this->repository->transaction(function() use ($uuid,$data) {
            $row = $this->context->record('encuestas',$uuid,'encuestas.administrar',null,true);
            $this->context->version($row,$data);
            $this->context->record('encuestas',$uuid,'encuestas.ver_resultados');
            if (!in_array($row['estado'],['publicada','archivada'],true)) throw new HttpError('Publica la encuesta antes de publicar resultados.',409);
            if (!(new SurveyResults($this->repository))->publish($row)) return;
            $this->context->history('encuestas',$row,'publicar_resultados');
        });
    }
}
