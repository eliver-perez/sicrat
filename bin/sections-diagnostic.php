<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/../app/Support/helpers.php';
loadEnv(__DIR__.'/../.env');
$db=(new App\Core\Database())->getConnection();
// Sólo lectura. La habilitación se deriva de la elección y su organización.
$rows=$db->query("SELECT s.id,HEX(s.uuid) uuid,s.seccion,e.estado,m.municipio,
    GROUP_CONCAT(DISTINCT CONCAT(pe.organizacion,'/',pe.id) ORDER BY pe.organizacion,pe.id) habilitaciones,
    COUNT(DISTINCT pe.organizacion) organizaciones,
    (SELECT COUNT(*) FROM personas p WHERE p.seccion=s.id) personas,
    (SELECT COUNT(*) FROM usuarios_territorios ut WHERE ut.seccion=s.id) responsabilidades
    FROM secciones_electorales s JOIN estados e ON e.id=s.estado JOIN municipios m ON m.id=s.municipio
    LEFT JOIN secciones_procesos sp ON sp.seccion=s.id LEFT JOIN procesos_electorales pe ON pe.id=sp.proceso
    GROUP BY s.id,s.uuid,s.seccion,e.estado,m.municipio ORDER BY e.estado,s.seccion")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as &$row) {
    $row['diagnostico']=$row['habilitaciones']===null ? 'Sin habilitación verificable. Revisar auditoría y referencias antes de resolver.'
        : 'Asociaciones existentes conservadas. Habilitación por organización/elección.';
}
unset($row);
echo json_encode($rows,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
