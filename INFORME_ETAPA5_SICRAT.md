# SICRAT · Etapa 5

## 1. Resumen de implementación

Peticiones e incidencias comparten una pantalla maestro-detalle con seguimiento en línea, filtros paginados, indicadores y mapa dentro de la misma URL. Interacciones conserva su ficha cronológica y permite consultar una tabla, sus indicadores y la cobertura de las actividades administrativas. Los módulos usan la elección y el alcance de la sesión.

## 2. Arquitectura de las interfaces

En escritorio, la lista y el detalle de Peticiones e incidencias parten de una distribución 35/65. En anchos reducidos se usa el selector compacto y el panel se consulta en una sola columna. La vista Mapa amplía el espacio geográfico y mantiene el detalle disponible. La búsqueda, los filtros, la página, el registro seleccionado, la vista, las secciones abiertas y la posición del mapa se guardan por usuario, elección y módulo en la sesión del navegador.

Interacciones usa una tabla paginada y la ficha común porque una interacción es una actividad individual y su historial se limita a la creación y a las evidencias disponibles. La tabla deja más espacio para tipo, resultado, fecha y usuario de registro.

## 3. Archivos principales

| Área | Archivos |
| --- | --- |
| Consultas y métricas | `RecordQuery.php`, `RecordIndicators.php`, `RecordMap.php`, `RecordLocation.php`, `OperationalTime.php` y `Exports.php` en `app/Services/Operations` |
| Flujos y autorización | `CaseService.php`, `InteractionService.php`, `CaseCategories.php`, `BaseService.php`, `Context.php`, `ApprovalTransitions.php`, `AuditService.php`, `OperationsController.php` y `app/Routes/api.php` |
| Interfaz | Vistas `app/Views/operations`, `records.js`, `record-map.js`, formularios compartidos, `records.css`, `ux.js`, componentes Lucide y `persons/points-map.js` |
| Pruebas y construcción | `tests/etapa5.php`, `tests/etapa5-browser.js`, `tests/etapa5-volume.php`, integración, escritor concurrente y `public/pwa-assets.js` |

## 4. Migración

`20261213_020_atencion_operativa.php` incorpora columnas opcionales, controles de referencia para la procedencia municipal e índices de contexto y fecha en casos. La migración es aditiva. Los registros anteriores conservan sus textos, ubicaciones y fechas originales.

## 5. Modelo de datos

Los casos pueden guardar asunto, referencia física, municipio declarado de procedencia y fecha de registro UTC. El asunto se deriva visualmente de la descripción cuando el campo está vacío. Interacciones guarda por separado el instante de la actividad y el de captura. Las sedes registran coordenadas, origen, precisión, verificación, obtención y atribución. El historial canónico agrega el instante UTC, el estado resultante y la marca de asignación. La auditoría conserva el instante de la misma escritura.

## 6. Componentes reutilizados

Se reutilizaron la paginación de Operación, selectores y tablas de SicratUI, el patrón móvil y el control de cambios pendientes de `workspace.js`, Lucide, SicratMaps, los mapas de puntos de Personas, Leaflet y el selector de ubicación de Eventos. Las evidencias usan Archivos protegidos. Las exportaciones pasan por el scheduler, el worker y el generador común.

## 7. Peticiones e incidencias

La búsqueda combina folio, asunto y descripción. La búsqueda por persona se habilita con alcance administrativo amplio sobre el módulo y Personas. Los filtros de categoría, prioridad, estado, periodo y responsable se aplican en el servidor. Incidencias también permite filtrar por su tipo histórico. Las tablas muestran el asunto abreviado y el detalle conserva la descripción completa. En anchos reducidos, el listado agrupa la categoría y la prioridad debajo del asunto.

## 8. Seguimiento y transiciones

El flujo conserva los estados Abierta, En atención, Requiere corrección, Pendiente de validación, Cerrada y Cancelada. Asignación y reasignación usan la acción autorizada existente y registran motivo y responsable. Solicitar información usa el cambio a Requiere corrección. El cierre directo registra la resolución. Cuando se requiere validación, una devolución permite continuar en corrección y una aprobación formaliza el cierre. El cierre formal impide que una edición vuelva a abrir el registro. La cancelación exige motivo y confirmación explícita en la interfaz.

## 9. Administración de categorías

Las categorías editables de casos conservan UUID y alcance por organización, elección y módulo. La administración incluye nombre, descripción, activación, desactivación y cantidad de registros visibles asociados. Los nombres duplicados se rechazan en el catálogo de la misma elección. Las categorías desactivadas permanecen ligadas a sus registros. Los tipos funcionales de Incidencias siguen usando su catálogo global y sus códigos originales.

## 10. Ubicación física

