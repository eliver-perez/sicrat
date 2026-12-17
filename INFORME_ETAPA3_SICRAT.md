# SICRAT · Etapa 3 de Eventos y brigadas

13 de diciembre de 2026.

## 1. Resumen

Eventos y brigadas permite gestionar invitaciones, registrar asistencias, importar archivos, administrar tipos y consultar sedes y cobertura territorial. Brigada conserva su identidad como tipo de evento. La Etapa 3 se ensayó con bases desechables y registros ficticios. La actualización de las instalaciones desplegadas queda para la consolidación.

## 2. Interfaz

El escritorio presenta un panel maestro y otro de participantes, aproximadamente 35/65. El panel izquierdo filtra por nombre, tipo, estado e intervalo de inicio. En móvil, el evento activo funciona como selector sobre la ficha y el listado se despliega cuando se necesita. Los participantes tienen filtros y paginación propios. La sesión del navegador recuerda el contexto por cuenta y elección. Las respuestas de una selección anterior se descartan si llega a estar activo otro evento. Consulta general, seguimiento, evidencias y ficha de Persona usan los flujos compartidos.

## 3. Archivos

| Área | Cambios de esta etapa |
|---|---|
| Operación | `EventService.php`, `EventParticipants.php`, `EventImport.php`, `EventLocation.php`, `EventMap.php`, `Selection.php`, `Context.php`, `Exports.php`, `OperationsController.php` y rutas de la API |
| Servicios e identidad | `PersonImportService.php`, `PersonImportRepository.php` y `WorkerService.php` |
| Interfaz | Vista de Operación, scripts compartidos de Operación, `events.js`, `event-selection.js`, `event-maps.js`, `event-import.js`, `events.css`, componentes SicratUI y Lucide y manifiesto estático de la PWA |
| Compartidos | Selector de ramas de Estructura y mapa Leaflet de Personas |
| Verificación | `tests/etapa3.php`, `tests/etapa3-writer.php`, `tests/etapa3-browser.js` y los ejecutores existentes |

<details>
<summary>Inventario por ruta</summary>

**Archivos nuevos**

- `app/Services/Operations/EventImport.php`, `EventLocation.php`, `EventMap.php`, `EventParticipants.php` y `Selection.php`.
- `database/migrations/20261213_018_eventos.php`.
- `public/assets/css/events.css` y `public/assets/js/operations/event-import.js`, `event-maps.js`, `event-selection.js` y `events.js`.
- `tests/etapa3.php`, `tests/etapa3-writer.php` y `tests/etapa3-browser.js`.
- `INFORME_ETAPA3_SICRAT.md` y `SICRAT-Etapa3-capturas.zip`.

**Archivos actualizados**

- `app/Controllers/OperationsController.php`, `app/Routes/api.php` y `app/Views/operations/index.php`.
- `app/Services/Operations/Context.php`, `EventService.php` y `Exports.php`.
- `app/Services/Common/WorkerService.php`, `app/Services/PersonImportService.php` y `app/Repositories/PersonImportRepository.php`.
- `public/assets/js/operations/core.js`, `details.js`, `forms.js` e `index.js`.
- `public/assets/js/structure/map-branches.js`, `public/assets/js/persons/map.js`, `public/assets/js/ux.js`, `public/assets/js/lucide-components.js` y `public/pwa-assets.js`.
- `tests/integration.php`, `tests/phase3-browser.js`, `tests/README.md`, `database/migrations/README.md` y `README.md`.

</details>

## 4. Migración

`20261213_018_eventos.php` añade descripción, clasificación estable de Brigada y autorización de importación a los tipos. Añade metadatos de sede al evento, vínculo administrativo de Persona, una clave única para reintentos de externos y la tabla de publicaciones territoriales. La misma migración vincula el área temporal de Personas con el evento y su trabajo. Conserva los eventos, coordenadas y participaciones históricos del esquema original.

## 5. Modelo de datos

Las participaciones históricas siguen usando `persona_proceso`. Las administrativas usan `persona_directa`, con FK a Persona. Cada fila se vincula por una sola de esas dos vías o corresponde a un invitado externo. Ambas referencias cuentan con unicidad por evento. El servicio toma el bloqueo del evento y comprueba ambas vías antes de escribir. El espejo histórico en `eventos_asistentes` se mantiene para los vínculos electorales existentes.

