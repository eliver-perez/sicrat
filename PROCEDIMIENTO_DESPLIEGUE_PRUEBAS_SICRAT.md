# Actualización futura de pruebas.sicrat.com

Aplicar sólo después de aprobar el cierre local de Etapa 7B y obtener la autorización de despliegue. La arquitectura prevista es Ubuntu 24.04, Nginx, PHP 8.3-FPM y MySQL 8. Los nombres de los servicios, la ruta de release, el socket FPM, el pool y la identidad de ejecución se determinan durante la inspección del entorno objetivo. Los ensayos de Etapa 7B usan bases desechables en loopback. [Estado del cierre](INFORME_ETAPA7B_SICRAT.md)

## Preparación de la ventana

1. Identificar el release instalado con `git rev-parse HEAD`, `git status --short` y el directorio raíz de Nginx. Registrar el release nuevo y revisar su diff. Consultar `esquema_migraciones` y comparar SHA-256 con los archivos de ambos releases. Identificar cualquier cambio local antes de transferir archivos.
2. Revisar `nginx -T` con los permisos del operador, los servicios reales mediante `systemctl list-unit-files`, la configuración del pool y el PHP de CLI y FPM. Tomar nota de la configuración efectiva sin copiar sus valores sensibles al reporte. Confirmar que Nginx publica `public/`, conserva query strings al resolver rutas y pasa las rutas API y los medios protegidos a PHP. La implementación local de referencia está en `tests/nginx-local.php`. Validar `nginx -t` y la configuración del binario FPM instalado antes de recargar.
3. Preparar el release en un directorio separado. Instalar con `composer install --no-dev --prefer-dist --optimize-autoloader` a partir de `composer.lock`. Ejecutar `composer check-platform-reqs --no-dev` con el intérprete PHP 8.3. Verificar PDO MySQL, Sodium, GD con WebP, EXIF, ZIP, cURL, DOM, XMLReader y mbstring, y los clientes de MySQL para respaldo. Verificar HEIC por separado si ese formato se habilita.
4. Configurar `APP_URL`, `APP_ENV`, `APP_DEBUG=false`, `APP_TIMEZONE`, la conexión MySQL, los directorios privados y el indicador `SICRAT_MAINTENANCE_FILE`. Conservar el valor de las claves requeridas para leer el material cifrado y las copias existentes. Guardar las claves de aplicación, proveedores, cifrado de respaldos y DB en el mecanismo privado de administración de secretos, con acceso de recuperación probado. Verificar propietario y grupos del pool, CLI y workers. El release y las copias son de acceso restringido. Sólo PHP y trabajos autorizados requieren escritura en almacenamiento, temporales y respaldos. Mantener los paquetes de cartografía y el directorio de sesiones fuera del webroot.
5. Activar mantenimiento en el enrutamiento público y mediante el archivo configurado. Pausar el scheduler y esperar el fin de los workers en ejecución. Registrar trabajos pendientes y su estado. Generar un respaldo completo con los mecanismos de Servicios. Conservar también el release anterior, configuración de infraestructura y los paquetes originales identificados en su manifiesto. Exportar su inventario y SHA-256 a un destino separado y verificar una restauración en otra base del mismo motor. Registrar el ID del respaldo, su hash, el motor y las comprobaciones antes de iniciar DDL.
6. Comprobar que la base configurada es la de pruebas. Seguir el flujo de instalación limpia o actualización de la sección siguiente. Comparar recuentos, IDs y relaciones representativos, en particular movimientos, saldos, archivos y versiones territoriales.
7. Mantener la zona de sesión SQL anterior. Revisar los trabajos pendientes y vencimientos heredados antes de liberar los workers. Las migraciones 027–045 incorporan referencias UTC anulables, índices y anclajes de zona para nuevas programaciones de Eventos, Tareas y Encuestas. Reanudar web, workers y scheduler desde la misma compilación tras verificar sus huellas y completar las migraciones. [Política temporal](POLITICA_TEMPORAL_SICRAT.md)

## Cuenta de superadministración inicial

### Instalación limpia

