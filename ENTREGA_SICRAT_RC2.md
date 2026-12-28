# SICRAT RC2 · Territorio, coordinación y fotografías

Rama **`preproduccion-20261217`** · PWA **f2e250ba61e5895b** · 282 recursos públicos. [16 capturas de Chrome con datos de prueba](SICRAT-RC2-capturas.zip).

## Funciones y uso

- **Territorio.** Al cambiar la división, el mapa conserva el centro y el zoom. Desde el panel plegable se pueden buscar áreas, recorrer secciones oficiales, abrir una ficha y volver a los resultados con el filtro y la selección. Personas consulta la sección registrada en la elección activa. Estructura permite listar o expandir ramas relacionadas con el área. Distingue las responsabilidades directas del alcance por equipo.
- **Estructura.** En Administración, habilita los superiores adicionales en el nivel que los admite. En el organigrama selecciona uno o varios integrantes, busca al superior y confirma la asignación. Las líneas continuas identifican la dependencia principal y las discontinuas distinguen la coordinación adicional. La búsqueda, el zoom, las referencias a nodos abiertos y la carga por ramas permiten navegar sin descargar todo el equipo.
- **Movimientos.** El cambio del superior principal usa la transferencia individual o de rama y su flujo de aprobación. Los conflictos bloquean la operación y conservan los vínculos. Usa el organigrama para revisar y resolver explícitamente las coordinaciones incompatibles. Al dar de baja a un responsable, elige quién recibirá los subordinados principales y revisa los enlaces adicionales que le afectan.
- **Personas.** En la pestaña Estructura se consultan superiores, territorios, cantidades únicas de integrantes y desglose por nivel. Al abrir otra persona y volver, la ficha recupera la búsqueda y las ramas abiertas dentro del mismo diálogo.
- **Fotografías.** Hay selección múltiple, captura en dispositivos compatibles, ampliación, descarga, cambio de perfil, encuadre, sustitución y eliminación. La primera fotografía es el perfil. Seleccionar otra sólo cambia la referencia. El encuadre genera la miniatura a partir de la imagen completa. Si se elimina la foto de perfil, se asigna otra disponible.
- **Superadministración.** Los cinco ajustes globales empiezan en 10 fotos por persona, 25 MiB por entrada, lado máximo de 1920 px y calidad WebP de 90 para la foto y 85 para la miniatura vertical. Se validan también en el servidor.

## Esquema y permisos

El historial confirma que 047 corresponde a `20261222_047_modulo_territorio.php`. Hay dos migraciones nuevas para una instalación que parte de ese corte.

| Migración | Efecto |
| --- | --- |
| [048](database/migrations/20261227_048_coordinacion_territorio.php) | Completa la plantilla de Territorio del administrador, añade el indicador de varios superiores por nivel, las relaciones adicionales y el índice de alcance compartido. El valor inicial conserva un único superior. |
| [049](database/migrations/20261227_049_galeria_fotografias.php) | Registra los parámetros de fotografía e incorpora un índice de galería en los archivos privados. Conserva las referencias y fotos anteriores. |

- `territorio.ver` se concede por plantilla al Administrador de organización. Se conservan las restricciones individuales y electorales, la activación de módulos y las políticas geográficas por organización, elección y cuenta. Los demás tipos conservan sus permisos.
- La consulta nominal requiere los permisos y alcances de los módulos correspondientes. Para consultar coordinaciones se usa `estructura.ver`. La gestión requiere `estructura.administrar` en las elecciones activas vinculadas. Los niveles utilizan `niveles.administrar`. Las responsabilidades requieren `estructura.territorio_ver` y los mapas especializados conservan su permiso adicional.
- La ficha y las descargas usan `personas.ver`. Los cambios de galería se limitan a `personas.editar` y al alcance sobre esa persona. La escritura de los parámetros globales se reserva al Superadministrador.

## Arquitectura y archivos principales