## 6. Selección múltiple

El selector permite marcar personas o eventos individuales, marcar la página, sumar todos los resultados de una búsqueda autorizada y retirar registros. Las búsquedas añadidas y sus exclusiones se reevalúan en servidor. Se paginan tanto el lado disponible como el seleccionado. La confirmación muestra el total antes de guardar operaciones numerosas o declarar asistencias comprobadas. Las personas vinculadas quedan fuera de las invitaciones nuevas.

## 7. Asistencia

La acción rápida registra la asistencia con fecha, hora y responsable. La edición permite corrección o cancelación de una participación con auditoría del estado anterior. El bloque presenta cantidad seleccionada y elegible y devuelve resultados por registro rechazado. Corregir una inasistencia o cancelación previa requiere la edición individual. Los externos permanecen diferenciados y su formulario sólo exige nombre al habilitarlo.

## 8. Arquitectura de importación

El asistente admite CSV y XLSX, con separador de CSV, hoja de XLSX, fila de encabezado y mapeo manual. La previsualización se procesa en tramos de hasta 100 filas. La confirmación encola el lote en Servicios del sistema, con entregas de hasta 100 filas. Cada fila y su resultado se confirman en la misma transacción que la participación y el alta de Persona cuando corresponde. El identificador de trabajo, el lease y el bloqueo de lote permiten retomar pendientes. El informe de incidencias se entrega como CSV en flujo, con la sesión y el ámbito vigentes.

## 9. Motor de Personas

Se reutilizan el lector CSV/XLSX, las validaciones de archivo y encabezados, el mapeo, el área temporal, la normalización, la inspección, las coincidencias internas y el alta de Persona. El asistente de eventos admite nombre, apellidos, código y señales de contacto opcionales. Para las altas sólo persiste el nombre y los apellidos. Teléfono y correo sirven para revisar coincidencias. Los datos normalizados y de revisión se limpian cuando concluye el lote. Los lotes sin confirmar caducan a las 24 horas. Los confirmados tienen siete días para la consulta operativa y recuperación. La auditoría conserva referencia de lote, evento, actor y resumen.

## 10. Coincidencias y duplicados

El código de Persona identifica una coincidencia inequívoca cuando pertenece a la organización y no presenta discrepancias. Nombres iguales requieren revisión. Un código repetido o una coincidencia de nombre y contacto en el mismo archivo se omite como duplicado. Las discrepancias se muestran para decisión explícita y los datos existentes se conservan. Si la identidad cambia antes del procesamiento, el worker la vuelve a comprobar. Un vínculo existente sólo puede pasar a `asistio` desde invitación o confirmación cuando el lote declara asistencia comprobada.

## 11. Finalización

La opción de cierre se ofrece para asistencia comprobada si terminó el periodo de un evento programado o en curso y el responsable puede editarlo. Se puede desmarcar. El worker comprueba que se registró o ratificó al menos una asistencia y que las incidencias y revisiones quedaron resueltas. Si la validación falla, deja el cierre pendiente. Los eventos futuros y cancelados quedan fuera de este flujo de cierre. El cierre manual y el automático usan la lógica y auditoría de Eventos.

## 12. Tipos

Configuración permite crear, renombrar, describir, activar y desactivar tipos y contar los eventos visibles que los usan. El ámbito de unicidad es la elección. Los tipos inactivos permanecen en eventos históricos. Un atributo estable preserva la clasificación de Brigada al renombrarla. La autorización de importación se administra con el permiso de tipos y alcance amplio. La edición de un evento existente permite declarar explícitamente su finalidad administrativa si usa control individual y un tipo autorizado.

## 13. Ubicación y mapas

La sede admite punto manual, GPS o copia explícita de una sede pública verificada del catálogo de la Etapa 2. Se conserva Lugar y los metadatos de procedencia, precisión, verificación y atribución. Para geocodificar una sede autorizada se utiliza el flujo de revisión existente del catálogo. Al mostrar un evento se leen sus coordenadas registradas. El mapa individual y el múltiple comparten Leaflet, leyenda, marcadores, capas de visibilidad, atribución y liberación de recursos.

