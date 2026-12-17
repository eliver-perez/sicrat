# SICRAT · Etapa 4 de Encuestas, tareas y metas

Validación local con PHP 8.3.36, MariaDB 10.4.21 y MySQL 8.0.46. Los ensayos usaron bases desechables y datos ficticios.

## 1. Resumen de implementación

Encuestas, Tareas y Metas comparten una interfaz maestro-detalle. Encuestas reúne capturas, resultados, cobertura y evidencias. Tareas y Metas muestran seguimiento, avances, evidencias y sedes desde el registro seleccionado. Las acciones de cierre, cancelación y reapertura conservan sus permisos y generan historial.

## 2. Arquitectura de las interfaces

En escritorio, la lista usa el 35 % del espacio y el panel de seguimiento el 65 %. En pantallas pequeñas se abre un selector compacto sobre el detalle. La fila selecciona el registro y los botones de la fila conservan acciones propias. La pestaña activa, la versión, la búsqueda y las páginas se recuperan durante la sesión de la elección. Las peticiones llevan una secuencia de navegación que descarta las respuestas tardías.

## 3. Archivos principales

| Componente | Archivos |
| --- | --- |
| Encuestas | `SurveyService.php`, `SurveyResults.php`, `Exports.php` |
| Tareas y metas | `TaskService.php`, `GoalService.php`, `ApprovalTransitions.php` |
| Geografía y permisos | `WorkMap.php`, `BaseService.php`, `Catalog.php`, `OptionsService.php`, `Resources.php`, `OperationsController.php`, `CommonServicesController.php`, `app/Routes/api.php` |
| Interfaz | `app/Views/operations/index.php`, `form-dialogs.php`, `operations-workspace.css`, `workspace.js`, `work-survey.js`, `work-map.js` y los formularios de Operación |
| Componentes compartidos | `ux.js`, `event-maps.js`, `events.js`, `public/pwa-assets.js` |
| Verificación | `tests/etapa4.php`, `etapa4-volume.php`, `etapa4-browser.js`, ejecutores existentes y regresiones de Fase 5 |
| Entregables | Este informe y `SICRAT-Etapa4-capturas.zip` |

## 4. Migración

`20261213_019_encuestas_tareas_metas.php` se aplica con el ejecutor existente. Agrega el índice para el periodo de las capturas identificadas. `database/database.sql` conserva su contenido histórico.

## 5. Cambios en el modelo de datos

Las versiones guardan modalidad de privacidad y objetivo opcional. Las capturas identificadas nuevas registran sus instantes UTC. Los envíos anónimos guardan únicamente referencia de versión, comprobante sin secuencia, mes y respuestas. Las sedes públicas y publicaciones agregadas usan tablas compartidas. El historial de una meta conserva su cierre administrativo independientemente del valor calculado o registrado.

Las versiones que ya existían antes de migrar quedan en modo histórico agregado porque el modelo anterior carecía de clasificación de privacidad. Una nueva versión permite declarar su finalidad administrativa y elegir la modalidad de captura.

## 6. Componentes reutilizados

SicratUI aporta las tablas de selección, paginación, tarjetas, pestañas, acordeones, modales y ficha de Personas. `Selection` y el selector de Eventos se reutilizan en asignaciones y mapas múltiples. Leaflet usa `SicratMaps`; la edición de sedes reutiliza GPS, selección manual y catálogo público de la Etapa 2. Se mantienen Tailwind, Lucide, ApexCharts y Servicios del sistema.

## 7. Capturas ausentes

El escenario sintético recreó ocho capturas enviadas y una segunda versión publicada sin capturas. La consulta original filtraba por el identificador exacto de versión. Por eso devolvía cero filas desde la segunda versión, aunque las ocho seguían vinculadas a la primera. También se comprobó que un filtro por capturista puede producir una lista legítimamente vacía cuando el usuario sólo puede consultar sus propias aplicaciones.

