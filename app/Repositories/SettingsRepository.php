<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

class SettingsRepository
{
    public function __construct(private PDO $db) {}

    public function getGlobalById(string $id): ?array
    {
        $statement = $this->db->prepare('SELECT valor,tipo FROM ajustes_globales WHERE clave=?');
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function getById(string $id, int $organization): ?array
    {
        return null;
    }
}
