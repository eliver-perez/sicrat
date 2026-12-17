<?php

declare(strict_types=1);

function insertTestAdministrator(PDO $db, ?string $hash = null): void
{
    $hash ??= password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT, ['cost' => 4]);
    $statement = $db->prepare(
        "INSERT INTO usuarios (id, uuid, usuario, email, nombre, paterno, password_hash, tipo_usuario, f_registro)
         SELECT 1, ?, 'administrador', 'admin@example.test', 'Administración', 'Ficticia', ?, id, NOW()
         FROM usuarios_tipos WHERE codigo = 'superadmin'"
    );
    $statement->execute([random_bytes(16), $hash]);
}
