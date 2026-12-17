# SICRAT · Preparación de preproducción 01

**Fecha** 17 de diciembre de 2026, America/Monterrey.

**Dictamen** El árbol consolidado de la Etapa 7B es apto para un punto de control local, sujeto a aprobación. La preparación del servidor de pruebas queda condicionada a la verificación del entorno y al tratamiento de la cuenta semilla privilegiada presente en el SQL base.

La selección exacta de archivos, las huellas y las referencias para recuperación están en [MANIFIESTO_VERSION_PREPRODUCCION_SICRAT.json](MANIFIESTO_VERSION_PREPRODUCCION_SICRAT.json).

## 1. Estado del repositorio

| Comprobación | Resultado local previo a generar los entregables |
|---|---|
| Rama y último commit | `main`, `35db272b52e1cf45e89a000f8a5dc1a75ce9368f`, 21 de noviembre de 2026, «Interfaz Finanzas e Inventarios» |
| Cambios confirmados y referencia remota conocida | `HEAD` y `refs/remotes/origin/main` apuntan al mismo commit. Hay 0 commits locales por delante y 0 por detrás de esa referencia, actualizada localmente el 21 de noviembre de 2026. El remoto se comparó mediante la referencia disponible en disco |
| Índice y árbol de trabajo | 787 archivos rastreados, 166 modificados sin preparar, 164 nuevos sin rastrear y 798 ignorados. Cero cambios preparados, archivos eliminados y conflictos |
| Referencias | 31 commits alcanzables desde las referencias locales, sin etiquetas. El nombre de rama y la etiqueta propuestos están disponibles |
| Configuración Git | Remoto `origin` por HTTPS, rama de seguimiento `origin/main`, refspec habitual `+refs/heads/*:refs/remotes/origin/*`. Git detecta modos de archivo y usa `core.ignorecase=true` y `core.precomposeunicode=true`. La identidad y el ayudante de credenciales se configuran globalmente. Sin reglas activas en `.git/info/exclude` ni archivo global de exclusiones efectivo |
| Cambios acumulados | Los 117 archivos rastreados modificados que figuran en el inventario de entrada de 7B siguen modificados. Hay 49 rutas rastreadas adicionales en el delta respecto de `HEAD`. El inventario de entrada registra rutas y estadísticas, con alcance insuficiente para atribuir cada línea de esos archivos a una etapa |

El commit base contiene las migraciones 001–015. La selección incorpora las migraciones 016–045 y el conjunto de cambios de Personas y Geocodificación, Eventos y Brigadas, Encuestas, Tareas y Metas, Atención, Estadísticas, Cartografía y cierre temporal y PWA. Los repositorios, interfaces, servicios y pruebas de Etapa 7B también modifican archivos anteriores. [Informe de cierre](INFORME_ETAPA7B_SICRAT.md)

## 2. Verificación de integridad

| Componente | Resultado |
|---|---|
| Evidencia de cierre | `SICRAT-Etapa7B-evidencias-cierre.zip` pasó el CRC de sus 277 miembros. Coinciden los 276 SHA-256 de `SHA256SUMS`, que excluye su propia entrada. El ZIP pesa 4 183 654 bytes. SHA-256 `e9d0883ccc6fa3ee691fff97f9aa3db0be7d1682a4a1ed4dbaba7d80fc54cefd` |
| Esquema | Coinciden las 46 huellas del SQL base y las 45 migraciones con `analisis/esquema-final.sha256`. La lista de huellas del ZIP original de 7B contiene los mismos 46 pares de ruta y SHA-256. Última migración `20261216_045_instantes_migraciones.php` |
| Árbol validado | Coinciden las 740 huellas de `analisis/arbol-validado.sha256`, incluidas 261 rutas de `app/`, 8 de `bin/`, 46 de `database/`, 306 de `public/`, 117 de `tests/` y los dos archivos de Composer |
| Activos PWA | Coinciden **277 de 277** huellas con la evidencia de Chrome y con el mapa generado. El inventario en disco derivado de la lista permitida por `bin/build-pwa.php` coincide con ese mapa |
| Identificador de compilación | `32b35adc5cbb0ead` coincide en el mapa, en la evidencia de ambos motores y en el cálculo a partir del JSON ordenado de activos y los bytes del Service Worker. El cálculo se hizo en memoria |
| Manifiesto web | `public/manifest.webmanifest` conserva `id`, `start_url` y `scope` en `/`. Su JSON carece de campo `version`. SHA-256 `14704a3243fed3d394df87627c90bb239d0861f3f17acacfd29fd2fe54811a8a` |
| Mapa generado de activos | `public/pwa-assets.js`, SHA-256 `c875956703d695f703fa8db192bae10ae93ea11897ca76048cffd01f5bbbff31`. Es el archivo que el cotejo archivado denomina «manifiesto» de activos |
| Service Worker | `public/service-worker.js`, SHA-256 `31cb5b2d1397b7412e8e815681315395e90b8cb536843d0adb481cb4c557f0bf`. Coincide con ambas corridas del relevo |
| Composer | `composer.json` y `composer.lock` coinciden con el cierre y con `HEAD`. Composer validó el par y el `content-hash` con PHP 8.3.36. Los cinco paquetes instalados coinciden con las versiones bloqueadas |