El panel consulta la serie de forma explícita y el filtro por versión conserva la consulta exacta. Cada fila mantiene la referencia de su versión original, incluso al consultar o corregir. Los permisos se aplican a la versión y a la persona antes de paginar. La reproducción local confirma el fallo de consulta por versión. Los datos y estados de la instalación donde se reportó QA1212 quedan sin verificar.

## 8. Resultados y gráficas

La publicación fija cohortes mensuales por versión. Cuenta capturas completadas, respuestas válidas y omitidas. La selección múltiple usa como denominador las capturas que respondieron a la pregunta, de modo que la suma puede exceder el 100 %. Las fechas se agrupan por mes de la fecha respondida. La vista numérica presenta frecuencias por intervalos e identifica el intervalo modal. Texto breve y largo contribuyen a los conteos. Su contenido se consulta en la respuesta individual cuando la modalidad y los permisos lo permiten.

Se reservan las cohortes con menos de diez personas distintas o diez envíos anónimos, además de las distribuciones con celdas pequeñas. El filtro de fechas incluye meses íntegros de la publicación. La consulta de resultados y las exportaciones leen la misma publicación. ApexCharts se carga al entrar en Resultados y libera las gráficas al cambiar de vista o versión.

## 9. Versiones y estados

Se conserva el ciclo de borrador, aprobación, publicación y archivo. Crear una versión copia las preguntas y opciones de su origen. Una versión publicada mantiene su definición. Consultar y corregir una respuesta usa la versión aplicada. La corrección autorizada exige motivo y conserva el historial con control de revisión.

## 10. Exportaciones y Servicios del sistema

El ensayo dejó dos solicitudes CSV y otras solicitudes XLSX y PDF en estado pendiente. Ejecutar sólo `scheduler.php` mantuvo ese estado. El worker de exportaciones generó los archivos, actualizó su seguimiento y permitió descargarlos. Un ensayo adicional provocó un error de almacenamiento y recuperó el trabajo mediante el reintento de Servicios del sistema. El comportamiento local confirma la dependencia del worker, sin evidencia de la configuración o del estado del proceso que atendió las dos solicitudes originales de QA1212.

Los CSV incluyen versión, mes, capturas, respuestas válidas, omitidas, frecuencias y porcentajes. La autorización se comprueba al solicitar, generar y descargar.

## 11. Modalidades de tareas y metas

Una tarea individual conserva una asignación por persona. Una tarea colaborativa conserva sus subtareas y responsables. Los estados de cada asignación se actualizan por separado y la validación sigue usando Aprobaciones. La asignación múltiple comprueba los alcances de creación y edición y omite duplicados en reenvíos.

Las metas conservan sus modalidades individual, de equipo y general, su unidad y su origen manual o automático. La lista, las distribuciones y el detalle muestran el avance autorizado con las mismas reglas de cálculo. Las distribuciones activas o finalizadas aportan a la acumulación. Las canceladas conservan su historial y salen del cálculo del padre.

## 12. Cumplimiento y cierre de metas

Una meta activa con 100 % o más muestra que alcanzó su objetivo y sigue abierta. La cifra muestra el porcentaje real y la barra se limita visualmente al 100 %. La finalización requiere una acción autorizada con motivo, objetivo alcanzado y distribuciones activas resueltas. La reapertura permite ajustar el avance. El bloqueo por familia y la versión de cada registro protegen las actualizaciones concurrentes. El modelo de metas carece de un flujo de aprobación equivalente al de tareas.

## 13. Modales y acciones

Los formularios de creación mantienen visible el pie de acciones con desplazamiento limitado a los campos. La edición de preguntas usa acordeones, conserva los cambios y valida las dependencias al reordenar. El cierre de un formulario usado para editar o guardar se vincula a su propia solicitud y distingue el descarte de edición de la cancelación del registro. La prueba de navegador guarda una tarea y abre inmediatamente la edición de otra con un solo diálogo activo.

## 14. Mapas individuales y múltiples