La cobertura territorial se publica una vez para las asistencias con vínculo administrativo directo al finalizar el evento. Para cada municipio admisible, se presenta un intervalo de diez asistencias y se reservan los grupos por debajo de diez. La falta de territorio usa el mismo umbral. El mapa combinado suma publicaciones fijas, independientes de filtros y correcciones posteriores. La capa territorial se presenta como tabla de intervalos dentro del mapa. Las geometrías municipales y los puntos domiciliarios quedan fuera de esa capa.

## 14. Indicadores

La ficha distingue invitaciones y registros, confirmaciones, asistencias, pendientes, inasistencias, externos y porcentaje. El denominador excluye participaciones canceladas. El conteo agregado se presenta separado. El mapa distingue eventos, participaciones, personas únicas deduplicadas en SQL, asistencias y conteos agregados. Los indicadores de participación respetan el ámbito visible.

## 15. Componentes reutilizables

El selector de dos paneles usa la navegación, restauración de foco y presentación compartida con el selector de ramas de Estructura. La unión de búsquedas, referencias explícitas y exclusiones se construye en `Selection`. `SicratMaps` comparte Leaflet, geolocalización, redimensionamiento y limpieza. SicratUI aporta tarjetas, acciones accesibles, acordeones y selectores.

## 16. Permisos e integridad

Se conservan `eventos.ver`, `eventos.crear`, `eventos.editar`, `eventos.asistencia` y `eventos.administrar`. La generación de exportaciones requiere también `exportaciones.generar`. Importar requiere evento declarado administrativo o comunitario, tipo autorizado, permiso de asistencia sobre el evento y alcance de organización en `personas.ver` y `personas.importar`. Crear Personas requiere además `personas.crear` con ese ámbito. Cada entrega de cola relee los permisos del actor. La importación crea vínculos administrativos y conserva las ramas y asignaciones electorales existentes. La API de importación de Personas no puede abrir los lotes de un evento.

## 17. Pruebas automatizadas

La suite usa los registros QA1212 regenerados y ejecuta las migraciones hacia adelante en MySQL 8 y MariaDB. Cubre edición, estados, filtros, concurrencia con dos conexiones, idempotencia, validación, aislamiento, resultados, cierre, transacciones con fallo inducido, reanudación, umbrales y deduplicación. Los archivos sintéticos se generan en el directorio desechable del ensayo. Los ensayos finales se ejecutaron con PHP 8.3.36.

| Motor | Comprobaciones HTTP y de base de datos |
|---|---:|
| MySQL 8.0.46 | 1 059 totales, 236 de Etapa 3 con el lote de 3 000 filas |
| MariaDB 10.4.21 | 1 734 totales, 200 de Etapa 3 |

## 18. Pruebas de navegador

Chrome completó 34 comprobaciones de Etapa 3. Verificó el contexto ante respuestas tardías, los selectores, los campos de externos, la actualización de tarjetas, la previsualización de importación, los mapas y la configuración. Se ensayaron 320, 390, 768, 1280 y 1920 píxeles en ambos temas. El navegador de prueba bloqueó proveedores externos y teselas para que la verificación fuera local. Por esa razón, las capturas de mapa muestran marcadores y leyenda sobre el fondo de Leaflet.

[17 capturas y cinco archivos sintéticos](SICRAT-Etapa3-capturas.zip).

## 19. Rendimiento

El listado solicita hasta 25 filas por página en la interfaz principal. Las métricas de la ficha y del mapa se calculan en SQL. Las selecciones de todos los resultados sólo transmiten criterios y excepciones. El límite de mapa es de 3 000 puntos físicos por consulta. El asistente limita los archivos a 10 MB y 20 000 filas.

Mediciones de una ejecución local con PHP 8.3.36. La columna de lectura mide una página de hasta 25 filas e indicadores. La columna de invitaciones contiene el tiempo total HTTP de todos los grupos de hasta 500 referencias.

| Participantes | MySQL 8, invitaciones | MySQL 8, lectura | MariaDB, invitaciones | MariaDB, lectura |
|---:|---:|---:|---:|---:|
| 10 | 7 ms | 4 ms | 9 ms | 6 ms |
| 100 | 38 ms | 4 ms | 48 ms | 6 ms |
| 500 | 187 ms | 6 ms | 215 ms | 8 ms |
| 1 000 | 490 ms | 13 ms | 442 ms | 10 ms |
| 3 000 | 1 302 ms | 12 ms | 1 336 ms | 19 ms |