1. Importar `database/database.sql` una vez en la base vacía con el cliente del motor. Ejecutar `php database/preflight.php` y comprobar que el contador `usuarios` es cero.
2. Ejecutar `php database/migrate.php` con la configuración del release. Repetirlo para confirmar que quedan cero migraciones pendientes y ejecutar de nuevo el preflight. Confirmar que `usuarios` sigue en cero. El SQL base crea el catálogo de roles y permisos para SICRAT.
3. Mantener restringido el acceso web y ejecutar `php bin/provision-admin.php create` desde una terminal interactiva y privada con Bash y `stty` disponibles. Confirmar el destino impreso, introducir usuario, nombre y correo, y capturar dos veces una contraseña única generada en el gestor de secretos. La CLI oculta la captura y admite hasta 72 bytes, con un mínimo de 16 al descontar los espacios de los extremos. Usar una terminal sin grabación de entrada y guardar la contraseña sólo en el gestor autorizado. Registrar el UUID devuelto y la ventana de aprovisionamiento.
4. Abrir acceso por el canal restringido y comprobar en HTTPS que la cuenta inicia sesión y puede acceder a una operación de administración global. Conservar ese resultado con el preflight. La CLI de alta inicial requiere que la tabla de cuentas esté vacía.

### Actualización de una instalación existente

1. Partir de la base existente y su respaldo verificado. Ejecutar `php database/preflight.php` y `php database/migrate.php` con la configuración del release. Verificar las huellas de las migraciones y repetir para comprobar que queda al día. Comparar los IDs y UUID de cuentas, roles y asociaciones con la línea base de la ventana.
2. Si hay indicios de que se instaló la cuenta semilla, confirmar con la persona responsable de la instancia su UUID, rol, titularidad y autorización para la rotación. Usar una consulta de lectura por UUID mediante un cliente autorizado. Comparar con el inventario privado de la instalación y mantener los valores de identidad y credenciales en sus canales autorizados.

   ```sql
   SELECT HEX(u.uuid) AS uuid_hex, u.id, t.codigo AS rol, u.activo
   FROM usuarios AS u
   JOIN usuarios_tipos AS t ON t.id = u.tipo_usuario
   WHERE u.uuid = UNHEX(REPLACE('UUID_VERIFICADO', '-', ''));
   ```

3. Cuando corresponda rotarla, mantener el archivo de mantenimiento activo en el entorno que comparten web y CLI. Bloquear el tráfico externo y esperar a que terminen las solicitudes en curso, los workers y el scheduler. Ejecutar `php bin/provision-admin.php rotate UUID_VERIFICADO` desde una terminal privada. Confirmar el destino y el UUID solicitados. Introducir dos veces una nueva contraseña única del gestor autorizado. La sustitución del hash, el cierre de las sesiones anteriores de esa cuenta y el asiento de auditoría se confirman en una sola transacción.
4. Registrar el UUID de la cuenta, las sesiones revocadas y la referencia de la ventana. Comparar estado, roles, permisos, relaciones e historial con la línea base. Con acceso restringido, comprobar primero que una cookie previa ya no abre la sesión y que la contraseña sustituida es rechazada. Verificar luego el inicio de sesión con la nueva contraseña. El cierre se hace efectivo en el servidor desde la rotación. Una instalación PWA desconectada conserva su concesión local hasta el siguiente contacto con el servidor o su vencimiento, con un máximo vigente de 12 horas.
5. Si falla una comprobación, mantener restringido el acceso e investigar desde el respaldo verificado. Si se restaura una copia anterior a la rotación, repetir la rotación antes de habilitar el acceso.

## Cartografía y activos

