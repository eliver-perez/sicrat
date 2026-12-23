# Pruebas de SICRAT

No requiere dependencias de desarrollo ni un framework de pruebas.

Desde la raíz del proyecto:

```sh
php tests/run.php
node tests/frontend.js
php tests/integration.php
node tests/phase2-frontend.js
php tests/integration.php --phase2
```

`run.php` comprueba autorización, CSRF, contraseñas, entradas, paginación y respuestas seguras. La excepción técnica que aparece en stderr es intencional: verifica que el detalle se registra internamente y no llega al JSON.

`frontend.js` ejecuta los scripts reales con adaptadores pequeños de DOM/jQuery para comprobar presentación de datos, paginación y envío de CSRF. No sustituye una prueba visual en navegador.

`integration.php` necesita las credenciales locales de `.env`, permisos para crear una base de pruebas y PHP con PDO MySQL y cURL. Crea un nombre aleatorio `sicrat_phase1_test_<12 caracteres hexadecimales>`, importa el SQL original en esa base, prepara datos previos, aplica las migraciones y verifica que se conserven. Prepara dos organizaciones y cuentas ficticias. El servidor PHP hijo recibe exclusivamente esa base y una URL local. El router de pruebas rechaza cualquier otro nombre de base.

Las operaciones de alta, contraseña, expiración, revocación y el fallo de tabla provocado pertenecen únicamente a esa base desechable. El bloque `finally` termina el servidor y elimina exclusivamente esa base. No modifica la base indicada originalmente en `DB_DATABASE`, los archivos SQL ni servicios existentes.

Logs, cookies y sesiones de prueba permanecen en un directorio temporal privado indicado al terminar. Si el proceso se mata sin ejecutar `finally`, revisar ese nombre de base y ese directorio antes de limpiar; no aplicar borrados por patrón amplio.

La opción `--phase2` ejecuta primero toda la regresión de Fase 1 y después las pruebas nuevas de cuentas multielección, contextos, roles, personas, códigos y colisiones, participación, configuración, coincidencias, importaciones CSV/XLSX y decisiones. Utiliza más de mil filas, lotes de hasta cien y dos procesos PHP con conexiones distintas para verificar altas concurrentes estrictas. `identity-writer.php` rechaza bases que no cumplan el patrón desechable y solo se utiliza desde esa prueba.

`phase2-frontend.js` comprueba los scripts reales de ficha, advertencias, selector y revisión mediante adaptadores DOM/jQuery. No sustituye la validación visual en navegador.

Requisitos adicionales de lectura XLSX: OpenSpout instalado por `composer install` y extensiones DOM, fileinfo, filter, libxml, XMLReader y ZIP. No se añaden dependencias de desarrollo. Resultados actuales documentados en FASE2.md.


## Fase 3

```sh
node tests/phase3-frontend.js
php tests/phase3-migrations.php
php tests/integration.php --phase3
php tests/integration.php --phase3 --browser
```

`--phase3` ejecuta completas las Fases 1 y 2 antes de verificar identidad uno a uno, estructuras de personas, proyecciones por elección, jerarquía, cierre transitivo, bajas, transferencias, aprobaciones, clonación completa, independencia, módulos, alcances y promociones. Dos procesos separados prueban incorporaciones y vinculación de cuentas concurrentes; `structure-writer.php` exige el mismo patrón de base desechable. Nunca usa la base local real para estas escrituras.

`phase3-migrations.php` crea otra base desechable y prepara un estado post-Fase 2 con datos históricos. Comprueba conflictos de cuentas, falta de persona, ciclos, preservación de IDs/campos/referencias, reejecución y restricción de una ubicación activa por persona/elección. El ensayo elimina su base en `finally`.

`phase3-frontend.js` verifica texto seguro, selección de elecciones, controles según permisos, paginación, JSON, CSRF y bloqueo de peticiones a otro origen.