Encuestas presenta bandas municipales publicadas al archivar cada versión. Tareas publica cobertura al completar y Metas al finalizar. Se usan intervalos de diez y se reservan los grupos inferiores a diez personas. Un mapa múltiple suma únicamente intervalos ya publicados. Las sedes físicas son puntos de actividades administrativas explícitamente registrados mediante GPS, selección manual o catálogo público. Los domicilios particulares no son fuentes de puntos. Las áreas sin polígonos oficiales se presentan en tablas.

## 15. Permisos y restricciones

Los nuevos endpoints conservan el aislamiento por elección y organización y verifican permisos de negocio y de archivos. Los resultados generales y la cobertura agregada requieren alcance amplio. Los envíos anónimos carecen de personas, usuarios, instantes individuales, domicilios y referencias públicas de respuesta. La acción de la ficha de Personas sólo ofrece encuestas administrativas identificadas. Los filtros de resultados operan sobre publicaciones estables y los archivos de resultados no contienen texto individual, respuestas identificables ni coordenadas de personas.

## 16. Pruebas automatizadas

La suite `--etapa4` cubre la regresión de ocho capturas, versiones, búsquedas, paginación, los ocho tipos de pregunta, valores omitidos, publicación, correcciones, evidencias, anonimato, aislamiento, recuperación de exportaciones, modalidades, cierre, reapertura y mapas. Dos procesos independientes comprueban los reenvíos de asignación y las revisiones concurrentes de avances.

## 17. Pruebas de navegador

Chrome emula 320, 390, 768, 1280 y 1920 px en claro y oscuro. Se revisaron diseño, selección móvil, capturas históricas, descarte de una respuesta HTTP tardía, gráficas, mapas, condición de meta al 100 %, cancelación y apertura consecutiva de modales. Las teselas y proveedores externos se bloquearon en la ejecución. Los archivos PNG del ZIP se obtuvieron con cuentas y datos ficticios. GPS de hardware y pantallas físicas requieren comprobaciones en dispositivos reales.

## 18. Rendimiento

Las mediciones incluyen autorización y consultas en el proceso PHP local. La lectura de capturas mide una página de 25 filas junto con sus indicadores. El CSV incluye el arranque del worker. Cada conjunto contiene tres preguntas y se repite sobre un conjunto de personas ficticias. Para tareas se cargaron subtareas sintéticas directas para medir volúmenes superiores al máximo de creación por formulario.

Cada celda muestra milisegundos en MariaDB / MySQL. Las pruebas se ejecutaron en macOS contra servidores locales y con otras suites en ejecución.

| Registros | Capturas e indicadores | Generar publicación | Leer resultados | Leer asignaciones | Detalle e indicadores de tarea | CSV en worker |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 100 | 7,28 / 4,26 | 10,70 / 15,47 | 2,37 / 2,21 | 4,91 / 3,77 | 17,75 / 5,92 | 113,24 / 92,69 |
| 500 | 14,72 / 5,44 | 17,98 / 9,83 | 3,97 / 2,17 | 4,63 / 2,32 | 16,21 / 5,69 | 92,82 / 108,65 |
| 1000 | 11,81 / 8,33 | 24,14 / 20,28 | 3,44 / 1,51 | 5,16 / 1,85 | 12,29 / 6,40 | 86,77 / 114,52 |
| 3000 | 24,08 / 15,75 | 77,64 / 91,93 | 2,19 / 1,66 | 25,90 / 1,74 | 42,85 / 7,06 | 115,60 / 82,64 |
| 10 000 | 65,99 / 44,51 | 453,62 / 812,36 | 31,22 / 1,27 | 60,15 / 8,21 | 90,89 / 9,78 | 147,38 / 72,79 |

La página de capturas e indicadores ejecutó 32 consultas en todos los volúmenes e incluyó la comprobación del alcance. Consultar la publicación ejecutó 17 consultas. Leer una página de asignaciones también ejecutó 17. Generar la publicación pasó de 43 a 122 consultas con lotes de 250 capturas. El pico de memoria PHP registrado fue de 8 MiB en ambas ejecuciones. Los dos motores usaron `ix_encuesta_resultados` en el plan de publicación y la clave primaria para la página simple de subtareas.