## 3. Correspondencia con la versión consolidada

- El ZIP conserva **24 criterios de cierre** y **10 059 comprobaciones HTTP/BD satisfactorias por motor**, incluidas **1 581 de restauración integral**. Las otras seis regresiones suman 8 478 por motor. Las corridas usaron PHP 8.3.36, MySQL 8.0.46 y MariaDB 10.4.21. Los dos informes de restauración registran 26 tablas, 29 archivos, cinco versiones cartográficas y cinco comprobaciones HTTP por motor. [Matriz de cierre y regresión R01](CIERRE_TEMPORAL_ETAPA7B.md#bloque-r01-regresiones-del-árbol-final)
- El relevo de PWA conserva 31 comprobaciones de Chrome de escritorio por motor. La evidencia muestra la misma concesión offline y un vencimiento a 43 200 000 ms. Se cotejaron las huellas del código y de los activos antes de reutilizar esos resultados. [Validación de actualización PWA](VALIDACION_ACTUALIZACION_PWA_SICRAT.md)
- El cotejo de 740 rutas detectó **cero diferencias de contenido** respecto del árbol registrado al cierre. También coinciden las ocho copias documentales del ZIP, incluido `tests/README.md`. Los dos entregables de esta preparación son nuevos. La cronología de otros archivos sin huella de cierre es indeterminada. En particular, `database/migrate.php`, `database/preflight.php` y los catálogos SQL auxiliares coinciden con `HEAD`, cuya presencia en disco es verificable. Las siete especificaciones cartográficas se verificaron como archivos presentes y su huella se fija en el manifiesto de esta preparación.
- Se verificó la presencia de los puntos de entrada, bootstrap, enrutamiento, ejecutores, migraciones, mapas de activos y archivos de Composer. `app/Core/config.php` está entre los archivos cotejados y el arranque lo requiere. PHP 8.3.36 aprobó el lint de 406 archivos PHP, incluidos los dos ejecutores de esquema heredados. Las cifras HTTP/BD y de Chrome corresponden a las corridas archivadas.

## 4. Archivos que deben incorporarse a Git

La lista literal se encuentra en `git.archivos_a_preparar` del [manifiesto JSON](MANIFIESTO_VERSION_PREPRODUCCION_SICRAT.json). Cada ruta se identifica por su estado y categoría. Los cambios locales ya existentes llevan SHA-256 y tamaño. La lista propone **321 rutas** para el índice.

| Categoría | Modificados | Nuevos | Alcance |
|---|---:|---:|---|
| Código fuente | 103 | 55 | `app/`, herramientas de `bin/` y entradas de `public/statistics/` |
| Migraciones | 0 | 30 | Migraciones 016–045 |
| Activos | 27 | 19 | CSS, JavaScript, mapa PWA y Service Worker |
| Pruebas | 32 | 25 | Suites, casos de regresión y utilidades de `tests/` |
| Documentación | 3 | 19 | README, informes 2–7B, matrices, política, inventarios, procedimiento y los dos entregables |
| Especificaciones cartográficas | 0 | 7 | JSON de referencia y reproducción en `database/geometries/specifications/` |
| Reglas de Git | 1 | 0 | `.gitignore`, que ya contiene las exclusiones nuevas de `.env.geocoding-test` y `docs/` |
| Dependencias | 0 | 0 | Los dos archivos de Composer ya están rastreados y coinciden con el cierre |
| **Total** | **166** | **155** | **321 rutas** |

Los 319 cambios preexistentes ocupan 3 520 292 bytes en disco. Con los dos entregables, se estiman **3,7 MB** de archivos a preparar y **24,1 MB** para el árbol Git resultante sin comprimir. El archivo comprimido de transferencia se medirá al generar el release aprobado.

## 5. Archivos excluidos

| Ruta o grupo | Tratamiento |
|---|---|
| Nueve ZIP de etapas 2–7B | Conservar en custodia separada. Ocho están en la raíz y uno está bajo `docs/`. Todos pasaron CRC, suman 29 289 038 bytes y figuran individualmente en el manifiesto |
| `storage/private/cartografia/` | 28 archivos y cuatro paquetes excluidos por Git. Los paquetes de entrega viajan por canal independiente. Aguascalientes queda en el inventario de ensayos |
| `database/geometries/tamaulipas/` | Tres archivos sin rastrear. Conservarlos con la cartografía transferida como unidad de compatibilidad |
| `.env`, `.env.geocoding-test` | Exclusiones efectivas. El primero se configura para el destino mediante su almacén de secretos. El segundo es de pruebas locales de proveedores |
| `vendor/` | 539 archivos ignorados. Instalar desde `composer.lock` en el entorno de release |
| `storage/private/archivos/` y `storage/private/locks/` | Siete archivos privados y 221 bloqueos locales excluidos. Fotos, miniaturas, importaciones y evidencias autorizadas se recuperan con su BD y sus respaldos. El servidor genera los bloqueos |
| `storage/cache/` y `storage/logs/` | Versionan los marcadores `.gitkeep`. La caché y los `.log` se generan en el destino. Conviene usar una selección literal, pues la regla de logs cubre archivos `.log` |
| Sesiones, temporales, perfiles Chrome, datos de ensayo y respaldos | Los directorios de ensayo están fuera del repositorio. Los respaldos operativos y los medios de un entorno autorizado tienen custodia privada. Las sesiones, temporales y archivos de ejecución se generan en destino |
| `.DS_Store`, `.vite/deps/` y `tailwick/` | El historial ya contiene ocho `.DS_Store`, dos metadatos Vite y el árbol de plantilla. No hay cambios locales propuestos en esas rutas. Omitirlos del empaquetado web. Los activos que consume la aplicación bajo `public/template/assets/` se conservan |
| `app/Core/config.php` | Ya rastreado aunque la regla lo mencione. Es código base de arranque y obtiene el nombre y URL del entorno. Su URL de reserva es local. La configuración del destino se suministra por entorno |

## 6. Revisión de información sensible

- Se revisaron los 319 archivos de la selección preexistente y 1 929 blobs históricos alcanzables desde las referencias locales, incluidos 1 787 de texto. Se buscaron patrones de secretos y sesiones, coincidencias con secretos locales de los archivos de entorno y formatos de datos personales en el delta. Los identificadores con forma de CURP detectados pertenecen al conjunto de prueba de `tests/phase2.php`, con nombres y contactos de ejemplo. Las coincidencias históricas de contraseña en el JavaScript de perfil son asignaciones de variables del formulario.
- **Hallazgo confirmado.** `database/database.sql:118` inserta una cuenta semilla **activa y privilegiada** con un identificador de acceso, datos de cuenta y un hash de contraseña. El SQL base actual y una versión anterior confirmada contienen hashes para esa cuenta. El correo de la fila usa un dominio fuera de los reservados para ejemplos. La revisión local no permite determinar si identifica a una persona real ni si la credencial sigue vigente en algún entorno. El SQL base coincide con la huella 7B y pertenece al commit base. El punto de control local conserva esos bytes. Antes de habilitar acceso al entorno objetivo, verificar si existe la cuenta y desactivarla o sustituir su credencial por una aprovisionada en el destino. Mantener el SQL y los respaldos con acceso restringido y gestionar el antecedente de Git por separado.
- No se detectaron valores de claves de cifrado, proveedores, credenciales de MySQL ni tokens reales en los 319 archivos nuevos o modificados de la selección mediante los cotejos realizados. Los archivos ignorados de entorno contienen configuración local y credenciales o claves de aplicación y geocodificación. Se omitieron sus valores, igual que los campos de la cuenta semilla. El cotejo del historial tuvo alcance local.

## 7. Inventario cartográfico

Los cuatro paquetes modernos pasaron `php bin/geometries.php validate` con PHP 8.3.36, sin conexión a BD. El CLI cotejó los originales, capas, geometrías, catálogos y relaciones. Los tres originales de Nuevo León electoral incluyeron el ZIP vectorial y dos XLSX conservados en su representación distribuida. El manifiesto lista los SHA-256 por archivo y los SHA-256 de los originales sin envoltura adicional.

| Paquete | Versión | Archivos útiles validados, bytes | Relaciones | Destino |
|---|---|---:|---:|---|
| `package-28`, Tamaulipas INEGI | `mg-eic-2025-edicion-2026` | 79 549 775 | 27 963 | Entrega y activación explícita |
| `package-19`, Nuevo León INEGI | `mg-eic-2025-edicion-2026` | 99 092 594 | 21 671 | Entrega y activación explícita |
| `package-19-ine`, Nuevo León electoral | `ieepcnl-pe-2023-2024` | 95 251 209 | 11 739 | Publicación únicamente histórica. Corte tabular 2023-11-30 y corte vectorial sin confirmar |
| Tamaulipas heredado de Etapa 6 | `INEGI-servicio-2026-12-14-28` | 1 025 595 | Enlaces de compatibilidad derivados por la migración 022 | Entrega de compatibilidad para recuperar referencias históricas |
| `package-01`, Aguascalientes INEGI | `mg-eic-2025-edicion-2026` | 39 601 247 | 6 009 | Exclusivamente pruebas de ampliación |

Los cuatro modernos registran cero relaciones pendientes en sus manifiestos. La cartografía heredada pasó el cotejo de los dos originales descomprimidos contra su catálogo, de 44 claves únicas y de los polígonos. La huella derivada del área estatal que la migración 022 registra para la versión heredada coincide con la evidencia de restauración de ambos motores. Las cinco versiones restauradas coinciden con los identificadores y huellas registrados. El conjunto de entrega, incluidos los manifiestos de los tres paquetes modernos, suma **274 937 407 bytes**, aproximadamente **262,2 MiB**. La cartografía electoral oficial 2026–2027 de Tamaulipas y Nuevo León permanece pendiente. [Inventario cartográfico de origen](INVENTARIO_CARTOGRAFIA_SICRAT.md)

## 8. Dependencias

Composer verificó PHP 8.3.36 y los requisitos de plataforma de producción. El lock fija TCPDF 6.11.3, chillerlan/php-qrcode 6.0.1, chillerlan/php-settings-container 3.3.0, OpenSpout 4.32.0 y PHPMailer 7.1.1, sin dependencias de desarrollo. Composer emitió avisos por falta de campo de licencia y por la restricción exacta de OpenSpout. El PHP 8.3 local cuenta con PDO MySQL, Sodium, GD con WebP, EXIF, ZIP, cURL, DOM, XMLReader y mbstring.

En el release de pruebas, instalar con `composer install --no-dev --prefer-dist --optimize-autoloader` y verificar con `composer check-platform-reqs --no-dev` usando PHP 8.3. Confirmar el mismo PHP y las extensiones tanto en FPM como en CLI, clientes MySQL para copia y restauración, y soporte HEIC si se habilita. Los ejecutores de navegador y las herramientas de preparación cartográfica son utilidades de validación y mantenimiento.

## 9. Inventario de transferencia a pruebas.sicrat.com

| Origen | Elementos y preparación |
|---|---|
| Git · punto de control aprobado | Fuente PHP, rutas y vistas, migraciones, SQL base de instalación limpia, catálogos auxiliares si proceden, `composer.json` y `composer.lock`, `public/` con activos PWA exactos, ejecutores PHP para migración, cartografía, trabajos, scheduler y recuperación. Mantener código y SQL fuera del webroot. Pruebas y documentos quedan disponibles en el punto de control para mantenimiento |
| Canal privado de transferencia | Paquetes cartográficos con sus originales, catálogos, capas y relaciones. Respaldo autorizado de la BD y de archivos protegidos si se recupera una instancia. Las evidencias y sus ZIP se conservan en el repositorio privado de evidencias o en otro destino custodiado, fuera del release web |
| Configurar en destino · entorno | `APP_URL` HTTPS, `APP_ENV`, `APP_DEBUG=false`, `APP_TIMEZONE`, `DB_*`, claves de aplicación y respaldo, ajustes de SMTP, WhatsApp y geocodificación que correspondan, `PRIVATE_STORAGE_PATH`, `BACKUP_STORAGE_PATH` y `SICRAT_MAINTENANCE_FILE`. Preparar acceso a claves anteriores cuando se recuperen datos cifrados. Reservar `RESTORE_DATABASE` y `RESTORE_FILES_PATH` para una restauración de ensayo aislada |
| Configurar en destino · Nginx y PHP-FPM | Arquitectura prevista Ubuntu 24.04, Nginx, PHP 8.3-FPM y MySQL 8. Identificar unidades, pool, socket, usuario y grupos reales. Publicar sólo `public/`, preservar query strings y enrutar API y medios protegidos a PHP. Validar TLS, MIME del Service Worker, alcance raíz, revalidación de scripts y `no-store` en contenido privado |
| Configurar en destino · MySQL | Identificar la BD de pruebas, convención previa de zona SQL, motor, permisos, charset y espacio. Ejecutar `php database/preflight.php` allí. La instalación limpia parte de una base vacía y requiere controlar la cuenta semilla antes de abrir el acceso. La actualización parte del esquema existente. Ejecutar `php database/migrate.php`, cotejar las 46 huellas aplicables y repetir para comprobar que queda sin pendientes |
| Configurar en destino · trabajos | Definir temporizador o cron con exclusión para `php bin/scheduler.php` y `php bin/worker.php --max=20 --seconds=55` cada minuto. El trabajo en curso puede durar más que el límite de toma de nuevos trabajos. Alinear release, PHP, entorno, permisos, leases, registros y supervisión con el proceso web |
| Generar en destino | `vendor/` a partir del lock, directorios de sesiones, caché, logs, trabajo temporal, bloqueos, respaldos y almacenamiento privado. Permitir escritura sólo al usuario o grupo de ejecución correspondiente. Restringir lectura de configuraciones, medios y respaldos |
| Recuperación | Conservar el release anterior, configuración, claves recuperables, BD, archivos y paquetes cartográficos. Pausar escrituras, workers y scheduler, y verificar restauración en una base independiente del mismo motor antes del DDL. Si ocurre un fallo, examinar DDL parcial y registro de migraciones y recuperar conjuntamente las versiones compatibles de código, BD y archivos |

El CLI cartográfico requiere una conexión de BD local para importar, activar y publicar. La transferencia conserva paquetes y huellas antes de validar o ejecutar `dry-run` en el entorno autorizado. [Procedimiento existente de despliegue](PROCEDIMIENTO_DESPLIEGUE_PRUEBAS_SICRAT.md)

## 10. Propuesta de commit y etiqueta

- Rama local propuesta `preproduccion-20261217`, desde `35db272b52e1cf45e89a000f8a5dc1a75ce9368f`.
- Mensaje propuesto `Preservar el cierre local de SICRAT Etapa 7B`.
- Etiqueta anotada propuesta `sicrat-preproduccion-20261217`.
- El campo `git.commit_definitivo` queda en `null` en la propuesta. La etiqueta anotada resolverá el commit real. El manifiesto queda dentro del commit y conserva la referencia base, las huellas y el nombre de la etiqueta, de modo que el commit no necesita contener su propio hash.

Comandos propuestos para ejecutar en la raíz **después de la aprobación**. Verifican las huellas del árbol consolidado y de la selección antes de preparar archivos. Se simuló la selección en un índice temporal y se obtuvieron exactamente 166 modificaciones y 155 altas. La comprobación de espacios omite dos avisos ya presentes en los activos de cierre, `public/assets/css/events.css` y `public/assets/js/operations/records.js`. Ambos conservan sus huellas y siguen dentro de los cotejos de contenido.

```sh
(
  set -eu
  test "$(git branch --show-current)" = main
  test "$(git rev-parse HEAD)" = 35db272b52e1cf45e89a000f8a5dc1a75ce9368f
  git diff --cached --quiet
  if git show-ref --verify --quiet refs/heads/preproduccion-20261217 ||
      git show-ref --verify --quiet refs/tags/sicrat-preproduccion-20261217; then
    exit 1
  fi
  lista=$(mktemp)
  trap 'rm -f "$lista"' EXIT

  python3 - "$lista" <<'PY'
import hashlib
import json
import os
import sys
from pathlib import Path
from zipfile import ZipFile

manifest = json.loads(Path("MANIFIESTO_VERSION_PREPRODUCCION_SICRAT.json").read_text())
tree = manifest["arbol_validado"]
with ZipFile(tree["archivo_zip"]) as archive:
    raw = archive.read(tree["miembro"])
if hashlib.sha256(raw).hexdigest() != tree["sha256_lista"]:
    raise SystemExit("Cambió el inventario de cierre")
for line in raw.decode().splitlines():
    expected, path = line.split(maxsplit=1)
    if hashlib.sha256(Path(path).read_bytes()).hexdigest() != expected:
        raise SystemExit(f"Cambió el archivo cotejado: {path}")

with open(sys.argv[1], "wb") as out:
    for entry in manifest["git"]["archivos_a_preparar"]:
        path = entry["ruta"]
        expected = entry.get("sha256")
        if expected and hashlib.sha256(Path(path).read_bytes()).hexdigest() != expected:
            raise SystemExit(f"Cambió el archivo seleccionado: {path}")
        out.write(os.fsencode(path) + b"\0")
PY

  git switch -c preproduccion-20261217
  git --literal-pathspecs add --pathspec-from-file="$lista" --pathspec-file-nul
  python3 - "$lista" <<'PY'
import subprocess
import sys
from pathlib import Path

expected = Path(sys.argv[1]).read_bytes().split(b"\0")
staged = subprocess.check_output(["git", "diff", "--cached", "--name-only", "-z"]).split(b"\0")
if sorted(staged) != sorted(expected):
    raise SystemExit("El índice difiere de la selección aprobada")
PY
  git diff --cached --check -- . \
    ':(exclude)public/assets/css/events.css' \
    ':(exclude)public/assets/js/operations/records.js'
  git diff --cached --stat
  git commit -m "Preservar el cierre local de SICRAT Etapa 7B"
  git tag -a sicrat-preproduccion-20261217 -m "SICRAT · cierre local de la Etapa 7B"
  git rev-parse 'sicrat-preproduccion-20261217^{commit}'
)
```

## 11. Riesgos e inconsistencias

- **Cuenta semilla de alto privilegio.** La preservación local conserva el SQL cuya huella pasó el cotejo. El acceso a pruebas requiere tratar la cuenta e impedir el uso de una credencial de origen incierto. El historial local contiene el antecedente.
- **Confusión entre el manifiesto web y el mapa de activos.** Son dos archivos distintos y quedan identificados por huellas independientes. El procedimiento existente indica construir la PWA. Este punto de control ya contiene la compilación validada.
- **Dependencias fuera de Git.** Los paquetes de cartografía, los archivos privados y los secretos tienen rutas y mecanismos propios. En especial, el SQL de respaldo conserva geometrías y referencias, y los originales externos se recuperan por separado.
- **Exclusiones de Git.** La regla de `app/Core/config.php` convive con un archivo rastreado requerido. Los ZIP de la raíz y los archivos heredados de plataforma tampoco quedan protegidos por una regla de exclusión general. La selección explícita controla el alcance de este commit.
- **Alcance de los ensayos.** La referencia de `origin/main` tiene alcance local. Quedan por verificar infraestructura, permisos, clientes móviles físicos, entrega de proveedores, carga, piloto y recuperación en el entorno objetivo. La capa electoral 2026–2027 sigue pendiente. [Pendientes de preproducción](PENDIENTES_PREPRODUCCION_SICRAT.md)

## 12. Recomendaciones para el despliegue

1. Aprobar el punto de control local y registrar el resultado de `git rev-parse 'sicrat-preproduccion-20261217^{commit}'` en el registro de transferencia.
2. Preparar un release nuevo y restringido. Transferir los paquetes cartográficos con su inventario, verificar sus huellas y confirmar que la instancia previa tenga un respaldo recuperable con las claves correspondientes.
3. Conservar los bytes de la PWA de este punto de control y verificar sus tres huellas principales antes de publicar. Si un proceso de construcción se requiere en un release posterior, comparar su salida antes de sustituir los activos del release de referencia.
4. Revisar la cuenta semilla y los permisos de pruebas antes de abrir acceso. Una vez aplicadas las migraciones, comprobar el esquema y los permisos, la cartografía, la autenticación y el acceso a medios, los trabajos y el scheduler, el relevo de PWA y la recuperación.

## 13. Dictamen de preparación

**Apto para preservar localmente** el árbol consolidado, con la selección literal del manifiesto y la evidencia y cartografía bajo custodia separada. La integridad del esquema, de la PWA y de las rutas con huella de cierre es satisfactoria. La cuenta semilla exige una decisión operativa antes de habilitar el entorno de pruebas. La rama, el commit y la etiqueta propuestos esperan aprobación. El índice, el código consolidado, las bases habituales, el remoto y los entornos web se conservaron en su estado previo durante esta preparación.
