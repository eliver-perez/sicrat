# Aprovisionamiento seguro de SICRAT

**Fecha** 17 de diciembre de 2026, America/Monterrey.

**Punto de control** Commit `d1c2d1d37c60c09bb9a4e22181b64a7278197e1f`, etiqueta anotada `sicrat-preproduccion-20261217`. [Registro del punto de control](REGISTRO_PUNTO_CONTROL_PREPRODUCCION_SICRAT.md)

## Instalación limpia

El SQL inicial conserva los catálogos de roles y permisos. Se retiraron la fila de la cuenta semilla y su asignación individual de permiso. La instalación comienza con la tabla de cuentas vacía.

Después de importar el SQL y aplicar las migraciones, `php bin/provision-admin.php create` pide confirmar la base y el servidor y captura los datos del primer superadministrador. La contraseña se introduce dos veces con el eco de la terminal desactivado. La CLI usa la política de autenticación, bcrypt con costo 11 y el repositorio de usuarios de SICRAT. La captura exige al menos 16 bytes una vez descontados los espacios de los extremos y admite hasta 72 bytes. Los espacios siguen formando parte de la contraseña guardada.

El rol global se obtiene por código. El bloqueo transaccional de la fila del rol serializa las altas. Dentro de esa transacción se verifica que la tabla de usuarios esté vacía y se asientan el alta y su auditoría. Cualquier cuenta existente, incluso inactiva, cierra el flujo de aprovisionamiento inicial.

## Instalación existente

La actualización usa el esquema de la instancia y conserva sus cuentas. La cuenta del SQL previo puede ser legítima. El responsable de la instancia determina si corresponde rotarla y comprueba su UUID y rol antes de intervenir. `php bin/provision-admin.php rotate UUID_VERIFICADO` exige mantenimiento y la confirmación interactiva del destino y de la cuenta. El procedimiento mantiene bloqueadas las solicitudes y espera el fin del trabajo en curso.

La rotación actualiza el hash conservando el ID, UUID, estado, rol, permisos y relaciones. La misma transacción marca como cerradas las sesiones de la cuenta y deja la auditoría de la intervención. El asiento guarda el origen CLI, el ID intervenido y el número de sesiones revocadas. El servidor rechaza las cookies anteriores desde la rotación. La concesión PWA de un cliente sin conexión puede durar hasta el siguiente contacto con el servidor o su vencimiento, con un máximo vigente de 12 horas. [Procedimiento de despliegue](PROCEDIMIENTO_DESPLIEGUE_PRUEBAS_SICRAT.md)

La cuenta retirada sigue en el antecedente histórico preservado por el punto de control. Para un entorno nuevo se necesita el release con el SQL actualizado. Para un entorno existente, el titular y la vigencia de la cuenta se verifican durante la ventana autorizada.

## Validación local

Las instancias se inicializaron en directorios desechables, con escucha en loopback, y usaron PHP 8.3.36. La instalación histórica reprodujo el SQL del punto de control con datos de identidad y contraseñas sintéticos. Se comprobó el login mediante HTTP con CSRF y cookies, y la CLI desde una pseudoterminal. Las migraciones 001–045 conservan sus archivos originales.

| Comprobación | MySQL 8.0.46 | MariaDB 10.4.21 |
|---|---|---|
| Instalación limpia | SQL y 45 migraciones aplicados. Cero usuarios antes y después. Reejecución sin pendientes. | Igual |
| Credencial privilegiada de origen | Sin cuentas ni permisos individuales en el SQL. HTTP 401 para el identificador histórico en la base limpia. | Igual |
| Primer superadministrador | Alta por CLI con eco desactivado. Hash bcrypt de costo 11. Login HTTP 200 y acceso a administración territorial. | Igual |
| Validación y duplicados | Entrada sin terminal, confirmación incorrecta y segundo intento rechazados. Dos altas concurrentes produjeron un éxito, un rechazo y un asiento de alta. | Igual |
| Actualización desde la migración 015 | 30 migraciones aplicadas. Coinciden las 15 huellas previas, las cuentas y sus hashes, los permisos individuales, las asignaciones a procesos, las referencias de organización y el historial de auditoría y sesiones. | Igual |
| Rotación selectiva | Rechazos fuera de mantenimiento, para una cuenta sin el rol y al repetir la contraseña vigente. La cookie anterior y el acceso con la contraseña sustituida obtuvieron HTTP 401. El nuevo acceso y la otra sesión devolvieron HTTP 200. | Igual |
| Persistencia y trazabilidad | El mismo usuario conservó estado, rol, permisos y relaciones. Una sesión quedó cerrada con las marcas de hora local y UTC. Se registró la intervención de CLI y el cotejo de registros HTTP y salida de terminal resultó libre de las contraseñas del ensayo. | Igual |
| **Comprobaciones de la matriz** | **37 satisfactorias** | **37 satisfactorias** |

| Regresión | MySQL 8.0.46 | MariaDB 10.4.21 |
|---|---:|---:|
| `php tests/integration.php --phase3 --post7` | 2 973 HTTP/BD | 2 973 HTTP/BD |
| `php tests/etapa7-migrations.php` | 35 | 35 |
| `php tests/geography-dedup.php` | 17 | 17 |

Todos los archivos PHP de esta revisión pasaron el lint con PHP 8.3.36. Los servidores de ensayo se detuvieron tras las pruebas.

## Archivos de la revisión

- SQL y CLI. `database/database.sql`, `bin/provision-admin.php` y `app/Services/AdminProvisioningService.php`.
- Pruebas y datos ficticios. `tests/account-fixtures.php`, `tests/integration.php`, `tests/geography-dedup.php`, `tests/phase3-migrations.php`, `tests/phase4-migrations.php`, `tests/phase5-migrations.php`, `tests/phase6-migrations.php`, `tests/phase7-migrations.php`, `tests/post7-migrations.php`, `tests/post7-resume-migrations.php` y `tests/etapa7-migrations.php`.
- Documentación. `PROCEDIMIENTO_DESPLIEGUE_PRUEBAS_SICRAT.md`, `REGISTRO_PUNTO_CONTROL_PREPRODUCCION_SICRAT.md` y este informe.

## Estado para preproducción

Los cambios de aprovisionamiento y el registro quedan pendientes de revisión, sin preparar para commit. El despliegue requiere aprobar los cambios y autorizar la ventana en destino. Si la instalación objetivo ya existe, la persona responsable debe identificar la cuenta histórica y determinar si corresponde rotarla. La validación de infraestructura, respaldo restaurable y demás pendientes del destino sigue el procedimiento de despliegue. [Pendientes de preproducción](PENDIENTES_PREPRODUCCION_SICRAT.md)