| Área | Implementación |
| --- | --- |
| Territorio | `app/Repositories/PermissionRepository.php`, `app/Services/Territory/Explorer.php`, `AreaRecords.php`, `app/Repositories/PersonsRepository.php` y `public/assets/js/territory.js` |
| Coordinación | `app/Services/Structure/SharedCoordination.php`, `app/Services/StructureService.php`, `app/Services/Structure/TerritorialResponsibilities.php`, `app/Services/Operations/GoalService.php` y `public/assets/js/structure/coordination.js` |
| Ficha y galería | `app/Views/persons/detail.php`, `public/assets/js/persons/identity.js`, `gallery.js`, `photo.js`, `app/Services/PersonPhotoService.php`, `app/Services/Common/FileService.php`, `ImageProcessor.php` y `HeicImage.php` |
| Administración y PWA | `app/Services/PhotoSettings.php`, `app/Services/AdministrationService.php`, `app/Views/administration/index.php`, `public/assets/js/administration/index.js` y `public/pwa-assets.js` |

La posición principal sigue determinando autorizaciones, aprobaciones y movimientos administrativos. El servicio de coordinación valida todas las elecciones asociadas. Los cambios usan transacción, bloqueo, revisión de versión, historial y auditoría. El alcance por enlaces adicionales se calcula por anchura para los superiores afectados y sus ancestros. Mantiene la distancia mínima por par y distingue el origen de la responsabilidad. Los equipos, mapas territoriales y metas automáticas cuentan una sola vez a cada persona o territorio dentro del alcance autorizado. Las estadísticas nominales conservan como unidad el registro de persona.

La galería utiliza los archivos activos privados por titular y organización. Reencuadrar reemplaza únicamente la miniatura. La escritura y el retiro comprueban las referencias dentro del bloqueo de almacenamiento y la transacción sobre la persona. El respaldo incluye ambas variantes y sus referencias. La optimización en Chrome reduce imágenes grandes antes de transferirlas. PHP comprueba tamaño, formato, decodificación y memoria. Un WebP simple, decodificado y sin metadatos puede reutilizarse para evitar una segunda compresión.

## Optimización fotográfica

`php -d memory_limit=512M tests/photo-processing.php` crea texturas JPEG sintéticas reproducibles, valida dimensiones y formatos y retira los archivos temporales. También comprueba PNG y la reutilización de un WebP simple. Se midió el almacenamiento con la configuración inicial. Los tamaños están en bytes. Cada miniatura mide 240 × 320 px.

| Original (px) | JPEG de entrada | WebP completa (px) | WebP completa | Miniatura | Ahorro conjunto |
| --- | ---: | --- | ---: | ---: | ---: |
| 1280 × 1024 | 1,021,645 | 1280 × 1024 | 643,850 | 15,458 | 35.47% |
| 2160 × 2880 | 5,132,267 | 1440 × 1920 | 1,112,082 | 2,906 | 78.27% |
| 4200 × 3000 | 10,244,866 | 1920 × 1371 | 847,588 | 2,278 | 91.70% |
| 4000 × 5500 | 25,099,399 | 1396 × 1920 | 754,788 | 1,290 | 96.99% |

El ahorro incluye ambas variantes y se calcula como `100 × (1 − (completa + miniatura) / entrada)`. Las imágenes de prueba contienen ruido fino. Las cuatro fotos completas superaron la referencia orientativa de 150 a 500 KB con calidad 90. La reducción depende del contenido y de la compresión de origen. Se mantuvieron las proporciones y la resolución de las entradas pequeñas. La referencia de tamaño es orientativa y la calidad puede ajustarse desde Administración.

## Pruebas ejecutadas

Cada corrida utilizó una base de datos desechable. Las suites comparten preparativos y casos, por lo que se presentan por separado. Las opciones de la primera columna corresponden a `php tests/integration.php`.

