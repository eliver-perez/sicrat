<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Core\Auth;
use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;

/** Personal, general notes: ownership is mandatory, including for Super Administrators. */
final class Notes
{
    private int $actor;
    public function __construct(private CommonRepository $repository) { $this->actor=Auth::id() ?? throw new HttpError('No autenticado.',401); }
    private function present(array $row): array
    {
        $row['uuid']=Values::uuidText($row['uuid']);
        foreach (['creada','modificada','recordatorio'] as $field) $row[$field]=OperationalTime::iso($row[$field]);
        $row['realizada']=(bool)$row['realizada']; $row['fijada']=(bool)$row['fijada'];
        return $row;
    }
    public function listing(int $offset=0): array
    {
        $offset=Values::integer($offset,0,100000);
        $rows=$this->repository->rows('SELECT uuid,texto,recordatorio,realizada,fijada,creada,modificada FROM dashboard_notas WHERE usuario=? ORDER BY realizada,fijada DESC,recordatorio IS NULL,recordatorio,id DESC LIMIT 51 OFFSET '.$offset,[$this->actor]);
        return ['rows'=>array_map($this->present(...),array_slice($rows,0,50)),'more'=>count($rows)>50];
    }
    public function get(string $uuid): array
    {
        $row=$this->repository->one('SELECT uuid,texto,recordatorio,realizada,fijada,creada,modificada FROM dashboard_notas WHERE uuid=? AND usuario=?',[Values::binary($uuid),$this->actor]) ?? throw new HttpError('Nota no disponible.',404);
        return $this->present($row);
    }
    public function save(?string $uuid,array $data): array
    {
        $text=Values::text($data['texto'] ?? null,1000);
        $civil = array_key_exists('recordatorio_local',$data);
        $reminder = $data[$civil ? 'recordatorio_local' : 'recordatorio'] ?? null;
        if ($reminder === '') $reminder = null;
        if ($reminder !== null && $civil) {
            if (!is_string($reminder) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$reminder)) {
                throw new \InvalidArgumentException('Recordatorio inválido.');
            }
            $reminder = OperationalTime::utc(str_replace('T',' ',$reminder).':00');
        } elseif ($reminder !== null) {
            if (!is_string($reminder)) throw new \InvalidArgumentException('Recordatorio inválido.');
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$reminder,new \DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d\TH:i:s\Z')!==$reminder) throw new \InvalidArgumentException('Recordatorio inválido.');
            $reminder=$date->format('Y-m-d H:i:s');
        }
        $done=Values::integer($data['realizada'] ?? 0,0,1); $pinned=Values::integer($data['fijada'] ?? 0,0,1);
        $instant=OperationalTime::now();
        if ($uuid===null) {
            $uuid=Values::uuid();
            $this->repository->execute('INSERT INTO dashboard_notas (uuid,usuario,texto,recordatorio,realizada,fijada,creada,modificada) VALUES (?,?,?,?,?,?,?,?)',[Values::binary($uuid),$this->actor,$text,$reminder,$done,$pinned,$instant,$instant]);
        } else {
            $this->get($uuid);
            $this->repository->execute('UPDATE dashboard_notas SET texto=?,recordatorio=?,realizada=?,fijada=?,modificada=? WHERE uuid=? AND usuario=?',[$text,$reminder,$done,$pinned,$instant,Values::binary($uuid),$this->actor]);
        }
        return $this->get($uuid);
    }
    public function delete(string $uuid): void
    {
        if (!$this->repository->execute('DELETE FROM dashboard_notas WHERE uuid=? AND usuario=?',[Values::binary($uuid),$this->actor])) throw new HttpError('Nota no disponible.',404);
    }
}