Los formularios permiten capturar un punto manual, GPS o sede pública verificada del catálogo. La referencia física puede existir sin coordenadas y se captura por separado del solicitante. La precisión aproximada se muestra mediante texto y símbolo. Un cambio de referencia pone la ubicación previa en revisión y la retira de los marcadores hasta que se revise. Reemplazar o retirar una ubicación verificada requiere confirmación. La captura manual y por GPS exige confirmar que el lugar es público.

## 11. Lista, mapa y selección múltiple

Los filtros se comparten entre las dos vistas. El selector admite búsqueda, selección de coincidencias, retiro individual y limpieza, con un máximo de 500 opciones. El mapa consulta el área visible y representa hasta 600 registros por consulta. La agrupación mantiene folios distintos y permite consultar los registros de una coordenada compartida. La ficha emergente muestra un resumen operativo, con categoría o tipo, estado, prioridad y fecha donde corresponda. El asunto libre, el solicitante y los datos de contacto se mantienen en el detalle autorizado.

## 12. Indicadores y tiempos de atención

| Indicador | Fuente y cálculo |
| --- | --- |
| Total y estados | Registros de la elección y el alcance que coinciden con los filtros. Cada registro cuenta una vez en su estado actual |
| Sin responsable | Casos filtrados con responsable nulo |
| Resolución | Casos formalmente cerrados divididos por el total filtrado una vez descontadas las cancelaciones. Un conjunto sin casos elegibles muestra un valor vacío |
| Primera atención | Segundos entre el registro UTC y el primer seguimiento o paso registrado a En atención |
| Asignación | Segundos entre el registro UTC y la primera asignación registrada, incluida la captura con responsable |
| Resolución y cierre | Segundos hasta el cierre directo o la aprobación del cierre. Se calcula para casos formalmente cerrados |
| Antigüedad | Segundos desde el alta hasta el instante actual para registros abiertos, en atención, en corrección o en validación |
| Promedio y mediana | Media aritmética y valor central de duraciones válidas. Con tamaño par, la mediana promedia los dos valores centrales |
| Ubicaciones | Registros filtrados con punto guardado, sin punto o pendiente de revisión. Las ubicaciones representadas cuentan los registros que devuelve el mapa en el área visible |
| Distribución y evolución | Conteos por categoría o tipo y mes civil de registro o actividad |

Los tiempos se calculan en SQL con fechas UTC. Se excluyen los registros sin instante canónico y los eventos con fechas anteriores al alta o posteriores al momento de consulta. El modelo actual formaliza la resolución y el cierre en el mismo evento, por lo que ambos tiempos coinciden. No hay plazo de atención para determinar vencimientos.

## 13. Interacciones

La ficha conserva persona, tipo, resultado, notas, elecciones, usuario de registro, fecha de actividad, fecha de captura y evidencia autorizada. Los filtros incluyen texto, persona cuando procede, tipos, periodo y cuenta que registró. La ficha compartida de Personas continúa ofreciendo los accesos rápidos y la tarea vinculada conserva su confirmación explícita para completar una asignación.

## 14. Pestaña Acciones

La pestaña provenía de la ficha genérica de Operación. Interacciones ofrece alta, lectura cronológica y evidencias por permisos. La edición directa sigue restringida y la pestaña Acciones se oculta.

## 15. Tipos de interacción

El catálogo existente es global y fijo, con referencias usadas por otros flujos operativos. La captura y la consulta ahora consumen sus ocho tipos reales. Se preservan sus códigos internos y sus referencias históricas.

## 16. Cobertura territorial

La cobertura física usa el municipio de las sedes públicas verificadas. La procedencia municipal de casos usa el dato declarado explícitamente. Para ambas señales, el alcance amplio accede a bandas de diez registros de la elección, excluidas las cancelaciones y sin segmentación por filtros de persona. En Interacciones, publicar un municipio requiere por lo menos diez personas distintas. Las ubicaciones manuales y GPS se muestran como puntos autorizados y la tabla territorial usa las referencias del catálogo. No se añadieron límites, domicilios ni centroides.

## 17. Zonas horarias

La reproducción usó el instante ficticio `2026-12-13T15:41:58Z`. PHP en `America/Mexico_City` produjo `09:41:58`. La conexión configurada en `+00:00` devolvió `15:41:58` mediante `NOW()`. El código previo guardaba `date()` para la fecha principal y `NOW()` para historial y auditoría. En columnas `DATETIME`, estos valores se almacenan como cadenas de hora civil y el navegador los mostraba sin indicación de origen.

Las nuevas escrituras conservan UTC y la API serializa los instantes con `Z`. La capa de presentación usa `APP_TIMEZONE` y toma Ciudad de México si no se configura otra zona. Las pruebas cubrieron cambio de día, verano e invierno de Tijuana y rechazo de horas inexistentes. Los registros históricos siguen mostrando el valor original cuando el instante exacto es incierto. La unificación de relojes y vencimientos del resto del sistema pertenece a la Etapa 7.