`--browser` utiliza el Chrome ya instalado en macOS y el WebSocket integrado de Node 22; no instala dependencias. Inicia un perfil temporal, usa exclusivamente las credenciales ficticias y el servidor desechable de esta suite, verifica las pantallas/modal/búsqueda/configuración y registra excepciones JavaScript. Cierra Chrome y deja capturas PNG en el directorio temporal para inspección. Es una prueba adicional local; no es requisito del código de producción. Ejecutar la suite sin esa opción donde Chrome no esté disponible.

## Fase 4

```sh
node tests/phase4-frontend.js
php tests/phase4-migrations.php
php tests/integration.php --phase4
php tests/integration.php --phase4 --browser
```

`--phase4` ejecuta completas las Fases 1–3. Añade auditoría sanitizada y filtros, aprobación simple/secuencial, snapshot, cancelación/caducidad, cargas multipart reales, JPEG con EXIF, WebP/miniatura, media con permiso/alcance/CSRF, notificaciones internas, consentimiento por canal y proveedores falsos. Nunca envía correo ni WhatsApp reales.

Dos procesos `queue-writer.php`, que rechaza bases fuera del patrón desechable, verifican concurrencia y caída tras el claim. También se prueban lease vivo, recuperación, backoff, agotamiento, idempotencia, cancelación y reintento administrativo. Las exportaciones generan PDF/XLSX/CSV/ZIP reales sobre más de mil personas, con protección de fórmulas y autorización al descargar.

Los backups se escriben en un directorio privado del ensayo. Se utilizan el cliente/dumper MySQL/MariaDB instalado (configurables con `MYSQL_CLIENT_BINARY`/`MYSQL_DUMP_BINARY`), credenciales temporales 0600 y otra base aleatoria para restauraciones. Se comprueban full, incrementales consecutivos, cambios/eliminaciones, daño interno/externo, dependencia faltante, retención/protección, espacio insuficiente, mutex y cifrado Sodium. La base y los directorios reales de SICRAT no se restauran ni se borran.

`phase4-migrations.php` prepara datos históricos y conflictos antes del DDL, conserva sus campos/IDs y comprueba reejecución. GD con WebP, EXIF, ZIP, cURL, Sodium y las bibliotecas Composer del proyecto cubren los casos reales. No se instalan paquetes del sistema.

Con `--browser` se conservan los casos de Fase 3 y se añaden auditoría, notificaciones, exportaciones, trabajos, respaldos, upload/miniatura y aislamiento visual del cliente. La captura adicional es `phase4-services.png`. Los resultados y procedimientos operativos están en `FASE4.md`.


## Revisión UX/UI de Fases 1–4

```sh
node tests/ux-frontend.js
php tests/integration.php --phase4 --browser --ux
```

`--ux` conserva la regresión completa anterior. Añade verificaciones HTTP de nombres, opciones paginadas de auditoría, aislamiento y origen de permisos. Recorre Dashboard, Organizaciones, Procesos, Secciones, Casillas, Personas, Usuarios, Estructura, Configuración, Servicios, Perfil y Autenticación en Chrome. Comprueba anchos de 1600/1280/820/390 px, selector en header, cambio real de elección, grid 3/2/1, tabs y navegación restringida, foco/teclado, modales y ausencia de errores JavaScript.

Prueba guardado de módulos con un fallo de conexión simulado y reintento, creación de rol, upload y revisión de CSV (sin confirmar esa importación). Todo se ejecuta exclusivamente sobre la base desechable. El diálogo de restauración se inspecciona con datos descriptivos ficticios, sin confirmar o ejecutar restauraciones desde Chrome; la suite Fase 4 conserva sus ensayos reales sobre destinos desechables.

Capturas `ux-*.png`, hojas de contacto y `ux-captures.json` quedan en el directorio temporal privado. No se incorporan imágenes de datos al repositorio, dependencias de navegador ni bibliotecas UI. Detalle y resultados en `UX_UI_FASES_1_4.md`.