La corrida de navegador de MariaDB midió 54,72 ms para dos lotes de asignaciones concurrentes y 44,01 ms para dos avances concurrentes. Son tiempos de las dos operaciones juntas e incluyen el arranque de ambos procesos.

## 19. Regresiones

| Suite | Verificación |
| --- | --- |
| Etapa 4 con carga | 1 061 comprobaciones HTTP/BD en MariaDB y 1 060 en MySQL. Cada corrida incluyó 238 comprobaciones específicas de Etapa 4 |
| Etapa 4 con captura visual | 195 comprobaciones específicas en MariaDB y MySQL, 67 comprobaciones de Chrome y 39 PNG |
| Etapas 2 y 3, Servicios, Personas y Estructura | 1 735 comprobaciones HTTP/BD en MariaDB y 1 734 en MySQL. Chrome completó 34 comprobaciones de Eventos. Las regresiones incluyeron fotografías, domicilios, geocodificación, importación de participantes, permisos, respaldo y restauración |
| Dashboard | 1 150 comprobaciones HTTP/BD y 21 de Chrome en MySQL |
| PWA | 151 comprobaciones HTTP/BD, 72 de navegador y 40 de persistencia después de cerrar y reabrir Chrome sin red |
| Fases 5 a 7 y revisión posterior | 2 914 comprobaciones HTTP/BD en MariaDB en una corrida independiente. Una corrida posterior junto con Etapa 4 completó 3 112 comprobaciones HTTP/BD y 67 de Chrome |

No se observó el fallo intermitente de transferencia de contexto offline en la corrida aislada de la PWA. El antecedente documentado en la Etapa 3 sigue vigente.

Una corrida combinada de la revisión post Fase 7 y la Etapa 2 invalidó una sesión ficticia compartida. Las suites se ejecutaron por separado para confirmar sus resultados. Este problema pertenece a la composición de las pruebas.

## 20. Problemas corregidos durante la validación

La comprobación en Chrome detectó que una tabla reemplazaba los contenedores de gráficas y cobertura cuando compartían el mismo nodo. Se reutilizó la tabla dentro de su propio contenedor. Se ajustaron las reglas del selector móvil y el pie de acciones al comprobarlos en 320 px.

## 21. Límites pendientes

La publicación de resultados queda congelada por versión. Las correcciones o capturas posteriores siguen disponibles para la operación autorizada y no reescriben el corte. Los filtros agregados admiten meses completos para proteger la composición de los grupos. Una persona no tiene cuota individual en una encuesta anónima. El comprobante evita volver a guardar el mismo envío.

Las series históricas requieren clasificación antes de volver a admitir capturas identificadas. La cobertura anterior a la migración no se recrea automáticamente. Los registros estándar de las instalaciones desplegadas se revisarán cuando corresponda su actualización. Los horarios históricos conservan su semántica local. Queda para Etapa 7 normalizar la interpretación transversal de instantes en auditoría, aprobaciones, archivos e historiales antiguos.

## 22. Instalación local

1. Conserva la configuración de PHP 8.3 y las extensiones PDO MySQL, cURL, GD, mbstring, Zip y XMLReader.
2. En una base local desechable, ejecuta `php database/migrate.php` y confirma que la migración `019` quedó registrada.
3. Regenera los activos con `php bin/build-pwa.php`.
4. Ejecuta `php tests/integration.php --etapa4`. Agrega `--etapa4-volumen` para el ensayo de carga o `--browser` para las comprobaciones de Chrome.
5. Para validar las exportaciones locales, ejecuta `php bin/worker.php --type=exportacion --max=10` con el entorno desechable y revisa los trabajos en Servicios del sistema.

## 23. Recomendaciones para Etapa 5

Reutilizar el estado maestro-detalle, la paginación y el ciclo de modales en Peticiones e incidencias, manteniendo las reglas de acceso y seguimiento de esos módulos. Conservar ensayos de respuestas tardías y cierre consecutivo antes de ajustar sus vistas. Mantener pendiente cualquier actualización de instalaciones hasta la revisión de esta etapa.