| Opciones | Resultado |
| --- | --- |
| `--territory-browser` | 135 comprobaciones HTTP/BD y 22 en Chrome con MariaDB. Permisos, cartografía, filtros, zoom y regreso desde la ficha nominal. |
| `--structure-territorial-browser` | 1019 comprobaciones HTTP/BD y 14 en Chrome con MariaDB. Incluye relación compartida, ciclo, cobertura territorial por distintas rutas y paginación. |
| `--phase3 --persons-structure --browser --level-role` | 1406 comprobaciones HTTP/BD en MySQL 8. Recorrido de Chrome por niveles, roles, búsqueda y aperturas relacionadas con conservación del contexto. |
| `--phase4 --etapa2 --browser` | 1244 comprobaciones HTTP/BD y 35 en Chrome. Cargas múltiples, perfil, encuadre, EXIF, límites, aislamiento, fallos de escritura y restauración de galería y referencias en MariaDB y MySQL 8. |
| `--structure-territorial --pwa` | 1082 comprobaciones HTTP/BD con MySQL 8. Incluye cartografía, suite de persistencia, cierre de Chrome y reapertura sin conexión. |
| `--phase3 --browser --pwa` | 939 comprobaciones HTTP/BD y 17 en Chrome de Estructura y formularios sobre MariaDB. También se probó la PWA en Chrome. |
| `--phase5` | 1690 comprobaciones HTTP/BD de operaciones en MySQL 8, incluidos indicadores y metas. |
| `node tests/pwa-unit.js` | 16 comprobaciones de políticas y diferencias de activos. |

Con **1500 integrantes adicionales** la primera consulta devolvió 12 nodos del organigrama en **9,3 ms** y el alcance territorial se calculó en **11,5 ms** en MySQL 8 local. Son mediciones puntuales HTTP sobre el conjunto de prueba.

Chrome ejercitó temas claro y oscuro en anchos de 320 a 1920 px. El archivo de capturas incluye mapa, ficha nominal, niveles, organigrama con superior adicional, coordinación móvil, navegación por fichas, galería, ampliación, encuadre y configuración global.

## Actualizar la instalación de pruebas

1. Pausar las escrituras y los trabajadores. Respaldar la base de datos y el almacenamiento privado de forma consistente y conservar el código anterior.
2. Actualizar la rama `preproduccion-20261217` al commit de la entrega. Desde la raíz y con la configuración de pruebas, ejecutar `php database/migrate.php`. Sobre 047 se aplican 048 y 049. Comprobar que una segunda ejecución queda sin cambios.
3. Comprobar en PHP-FPM el soporte de GD con WebP, JPEG, PNG, Fileinfo y EXIF. Para recibir archivos de 25 MiB, revisar `upload_max_filesize=25M`, `post_max_size=30M` y `client_max_body_size 30m` en Nginx. Revisar también los límites de memoria por trabajador. Se admiten por defecto hasta 24 megapíxeles y 12 000 px por lado.
4. Publicar el conjunto de activos junto con `public/pwa-assets.js`. `php bin/build-pwa.php` debe reproducir la versión **f2e250ba61e5895b** con estos archivos. Reiniciar los servicios de pruebas y reabrir la aplicación para activar el trabajador actualizado.
5. Comprobar la visibilidad de Territorio con el administrador de una organización, activar la coordinación en un nivel y abrir una foto anterior junto a una nueva. Para revertir el esquema, restaurar la copia validada junto con su revisión de código.

## Límites y comprobaciones en destino

- Chrome se probó en escritorio y con tamaños móviles emulados. La captura física con cámara depende del dispositivo y del selector del sistema.
- HEIC y HEIF sólo se anuncian con conversor disponible. Se probó HEIC con la herramienta nativa de macOS. En Linux se requiere ImageMagick con decodificación HEIC y la ruta absoluta en `PERSON_PHOTO_MAGICK_BINARY`.
- Las consultas nominales requieren elección activa y vínculo oficial con la sección autorizada. Las localidades son una capa de referencia secundaria. La disponibilidad depende de la cobertura cartográfica publicada para cada estado.
- Las fotos históricas conservan su composición almacenada. El reencuadre opera sobre la versión completa disponible de cada fotografía.
- Las actualizaciones y restauraciones se ensayaron con instalaciones desechables. La instalación compartida de pruebas necesita aplicar las migraciones al desplegar el commit.
