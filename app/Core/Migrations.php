<?php

declare(strict_types=1);

namespace App\Core;

use App\Services\Operations\OperationalTime;
use PDO;
use RuntimeException;

class Migrations
{
    public function __construct(private PDO $db) {}

    public function columnExists(string $table, string $column): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $statement->execute([$table, $column]);
        return (bool) $statement->fetchColumn();
    }

    public function indexExists(string $table, string $index): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
        $statement->execute([$table, $index]);
        return (bool) $statement->fetchColumn();
    }

    public function run(?string $through = null): array
    {
        // DDL hace commit implícito en ambos motores: cada migración admite reanudar pasos parciales.
        if (!(int) $this->db->query("SELECT GET_LOCK(CONCAT(DATABASE(), ':migrations'), 10)")->fetchColumn()) {
            throw new RuntimeException('Otra ejecución de migraciones está activa.');
        }
        try {
            $this->db->exec('CREATE TABLE IF NOT EXISTS esquema_migraciones (nombre VARCHAR(190) PRIMARY KEY, checksum CHAR(64) NOT NULL, aplicada_en DATETIME NOT NULL) ENGINE=InnoDB');
            $files = glob(dirname(__DIR__, 2) . '/database/migrations/*.php');
            sort($files);
            if ($through !== null && !in_array($through,array_map('basename',$files),true)) {
                throw new RuntimeException('Límite de migración desconocido: '.$through);
            }
            $applied = [];
            $observed = [];
            $hasUtc = $this->columnExists('esquema_migraciones','aplicada_utc');
            foreach ($files as $file) {
                $name = basename($file);
                if ($through !== null && strcmp($name,$through)>0) break;
                $checksum = hash_file('sha256', $file);
                $statement = $this->db->prepare('SELECT checksum FROM esquema_migraciones WHERE nombre = ?');
                $statement->execute([$name]);
                $previous = $statement->fetchColumn();
                if ($previous !== false) {
                    if ($previous !== $checksum) throw new RuntimeException('Una migración aplicada fue modificada: ' . $name);
                    continue;
                }
                $this->applyFile($file);
                $instant = OperationalTime::now();
                if (!$hasUtc && $name === '20261216_045_instantes_migraciones.php') {
                    $hasUtc = true;
                    // Sólo se recuperan los instantes observados en esta misma ejecución.
                    $update = $this->db->prepare('UPDATE esquema_migraciones SET aplicada_utc=? WHERE nombre=?');
                    foreach ($observed as $appliedName => $appliedAt) $update->execute([$appliedAt,$appliedName]);
                }
                $local = OperationalTime::local($instant);
                if ($hasUtc) {
                    $statement = $this->db->prepare('INSERT INTO esquema_migraciones (nombre,checksum,aplicada_en,aplicada_utc) VALUES (?,?,?,?)');
                    $statement->execute([$name,$checksum,$local,$instant]);
                } else {
                    $statement = $this->db->prepare('INSERT INTO esquema_migraciones (nombre,checksum,aplicada_en) VALUES (?,?,?)');
                    $statement->execute([$name,$checksum,$local]);
                    $observed[$name] = $instant;
                }
                $applied[] = $name;
            }
            return $applied;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':migrations'))");
        }
    }

    public function applyFile(string $file): void
    {
        $migration = require $file;
        if (!in_array(basename($file),[
            '20261012_007_finanzas_inventario.php',
            '20261013_008_jornada_resultados.php',
            '20261013_009_revision_post_fase7.php',
        ],true)) {
            $migration($this->db,$this);
            return;
        }
        // Estas migraciones consumen las claves de INFORMATION_SCHEMA en minúsculas.
        // MySQL puede devolver sus nombres en mayúsculas al reanudar un esquema parcial.
        $original = $this->db->getAttribute(PDO::ATTR_CASE);
        try {
            $this->db->setAttribute(PDO::ATTR_CASE,PDO::CASE_LOWER);
            $migration($this->db,$this);
        } finally {
            $this->db->setAttribute(PDO::ATTR_CASE,$original);
        }
    }
}