## Fase 6 — Finanzas e inventario

```sh
node tests/phase6-frontend.js
php tests/phase6-migrations.php
php tests/integration.php --phase6 --browser
```

`--phase6` incluye toda la regresión de Fases 1–5 y UX. Añade presupuestos y revisiones, compromisos, pagos separados/parciales/reversiones, autorización por usuario/rol/permiso con snapshot y orden, anticipos, apoyos, reembolsos, ingresos, aportaciones, donaciones, transferencias, inventario, valoración, mínimos y módulos deshabilitados. Prueba los servicios comunes mediante archivos privados reales, MIME, PDF/XLSX/CSV, permisos revocados, scheduler/worker e idempotencia de avisos. No envía comunicaciones externas.

`resources-writer.php` exige el mismo patrón desechable de base y usa conexiones independientes para pagos, presupuestos, comprobaciones, stock, folios y autorización simultánea con edición. Una colisión preparada en la segunda mitad de transferencia comprueba rollback; otra conexión consume inventario después de abrir un snapshot para comprobar lectura actual al aprobar una merma.

Chrome recorre Finanzas e Inventario a 1440/820/390 px, comprueba header/selector, tabs, filtros, formularios, modales y desbordamiento. Registra un gasto, pago y anticipo, comprueba rechazo por saldo, selecciona roles por nombre, resuelve una autorización con la cuenta asignada y consulta historial con el módulo deshabilitado. Conserva `phase6-*.png` en el directorio privado de la ejecución. `--phase6-browser-only` permite aislar el navegador nuevo para diagnóstico; la validación final utiliza la suite completa.

`phase6-migrations.php` prepara estado post-Fase 5 y datos históricos, comprueba tablas coincidentes incompatibles, FKs/UUID únicos faltantes, integridad de contexto, preservación completa y reejecución. Los resultados, respaldo de la base local y límites del entorno objetivo figuran en `FASE6.md`.

## Fase 7 — Jornada Electoral y resultados

```sh
node tests/feedback-frontend.js
php tests/phase7-unit.php
php tests/phase7-migrations.php
php tests/integration.php --phase7 --browser
```

`--phase7` incluye completas las Fases 1–6 y UX. Verifica configuración, catálogos sin combinaciones automáticas, casillas físicas reutilizadas, asignaciones múltiples, ambas políticas iniciales, hora de captura, votos enteros estrictos, fotografías privadas, versiones inmutables, correcciones, decisiones obsoletas, cierre/reapertura, concentrados sin doble conteo, filtros, permisos y módulos. Genera los nueve informes en PDF/XLSX/CSV mediante servicios existentes. Los avisos externos usan exclusivamente un proveedor falso; no se envía correo ni WhatsApp real.

`jornada-writer.php` exige una base desechable con el patrón de la suite. Varios procesos con conexiones independientes y barrera READY/GO prueban primeras capturas, validaciones, propuestas rivales, captura/corrección, correcciones pendientes y validadas, cierre, retiro de asignación, borrado de fotografía e idempotencia simultánea. Comprueba el único puntero vigente y la conservación de cada versión.

`phase7-migrations.php` prepara estado post-Fase 6, tablas parciales, datos históricos y conflictos de columnas/FKs/unicidad/contextos/votos. Comprueba preservación y reejecución. `phase7-unit.php` no requiere BD: valida votos tipados y horarios IANA, incluidos intervalos inexistentes o ambiguos por cambios de horario.

Chrome conserva toda la regresión anterior y añade Jornada a 1600/820/390 px: configuración protegida y preview, asignaciones, captura real, comparación de versiones, imagen privada, gráficos, filtros, nueve reportes, confirmación de cierre/reapertura y feedback de cola. Verifica Super Administrador/administrador de elección, tarjetas disponibles, cuatro tipos de toast y prevención de doble envío en la regresión UX. Las capturas `phase7-*.png` permanecen en el directorio privado temporal. `--phase7-browser-only` aísla el navegador nuevo para diagnóstico; la validación final usa la suite completa. Ver `FASE7.md` para resultados y límites de QA/producción.