El CSV de 3 000 filas en MySQL requirió 5,32 s de carga, mapeo y revisión en tramos y 12,84 s de trabajo de cola, repartidos en 31 entregas. La memoria máxima del proceso ejecutor de MySQL fue de 8 MiB. El ejecutor de MariaDB, que incluyó restauración y las regresiones de la Etapa 2 y Estructura, alcanzó 20 MiB. Los tiempos corresponden a la carga de estas ejecuciones locales.

## 20. Regresiones

La verificación reutilizó los ensayos de Personas, fotografías, importación de Personas, alcances, Estructura, geocodificación, respaldos, restauración, servicios y PWA. Los activos estáticos se regeneraron con el constructor habitual. Las operaciones de Eventos requieren conexión.

| Regresión | Resultado |
|---|---|
| Servicios del sistema y restauración | 227 comprobaciones en MariaDB |
| Personas, geocodificación y restauración de Etapa 2 | 82 comprobaciones específicas en MariaDB. La regresión de MySQL 8 pasó 1 132 comprobaciones HTTP y de base de datos y 31 en Chrome. |
| Personas y Estructura | 403 comprobaciones específicas HTTP y de base de datos y 238 en Chrome, incluidos el selector de ramas, los mapas y la ficha compartida |
| Operación histórica | 548 comprobaciones HTTP y de base de datos |
| Dashboard | 100 comprobaciones PHP y 21 en Chrome |
| PWA en ejecución aislada | 151 comprobaciones HTTP y de base de datos, 72 en Chrome y 40 de recuperación persistente |
| Unidades y frontend | 29 en PHP, 16 de Fase 2, 16 de Fase 3, 15 de Fase 4, 16 de política PWA y 38 de realimentación y doble envío |

La ejecución combinada de Dashboard y PWA presentó un fallo intermitente al transferir el contexto offline entre pestañas. La repetición aislada de PWA con los activos finales pasó sus comprobaciones de transferencia, cifrado y persistencia. La regresión de restauración en MySQL pasó al usar sus binarios nativos mediante `MYSQL_CLIENT_BINARY` y `MYSQL_DUMP_BINARY`.

## 21. Correcciones durante la validación

La confirmación repetida del mismo lote devuelve una referencia de trabajo consistente. En escritorio angosto se compactaron tipo y estado dentro de la columna del evento para conservar las acciones legibles. Las asistencias nuevas guardan un instante UTC que se muestra en la zona configurada de SICRAT. El seguimiento y los lotes convierten instantes registrados por la base. La agenda y las asistencias históricas sin instante UTC conservan la hora local archivada.

## 22. Límites

Los mapas publican un solo nivel territorial y mantienen fijos los intervalos de un evento finalizado. Se requiere un catálogo oficial versionado de límites antes de representar polígonos. La comprobación móvil y GPS se hizo con emulación de Chrome. Queda pendiente verificar permisos y precisión de GPS en dispositivos físicos. La convención de fechas en vistas históricas ajenas a Eventos merece una revisión transversal, especialmente cuando sus filas mezclan el reloj de PHP y el de la base. Esta etapa conserva los valores históricos almacenados.

## 23. Instalación local

1. Configura la conexión hacia una base desechable y comprueba el destino antes de ejecutar `php database/migrate.php`. Deben estar disponibles las migraciones de Personas y Geocodificación de la Etapa 2.
2. Regenera los activos con `php bin/build-pwa.php`. Usa PHP 8.3 o compatible con PDO MySQL, Zip, XMLReader, mbstring, cURL y GD.
3. Habilita Eventos mediante la configuración existente. Para ensayar la importación, usa un tipo habilitado y un evento administrativo ficticio, con los permisos indicados.
4. Arranca el worker habitual. Para ensayar sólo esta cola, usa `php bin/worker.php --type=eventos_importacion --max=35 --seconds=60`.
5. Ejecuta `php tests/integration.php --etapa3 --browser`. Añade `--etapa3-volumen` para el lote sintético de 3 000 filas. Los resultados y archivos se guardan en el directorio temporal indicado por el ejecutor.

## 24. Etapa 4

Revisar con usuarios operativos la selección, el cierre de lotes con incidencias y el alcance geográfico publicado. Validar en Android e iOS el selector y el GPS. Decidir y versionar las geometrías territoriales públicas antes de dibujar áreas. Resolver la convención de instantes para auditoría transversal antes de ampliar el patrón a otros módulos.