## 18. Permisos e integridad

API, indicadores, mapa y exportaciones parten del mismo predicado de negocio. Las exportaciones cruzan además el alcance propio del generador. Las consultas de evidencias aplican el permiso de Archivos y el de lectura del registro dentro de la elección. La ficha de Persona se enlaza sólo si la consulta individual está autorizada. Las modificaciones usan transacciones y bloqueo de fila. La interfaz envía la versión observada para detectar cambios concurrentes.

## 19. Exportaciones

Los filtros de lista se aplican también al generador. Peticiones e incidencias exportan los campos de gestión del reporte. Interacciones exporta la fecha de actividad, tipo, usuario de registro y estado. El archivo omite contactos, coordenadas domiciliarias, personas atendidas y notas libres. Se comprobaron solicitud, ejecución y descarga de CSV, Excel y PDF, además del reintento de un CSV fallido en Servicios del sistema.

## 20. Servicios para Estadísticas e indicadores

`RecordQuery` concentra los filtros y el predicado de autorización. `RecordIndicators` devuelve totales, distribución, evolución mensual y métricas de duración. `RecordMap` devuelve puntos autorizados y tablas de cobertura. En Interacciones se diferencian actividades y personas únicas con alcance administrativo, y se cuentan actividades con evidencias activas cuando existen permisos de archivo. El modelo de Interacciones carece de un flujo de seguimiento posterior, por lo que el indicador sólo cuenta eventos de seguimiento si existen en el historial autorizado.

## 21. Pruebas automatizadas

El lote sintético contiene 21 peticiones, 16 incidencias y 51 interacciones. Incluye categorías activas e históricas, coincidencia de coordenadas, evidencias, estados, autorizaciones, cambio de referencia física, posiciones manuales, GPS y de catálogo. Se comprobaron el rechazo de una ubicación privada, la protección de una ubicación verificada, exportaciones y su reintento. Dos procesos con conexiones independientes enviaron el mismo cierre y dejaron un único evento.

## 22. Navegador

Verificación en Chrome con cinco anchos emulados de 320, 390, 768, 1280 y 1920 px, en temas claro y oscuro. Las teselas y los proveedores externos se bloquearon durante estas pruebas. Las capturas identifican exclusivamente datos ficticios y sedes públicas. GPS se verificó por emulación en Chrome. El ZIP contiene 28 PNG de la corrida de MariaDB con 51 comprobaciones de Chrome. MySQL completó una corrida de 30 comprobaciones de Chrome. [Capturas de la Etapa 5](SICRAT-Etapa5-capturas.zip).

## 23. Rendimiento

Los volúmenes se midieron con PHP 8.3, bases locales desechables, consultas parametrizadas y páginas de 25 registros. El archivo `etapa5-volumen.json` de cada ejecución contiene tiempos, memoria, número de consultas y el plan completo. Los datos de volumen mezclaron casos abiertos y cerrados, fechas canónicas, eventos de historial y coordenadas coincidentes.

Los valores de la tabla son milisegundos en MariaDB 10.4.21 / MySQL 8.0.46. Ambas instancias se ejecutaron en macOS con PHP 8.3.36 y carga concurrente de otras suites.

| Registros | Página | Búsqueda | Filtros | Indicadores, series y tiempos | Detalle | Historial | Mapa | Lectura para exportación | CSV en worker |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 100 | 1,79 / 1,22 | 1,47 / 0,77 | 1,34 / 0,90 | 6,16 / 3,20 | 3,77 / 2,13 | 1,28 / 0,70 | 2,40 / 1,57 | 4,64 / 3,11 | 74,55 / 60,57 |
| 500 | 1,33 / 1,03 | 1,64 / 1,24 | 1,13 / 0,94 | 11,97 / 8,67 | 4,70 / 2,43 | 1,66 / 1,25 | 3,63 / 3,29 | 7,98 / 5,57 | 90,44 / 71,33 |
| 1 000 | 1,60 / 1,03 | 2,55 / 1,98 | 1,58 / 1,27 | 22,19 / 17,30 | 3,73 / 2,97 | 1,47 / 1,04 | 5,38 / 4,97 | 9,85 / 9,14 | 99,50 / 99,51 |
| 3 000 | 1,87 / 1,00 | 2,91 / 1,67 | 1,64 / 1,08 | 62,55 / 40,90 | 3,77 / 2,03 | 1,22 / 0,85 | 12,93 / 10,89 | 19,03 / 16,06 | 143,32 / 152,46 |
| 10 000 | 24,15 / 1,24 | 25,09 / 7,11 | 2,75 / 0,96 | 313,91 / 143,45 | 3,55 / 1,97 | 1,25 / 0,66 | 33,30 / 32,59 | 391,39 / 312,43 | 1 178,07 / 1 035,77 |