## Revisión posterior a Fase 7

```sh
node tests/post7-frontend.js
php tests/post7-migrations.php
php tests/post7-resume-migrations.php
php tests/integration.php --post7 --browser
```

`--post7` conserva toda la regresión de Fases 1–7 y UX. Añade CRUD electoral de secciones/casillas, aislamiento, territorios, niveles, categorías configurables, historial y opciones financieras filtradas. Chrome añade altas financieras, edición, pago, entradas/salidas/préstamos/daños/pérdidas/transferencia/devolución, UUID sin API nativa, diez asistentes consecutivos, escalas, grupo de chat con imagen, lecturas, silencio, header, SweetAlert y doble envío en formularios modernos y heredados. Recorre todas las pantallas también a 1280/768/390 px y conserva capturas privadas.

`post7-migrations.php` verifica conservación de columnas originales, normalización de categorías, UUID heredados nulos, collations, tablas parciales, unicidad, FKs, nulabilidad y reentrada. Se ejecuta exclusivamente en una base desechable. La 009 aplicada localmente queda congelada por su checksum; las migraciones 001–008 y SQL originales no se modifican.

`--post7-browser-only` sirve para aislar las comprobaciones nuevas durante el diagnóstico. La validación completa utiliza `--post7 --browser`, con comprobación de excepciones JavaScript después de la regresión anterior y del bloque nuevo. No equivale a QA de producción ni inicia Fase 8.

La reanudación agrega `post7-resume.php` y `post7-resume-browser.js`: tipos activos de casilla (alta/edición/Jornada), revocación granular global/electoral frente al alias histórico, excepciones individuales y alcance, denegación de todos los endpoints de importación, controles de Personas, 1.005 altas automáticas sin confirmaciones por lote, CSV/XLSX, coincidencias intrarchivo y sobrevenidas, referencias no resolubles, reintentos y revisión de más de cien excepciones. Chrome procesa 121 altas desde el formulario y compara el chat de SICRAT con el HTML local de referencia usando únicamente assets definitivos. No hay dependencia runtime hacia `tailwick/`.

`post7-resume-migrations.php` verifica la 010, preservación de todas las columnas/filas anteriores, tipos históricos, modalidad predeterminada de importaciones anteriores, conflictos e idempotencia sin reactivar tipos. 009 y 010 aplicadas localmente quedan congeladas; las pruebas utilizan bases generadas y desechables.


## PWA y consultas offline

```sh
node tests/pwa-unit.js
php tests/integration.php --pwa
```

`--pwa` ejecuta la regresión HTTP/BD inicial y añade ETag/304, revocación antes de condicionales y gzip. Abre Chrome con un perfil temporal y comprueba instalación técnica, shell sin red, IndexedDB cifrado, preparación automática, recuperación en la misma pestaña, vencimiento de 12 horas, renovación, dos cuentas/organizaciones, dos elecciones de una cuenta, aislamiento entre pestañas, bloqueo de escrituras, permisos, estructura retirada, cuenta desactivada y actualización real del worker. No se añade una cola offline.

`pwa-control.php` solo modifica la base desechable generada por la suite. La revisión simulada del service worker solo existe en `tests/router.php` con una variable del servidor temporal. No se modifican `.env`, datos reales ni configuración Nginx. `pwa-unit.js` verifica la política de rutas y la aplicación de retiradas/metadatos incrementales a páginas de mensajes ya consultadas.

La instalación y apertura standalone en dispositivos físicos Android/iPhone/iPad y la configuración HTTPS/proxy final requieren comprobación manual. Arquitectura, uso, resultados y límites en [PWA_OFFLINE.md](../PWA_OFFLINE.md).