1. Transferir paquetes por el canal privado de infraestructura y comparar la huella de cada manifiesto con [el inventario](INVENTARIO_CARTOGRAFIA_SICRAT.md). Validar los originales y archivos derivados con `php bin/geometries.php validate DIRECTORIO`. Ejecutar `dry-run` y revisar las correspondencias locales antes de `import`, conservando catálogos y claves oficiales.
2. Activar las versiones INEGI autorizadas por entidad. Publicar histórico electoral sólo mediante `publish-history` y confirmar que el contexto vigente no lo usa como cartografía vigente. Verificar inventario, mapa por municipio y disponibilidad real de las divisiones. Si hay referencias a la versión heredada de Tamaulipas, conservarla junto con los nuevos paquetes.
3. Construir `php bin/build-pwa.php` y registrar el hash y la versión de `public/pwa-assets.js`. Publicar el código y activos del mismo release. Verificar HTTPS, alcance raíz, MIME JavaScript del Service Worker, revalidación del script y manifiesto, y `Cache-Control: no-store` en contenido privado. Confirmar la actualización desde el release anterior y el manejo de un formulario abierto. Revisar tema claro y oscuro, vistas móviles y el comportamiento de una sesión revocada al reconectar.
4. Seleccionar el release preparado siguiendo el método de la instalación. Validar configuraciones y recargar solamente las unidades identificadas que lo requieran. Comprobar login, contexto, permisos, escritura autorizada con CSRF, consulta protegida de archivos, indicadores y exportación. Usar los resultados esperados de la matriz de validación.

## Comprobación temporal local previa a una publicación

Ejecutar la matriz de [cierre temporal](CIERRE_TEMPORAL_ETAPA7B.md) en MySQL 8 y MariaDB con bases y perfiles de Chrome desechables. Conservar las huellas del esquema y la convención de zona de la sesión SQL. Cotejar con `APP_TIMEZONE` y una zona distinta en Chrome las fechas efectivas, el corte de una exportación y la marca de generación que informa Servicios.

Guardar el resultado de las pruebas y la huella de la compilación PWA junto al registro del release propuesto. Las restauraciones de ensayo usan esquemas independientes. Verificar acceso HTTP, archivos y referencias cartográficas antes de considerar completada la comprobación local.

## Workers y scheduler

| Proceso | Comando de inicio propuesto | Verificación |
|---|---|---|
| Scheduler | `php bin/scheduler.php` cada minuto, con exclusión del lanzador | Vencimientos, programación idempotente de mantenimiento y respaldos, tareas recurrentes, avisos de Jornada y alertas de recursos |
| Worker general | `php bin/worker.php --max=20 --seconds=55` cada minuto, con exclusión por instancia | Profundidad y antigüedad de la cola, códigos de salida y transiciones |
| Cola pesada, si la carga lo justifica | `php bin/worker.php --type=exportacion --max=5 --seconds=55` o ejecutar por tipo observado | Prueba previa de tiempo por trabajo y límites de concurrencia |
| Ensayo puntual | `php bin/worker.php --once --type=exportacion` | Un trabajo ficticio, descarga autorizada, cierre y registro |

Los nombres en el registro son `exportacion`, `eventos_importacion`, `notificacion`, `mensaje_notificar`, `geocodificacion`, `respaldo`, `verificar_respaldo`, `restauracion`, `mantenimiento`, `tarea_recurrente`, `recursos_alertas` y `jornada_resumen`. Conservar el mismo release, PHP, configuración y permisos en web y procesos. En Ubuntu, una unidad y temporizador de systemd del operador o cron con `flock` son opciones de ejecución local. `--seconds` limita cuándo se toma otro trabajo. El límite de ejecución del servicio debe admitir el trabajo pesado que ya inició. La cola combina lease, bloqueo de conexión y contador de intentos. El abandono se recupera al vencer el lease y perderse la conexión propietaria. Consultar Trabajos antes de reintentar y revisar logs por identificador y tipo. Supervisar también inventario de paquetes, espacio de copias, fecha de la última copia restaurada y antigüedad del trabajo más antiguo.

## Recuperación

Detener escrituras, workers y scheduler. Preservar evidencia y el estado parcial del incidente. Si se detuvo una migración aditiva, revisar las columnas e índices y el registro de huellas. El DDL del motor puede confirmar cambios parciales. Reanudar sólo tras identificar la causa o restaurar primero en una base independiente verificada. Adoptar conjuntamente release, configuración, activos, BD y archivos compatibles. `bin/restore.php` exige mantenimiento y los parámetros `--backup`, `--prior`, `--actor` y la confirmación de la aplicación para una restauración activa. El flujo de destino independiente de Servicios permite ensayar antes. Comparar permisos y saldos, verificar SHA-256 de archivos y originales, y contrastar las versiones territoriales recuperadas con el inventario. Reiniciar servicios tras validar la integridad y seguir el procedimiento de salida de mantenimiento aprobado.