El pico de memoria del proceso de medición fue de 8 MiB. La página, búsqueda y filtros usaron 8 consultas cada uno. Los indicadores, series y tiempos usaron 11 en conjunto. El detalle, historial y mapa usaron 30, 10 y 9 respectivamente. La lectura para exportación pasó de 29 a 69 consultas al recorrer lotes de 250. La duración del CSV incluye el arranque del worker.

El plan de búsqueda parcial usó el índice por organización y ordenamiento en MariaDB. MySQL recorrió la clave primaria de atrás hacia delante. Los patrones con comodín inicial recorren registros del contexto. En el volumen de 10 000 casos la agregación de historial y el CSV fueron las operaciones de mayor duración.

## 24. Regresiones

| Suite | Resultado |
| --- | --- |
| Etapa 5 y rendimiento | 1 094 comprobaciones HTTP/BD en cada motor. 272 específicas de Etapa 5 con los cinco volúmenes |
| Etapa 5 y navegador | 1 064 comprobaciones HTTP/BD en MariaDB, incluidas 241 de Etapa 5, y 51 comprobaciones de Chrome. MySQL completó 1 060 comprobaciones HTTP/BD y 30 de Chrome |
| Etapa 5 y formatos finales | 1 063 comprobaciones HTTP/BD en MariaDB, con 241 específicas de Etapa 5 |
| Etapas 2 a 4 | 1 298 comprobaciones HTTP/BD en MariaDB y 1 539 en MySQL junto con Etapa 5. Incluyeron Personas, fotografías, domicilios, Estructura, Eventos, importación, Encuestas, Tareas, Metas, mapas, geocodificación y Servicios |
| Fases 5 a 7 y revisión posterior | 2 916 comprobaciones HTTP/BD en MariaDB, con aprobaciones, permisos, archivos, exportaciones, respaldo y restauración |
| Eventos y brigadas en navegador | 1 023 comprobaciones HTTP/BD y 34 de Chrome en MySQL |
| Dashboard | 186 comprobaciones HTTP/BD en MariaDB y 21 de Chrome en una ejecución aislada |
| PWA | 151 comprobaciones HTTP/BD en MariaDB y 72 de Chrome en una ejecución aislada. También se ejecutó la suite de persistencia |
| Pruebas unitarias | 29 comprobaciones PHP, 16 de frontend de Fase 2 y 16 de políticas y deltas PWA |

La corrida combinada de Dashboard y PWA en MySQL detuvo la prueba de persistencia porque Chrome no reinició su perfil. La ejecución aislada de PWA en MariaDB completó la persistencia y los flujos de cifrado y aislamiento. Se conserva el antecedente del fallo intermitente de transferencia offline entre pestañas.

## 25. Problemas encontrados y corregidos

Se reprodujo la diferencia de relojes de QA1212. También se verificaron la exclusión de respuestas tardías, el cierre y la liberación de Leaflet al volver a Lista, y la edición o retiro explícito de una sede verificada. La regresión de vencimientos de aprobación ya dependía de la zona de la sesión de base de datos. Con MariaDB en UTC reprodujo un fallo ajeno a los módulos de esta etapa y pasó al alinear esa instancia desechable con la hora civil que emplea el flujo histórico.

## 26. Limitaciones pendientes

- El historial legado sin instante canónico queda fuera de las métricas de duración. Los estados históricos no se traducen en eventos retrospectivos.
- La cobertura geográfica queda acotada al catálogo de sedes verificadas y al municipio declarado en los casos. La vista de puntos mantiene el límite de consulta y solicita acercar el mapa si se supera.
- Sigue pendiente validar GPS y visualización en dispositivos físicos. Las pruebas de esta etapa usaron Chrome emulado.
- Se conserva el antecedente del fallo intermitente de transferencia de contexto offline entre pestañas, el problema de sesiones compartidas entre suites combinadas y la prueba simulada de Usuarios pendiente desde la Etapa 2.

## 27. Instalación local

1. Configurar las credenciales de una base local desechable y usar PHP 8.3 con PDO MySQL, cURL y GD.
2. Configurar `APP_TIMEZONE` con una zona IANA cuando la instalación use una zona distinta de Ciudad de México.
3. Ejecutar `php database/migrate.php` y `php bin/build-pwa.php`.
4. Ejecutar `php tests/integration.php --etapa5`, añadir `--browser` para Chrome o `--etapa5-volumen` para la medición. La suite crea su propia base desechable y deja artefactos en el directorio temporal que informa al finalizar.

## 28. Etapa 6

Reutilizar los predicados de Operación y las definiciones de métricas descritas. Cotejar procedencia y cobertura con claves oficiales versionadas antes de incorporar geometrías territoriales. Conservar la lectura histórica cuando no exista una clave oficial comprobada.