### Ajustes móviles y selección electoral

`php tests/integration.php --pwa` incluye `mobile-context.php`: selección única desde el login, persistencia de preferencia firmada, revocación con varias opciones y acceso general sin elecciones. Chrome comprueba encabezado a 320/390/768/1440 px, fuente mínima de 16 px en controles móviles, viewport accesible, ausencia del panel técnico, recuperación automática y actualización del worker sin botón. Las capturas `mobile-header-*.png` quedan junto a los artefactos temporales.

La preferencia recuerda la elección por cuenta y organización en el mismo navegador. La continuidad offline usa la recuperación persistente cifrada descrita en `PWA_OFFLINE.md`, sin depender de sessionStorage y con vencimiento absoluto de 12 horas. Safari/iPhone físico, el teclado nativo y el gesto de zoom requieren comprobación manual.

## Dashboard operativo

`php tests/integration.php --dashboard` ejecuta casos HTTP/BD y Chrome sobre una base desechable: permisos y ámbitos, actividad propia/equipo, pendientes y aprobaciones, notas privadas (incluido superadministrador), CRUD/recordatorios, selección de gráficas, ETag, cuatro tamaños responsive y reapertura offline con escrituras bloqueadas. Usa el Chrome local configurado en `phase3-browser.js`. `--pwa` puede agregarse para la regresión completa de cifrado, persistencia y vigencia. `node tests/pwa-unit.js` comprueba también la lista de rutas del Dashboard. Ver `DASHBOARD.md` para fuentes de indicadores y límites.

## Ronda UI/UX y sesión

`php tests/integration.php --dashboard --uiux` añade búsquedas parciales con acentos/mayúsculas, alcance autorizado, nombre/código de persona vinculada, actividad con asunto y ruta, selección por fila/teclado y guardado real de tareas. Revisa el tema desde el botón real, capturas claras/oscuras, móvil/escritorio, selección en Servicios y login después de una sesión sustituida por otro cliente; incluye jQuery sin intercepción del worker. Artefactos `uiux-*.png` en el directorio temporal. Complementar con `--pwa`, `--phase4 --persons-structure --browser` y `--phase4 --browser`. Detalles en `UI_UX.md`.

## Etapa 2 de Personas e infraestructura geográfica

```sh
php tests/integration.php --etapa2
php tests/integration.php --etapa2 --phase4 --browser
```

La suite comprueba fotografías protegidas, recorte y orientación, domicilios rurales, importaciones, permisos, cuotas concurrentes, validación geográfica, alternancia y trabajos con proveedores simulados. `--phase4` añade el respaldo y la restauración completa de una persona con fotografía. `--browser` deja capturas de la ficha y de Geocodificación en ambos temas y en los cinco anchos solicitados. Las pruebas usan registros ficticios y destinos desechables. `SICRAT_STAGE1_CSV` permite usar una muestra del CSV sintético de la Etapa 1 para comprobar el procesamiento masivo con respuestas simuladas.

## Etapa 3 de Eventos y brigadas

```sh
php tests/integration.php --etapa3
php tests/integration.php --etapa3 --etapa3-volumen --browser
```

El primer comando cubre tipos, selección paginada, asistencias, permisos, exportación, registros históricos, concurrencia, mapas e importaciones CSV y XLSX con archivos ficticios. También comprueba reversión de fallos de vinculación y recuperación de cola. El segundo añade un lote de 3 000 filas y ejecuta Chrome en ambos temas y cinco tamaños. El mapa se comprueba con proveedores y teselas bloqueados. Los artefactos `etapa3-*.png` y las métricas en `etapa3.json` quedan en el directorio temporal del ejecutor.

## Etapa 4 de Encuestas, tareas y metas

```sh
php tests/integration.php --etapa4
php tests/integration.php --etapa4 --etapa4-volumen
php tests/integration.php --etapa4 --browser
```

La suite reconstruye ocho capturas de una versión anterior, publica resultados por mes y comprueba las exportaciones con el scheduler y el worker reales. También verifica evidencias privadas, envíos anónimos, asignaciones múltiples, mapas, cierres, reaperturas y concurrencia mediante dos conexiones. Genera exclusivamente datos ficticios en una instancia desechable. La opción de volumen deja tiempos, consultas, memoria y planes en `etapa4-volumen.json`. La opción de navegador deja PNG en ambos temas y verifica cinco anchos mediante emulación de Chrome.

Cuando se ejecutan los ensayos de respaldo y restauración, configura `MYSQL_CLIENT_BINARY` y `MYSQL_DUMP_BINARY` para el mismo motor que usa la base desechable. Ejecuta las regresiones de Etapa 2 y de revisión posterior a Fase 7 en corridas independientes, ya que la segunda modifica cuentas y sesiones de los actores compartidos.

## Etapa 5 de Peticiones, incidencias e interacciones

```sh
php tests/integration.php --etapa5
php tests/integration.php --etapa5 --browser
php tests/integration.php --etapa5 --etapa5-volumen
```

Usar PHP 8.3 y apuntar `DB_HOST` y `DB_PORT` a un servidor local. La suite genera 21 peticiones, 16 incidencias y 51 interacciones ficticias en una base desechable. Verifica los flujos autorizados, la concurrencia, el mapa, las fechas, el scheduler y el worker. Chrome emula cinco anchos, temas claro y oscuro y GPS. La opción de volumen conserva tiempos, consultas, memoria y planes en `etapa5-volumen.json`.

## Etapa 6 · Dashboard y Estadísticas

```sh
php tests/integration.php --etapa6
php tests/integration.php --etapa6 --etapa6-browser
php tests/integration.php --etapa6 --etapa6-volumen
```

Ejecutar con PHP 8.3 y un motor local en loopback. El informe de la suite indica el directorio temporal de las capturas, ejemplos PDF/XLSX/CSV y mediciones JSON. La suite de volumen usa 100 a 100,000 casos, y añade personas con participación, asientos de caja y movimientos aplicados de inventario. Cada prueba usa una base generada desechable.

### Etapa 6B · Cartografía territorial

Los paquetes locales deben estar en `storage/private/cartografia` o el directorio señalado por `SICRAT_TERRITORY_TEST_PACKAGES`. La regresión de paquetes utiliza `package-19` y `package-28` e incorpora `package-19-ine` y `package-01` si están presentes. Comprueba importación, activación, inventario, vínculos históricos, consultas nominales independientes, ETag y gzip.

```sh
php tests/integration.php --etapa6b
```

### Territorio y responsabilidades de Estructura

```sh
php tests/integration.php --territory
php tests/integration.php --territory-browser
php tests/integration.php --structure-territorial-browser
```

La suite `--territory` actualiza una base desechable desde 046, verifica la jerarquía de permisos y de estados y comprueba la consulta por división con los paquetes locales `package-19` y `package-19-ine`. Los datos de cuentas son ficticios y las geometrías son oficiales. La opción de Chrome reemplaza las pruebas del explorador antiguo y agrega capturas de escritorio, móvil y administración al directorio temporal impreso por la suite. El alias `--etapa6b-browser` ejecuta esta prueba nueva. Consulta [Territorio](../docs/territorio.md) para las reglas de disponibilidad y la ubicación de las consultas nominales.

## Etapa 7 · Consolidación

Usar PHP 8.3 y una instancia local desechable del motor indicado. Configurar el cliente nativo de ese motor. Cada llamada a `integration.php` usa otra base, puerto, directorio y cookies. Las comprobaciones HTTP que comparten cuentas ficticias terminan antes de iniciar Chrome. Cada invocación de Chrome tiene un perfil exclusivo. La prueba de persistencia vuelve a abrir deliberadamente su perfil de ensayo.

```sh
php tests/etapa7-time.php
php tests/etapa7-migrations.php
php tests/integration.php --messaging --jornada-media --jornada-assignments --browser
php tests/integration.php --messaging --browser --messaging-browser-only
php tests/integration.php --phase4 --etapa2 --etapa3 --etapa4 --etapa5 --etapa3-volumen --etapa4-volumen --etapa5-volumen
php tests/integration.php --etapa6b --etapa6-browser --etapa6b-browser
php tests/integration.php --dashboard --pwa
php tests/integration.php --etapa7-restore
```

La restauración integral carga también Etapas 2 y 6B y Fase 4. Restaura en otra base, comprueba huellas de archivos y compara configuración, permisos, archivos, finanzas, inventario, publicaciones y cartografía. Genera `etapa7-restauracion.json`. Los recorridos de las Etapas 2 a 5 se ejecutan individualmente con `--browser`. El escenario PWA comprueba diez bloqueos tardíos de la pestaña previa y compara la vigencia.

## Etapa 7B

```sh
php tests/etapa7-time.php
php tests/etapa7b-time.php
php tests/etapa7-migrations.php
php tests/integration.php --etapa7b-queue
php tests/integration.php --etapa4 --etapa7b-ops
php tests/integration.php --etapa7b-auditoria
php tests/integration.php --phase4 --etapa7b-queue
php tests/integration.php --etapa2 --etapa3 --jornada-media --jornada-assignments
php tests/integration.php --etapa5 --etapa6b
php tests/integration.php --etapa7-restore
php tests/integration.php --pwa-release-upgrade
```

La cola usa un reloj fijo y dos conexiones SQL de zonas distintas. Fase 4 repite diez rondas de concurrencia y prueba el ciclo de respaldo, restauración y retención. La validación operativa usa instantes fijos para recurrencias, vigencia y agrupaciones. La prueba de release requiere `SICRAT_PWA_PREVIOUS` con un árbol histórico independiente y sus dependencias. En la misma base ficticia y el mismo origen, monta la aplicación anterior, instala la app en un perfil Chrome temporal y aplica las migraciones antes del relevo. El router sirve los archivos completos de cada árbol. Chrome instala por el dominio PWA de DevTools sobre pipe y desinstala la aplicación de ensayo al terminar. El JSON describe las comprobaciones y las tres capturas pertinentes. [Informe PWA](../VALIDACION_ACTUALIZACION_PWA_SICRAT.md)

Las regresiones de Personas y brigadas cotejan los instantes de domicilio, geocodificación, vencimiento del lote, cola y auditoría. Jornada comprueba dos periodos de aviso durante la hora repetida y conserva la idempotencia en cada uno. Atención verifica la coincidencia entre filtro y mes operativo al cruzar el 29 de febrero, además de conservar el mes de una fila histórica sin usarla para calcular duraciones. La prueba de migraciones distingue marcas UTC observadas durante la ejecución de aplicaciones previas de esquema.

La prueba de operación de 7B cubre también las cohortes de Encuestas y el avance de Metas en el cambio de mes. `--etapa7b-auditoria` coteja el listado de cuentas y el filtro de Auditoría con marcas históricas y canónicas al cierre de un día bisiesto en la base desechable.

El paquete de cierre contiene los comandos ejecutados en ambos motores, los planes y las muestras de rendimiento, los archivos de control y sus huellas. Las restauraciones finales usan el cliente y el volcado nativos de cada motor y otro esquema desechable. El resultado JSON coteja archivos, tablas, cartografía y respuestas HTTP. El relevo PWA se puede reutilizar cuando coinciden sus huellas del manifiesto, del worker y de todos los activos. [Evidencias del cierre](../SICRAT-Etapa7B-evidencias-cierre.zip)
