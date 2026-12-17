# Cierre temporal de la Etapa 7B

Base de trabajo: migración 045 y evidencias de `SICRAT-Etapa7B-evidencias.zip`. Este registro distingue la verificación de la entrega anterior de las pruebas de esta continuación.

## Matriz de cierre

| ID | Tabla, columna o propiedad | Escritor | Consumidor | Archivo y método | Defecto o cuestión concreta | Corrección necesaria | Prueba de aceptación | Estado | Evidencia | Última acción |
|---|---|---|---|---|---|---|---|---|---|---|
| T01 | `permisos.f_registro` | Migraciones de catálogo y SQL original | Catálogo administrativo y decisiones de acceso | PermissionRepository y AdministrationService::catalog | La marca de alta de catálogo conserva el origen de la sesión que la escribió | Mantener la marca histórica | Cotejo de escritores DDL y consultas de catálogo y autorización | No aplicable, con justificación | fuentes-campos.txt | Los lectores seleccionan permisos, alcance y atributos. La marca no interviene |
| T02 | `canales_contacto.f_consentimiento` | Sin escritor en aplicación. Fixtures ficticios | Elegibilidad y entrega de aviso externo | NotificationService::contact | La marca indica que el consentimiento del canal se documentó | Mantener la comprobación de presencia con canal verificado y permitido | Con y sin canal, revalidación al entregar | Verificado | mysql-consent-green.log y maria-consent-green.log | Prueba de Fase 4, 1 075 comprobaciones por motor |
| T03 | `consentimientos.f_registro` | Sin escritor en aplicación. Fixtures ficticios | Elegibilidad y entrega de aviso externo | NotificationService::contact | Una hora civil de otro origen podía dejar sin efecto una revocación posterior | Leer la última decisión registrada por ID descendente | Revocación con hora civil anterior y reautorización con hora igual. Verificar cola | Verificado | mysql-consent-red.log y ambas salidas consent-green | Se reprodujo el envío y se verificó su rechazo, incluso al entregar desde la cola |
| T04 | `personas_apoyo_historial.f_registro` | Esquema original | Sin referencias operativas | database/database.sql | Tabla histórica de apoyo | Preservar tabla y valor | Cotejo de referencias de aplicación | No aplicable, con justificación | fuentes-campos.txt | Sin escritores ni consumidores operativos |
| T05 | `personas_responsables.f_asignacion` | Esquema original y fixture | Ensayo de actualización de Fase 3 | phase3-migrations.php | Tabla histórica de responsables | Preservar valor de asignación | Comparación de fila previa y posterior en el ensayo de actualización | No aplicable, con justificación | fuentes-campos.txt y evidencia anterior de Fase 3 | La asignación actual usa las relaciones de Estructura |
| T06 | `personas_responsables.f_baja` | Esquema original y fixture | Ensayo de actualización de Fase 3 | phase3-migrations.php | Tabla histórica de responsables | Preservar valor de baja | Comparación de fila previa y posterior en el ensayo de actualización | No aplicable, con justificación | fuentes-campos.txt y evidencia anterior de Fase 3 | La baja actual usa las relaciones de Estructura |
| T07 | `geografia_fusiones.fecha` | Migración 011 | Ensayo de deduplicación | 20261017_011_catalogos_geograficos.php y geography-dedup.php | Marca SQL técnica de un archivo histórico de fusiones | Preservar marca y fila de procedencia | Cotejar relaciones, archivo y reejecución de 011 | No aplicable, con justificación | fuentes-campos.txt y prueba de deduplicación previa | Sin dependencia de un consumidor operativo |
| T08 | `incidencias.f_resolucion` | Cierre directo y resolución aprobada | Detalle de incidencia, historial, indicadores y auditoría | CaseService::detail, CaseService::close, ApprovalTransitions::apply, RecordIndicators | El detalle sólo exponía la marca civil de compatibilidad | Proyectar desde la primera transición de cierre UTC, que ya alimenta los indicadores, y conservar el dato anterior cuando es histórico | Comparar las dos transiciones con BD, detalle, historial y auditoría | Verificado | mysql-atencion-estadisticas.log y maria-atencion-estadisticas.log | Dos rutas verificadas por Etapa 5. El listado de Atención y su exportación muestran la fecha de recepción |
| T09 | `campanas_destinatarios.f_envio` | DDL original | Sin referencias operativas | database/database.sql | Marca reservada de envío de campañas | Conservar semántica y valor originales | Cotejo de referencias en código y migraciones | No aplicable, con justificación | fuentes-campos.txt | Mensajería y Notificaciones usan sus propios registros |
| T10 | `campanas_destinatarios.f_entrega` | DDL original | Sin referencias operativas | database/database.sql | Marca reservada de entrega de campañas | Conservar semántica y valor originales | Cotejo de referencias en código y migraciones | No aplicable, con justificación | fuentes-campos.txt | Mensajería y Notificaciones usan sus propios registros |
| T11 | `campanas_destinatarios.f_lectura` | DDL original | Sin referencias operativas | database/database.sql | Marca reservada de lectura de campañas | Conservar semántica y valor originales | Cotejo de referencias en código y migraciones | No aplicable, con justificación | fuentes-campos.txt | Mensajería y Notificaciones usan sus propios registros |
| T12 | `campanas_mensajes.f_registro` | DDL original | Sin referencias operativas | database/database.sql | Marca reservada de registro de campañas | Conservar semántica y valor originales | Cotejo de referencias en código y migraciones | No aplicable, con justificación | fuentes-campos.txt | Mensajería y Notificaciones usan sus propios registros |
| T13 | `estadisticas_publicaciones.fecha` | Publicación administrativa desde la migración 021 | Tabla de población y exportaciones de Estadísticas | Administrative::publish, Administrative::population | Instante UTC comprobable que se presentaba sin indicador de zona en el valor | Serializar ISO 8601 con Z y conservar corte civil independiente | Cotejar tabla con fila congelada al variar filtros. Revisar CSV, XLSX y PDF | Verificado | Bloque de formatos de Estadísticas | La fila congelada conserva el día civil y el instante ISO con Z en los tres formatos. La columna del PDF muestra el instante completo |
| T14 | `campanas_mensajes.programado_para` | DDL original | Sin referencias operativas | database/database.sql | Marca reservada de programación de campañas | Conservar semántica y valor originales | Cotejo de referencias en código y migraciones | No aplicable, con justificación | fuentes-campos.txt | Mensajería y Notificaciones usan sus propios registros |
| J01 | 42 contenedores JSON y anexos de historial | Productores por propiedad | API, vistas, trabajos, exportaciones y respaldo | Inventario temporal | Clasificación existente a nivel de contenedor | Registrar rutas y significado incluyendo contratos variables | Conciliar los 42 contenedores con sus productores y consumidores | Verificado | Inventario temporal, propiedades JSON e instantáneas de Auditoría | Coincidencia 42/42 y trazado por entidad y acción. Conservadas las instantáneas históricas |
| C01 | Personas, Estructura y Cartografía | Repositorios y servicios | API, mapa, listados, detalle, auditoría | Sección 19 del informe 7B | Cotejo transversal incompleto y reloj separado al sincronizar rol y nivel | Verificar las representaciones, preservar cuotas absolutas y compartir el instante de la transición | Operaciones controladas en ambos motores | Verificado | `*-c01-proyecciones.log`, `mysql-c01-chrome-repeticion.log` y evidencia anterior de nivel y rol | Cotejados mapa de Personas, proyecciones de transferencia, inventario y ficha cartográfica con UTC e históricos. Las exportaciones de datos de Personas y Estructura no incluyen campos temporales de negocio |
| C02 | Encuestas, Tareas y Metas | Servicios operativos | API, mapas, tablas, historial y exportaciones | Sección 19 del informe 7B | Cohortes y publicación de Encuestas dependían de la hora civil. Las Metas automáticas filtraban por la marca civil aun con UTC disponible | Aplicar la zona correspondiente, usar UTC cuando existe y preservar las filas históricas | Cruce marzo/abril, vigencia, recurrencia, publicación histórica y avance en detalle, listado y exportación | Verificado | `*-c02-listado-historico.log` y bloque C02 | Reprogramación estacional, publicación aprobada, archivo y reapertura de versión. El listado de Metas conserva la fecha inicial civil y presenta el alta por separado |
| C03 | Jornada, Casillas y Transporte | Servicios operativos | API, reportes, historial y exportaciones | Sección 19 del informe 7B | Riesgo de confundir instante, día efectivo y horario civil | Cotejar reportes y capturas | Operaciones ficticias con día e instante diferentes | Verificado en los flujos ensayados | `*-jornada-recursos-verde.log` y bloque de Jornada y Recursos | Confirmación efectiva histórica cotejada en listado, detalle, historial persistido y auditoría. Jornada regenera los nueve informes y conserva las columnas UTC de validación, historial y asignaciones |
| C04 | Finanzas e Inventario | Servicios de Recursos | API, listados, revisiones, estadísticas y exportaciones | Sección 19 del informe 7B | Varias altas tomaban otra referencia al registrar historial y auditoría | Reutilizar la marca de la fila creada y conservar la fecha efectiva | Comparar fechas, saldos, importes y cantidades | Verificado | `*-c04-formatos-recursos.log`, `*-recursos-contenido.json` y bloque C04 | Caja, revisiones, aprobación de merma y 36 descargas verificadas por motor |
| C05 | Autenticación, Administración y Auditoría | Servicios de sesión y administración | API, listados y visor de auditoría | Sección 19 del informe 7B | Presentación histórica y orden por confirmar | Cotejar registros de origen conocido y ambiguo | Cambio administrativo, sesión y permisos | Verificado | `*-c05-administracion*.log`, `*-nivel-rol.log` y evidencia de sesión recuperada | Cuenta, acceso y permisos con UTC o marca histórica. Auditoría conserva valores por clave y orden de registro |
| C06 | Dashboard y Estadísticas | Servicios de indicadores, notas y cortes | API, vistas y gráficos | Sección 19 del informe 7B | Diferencias posibles entre zona operativa y cliente | Verificar recordatorios y agrupaciones en cambio de periodo | Chrome con zona distinta y cotejo API/BD | Verificado para los escenarios de aceptación | `*-final-dashboard-pwa.log`, `*-final-corte-atencion.log` y bloque de formatos | Recordatorios con Chrome en Tokio, cortes, historial y casos de límite verificados en la regresión recuperada |
| E01 | CSV, XLSX, PDF y PNG | Servicios de exportación | Descarga directa, Servicios, Excel y visor | Sección 19 del informe 7B | Semántica y contenido por formato incompletos | Comparar con datos de operación y timestamp del corte | Inspeccionar contenido tabular y gráfico con fechas conocidas | Verificado | Bloque E01, cotejo de Eventos y Asistencias de R01 y manifiestos de contenido | Día, horario programado, corte y generación técnica cotejados. El paquete de cierre contiene 64 archivos de exportación por motor |
| S01 | Reloj SQL, valores predeterminados y conversiones | Web, CLI, workers y migraciones | Comparaciones y persistencia | Inventario de usos SQL | Dependencias de zona heredadas | Clasificar cada sistema de referencia y medir consultas modificadas | `+09:00`, `-08:00`, planes relevantes y filtros de límite | Verificado | Bloques de reloj SQL, Metas, caducidad y ordenamientos. Planes de cola, aprobaciones, auditoría y Atención del ZIP 7B | Completadas las comparativas y las fronteras en ambos motores. Las diferencias de planes y tiempos quedan documentadas |
| R01 | Migraciones, regresión y restauración final | Ejecutores de prueba | Aplicación restaurada y PWA | `tests/README.md` | Validar el árbol posterior a las correcciones | Reutilizar bases y perfiles aislados de ensayo con la matriz de motores | Ambos motores y relevo PWA si cambian activos | Verificado | `r01/{mysql,maria}/resultados.tsv`, `etapa7-restauracion.json` y `pwa/validacion-huellas-pwa.json` en el ZIP de cierre | 10 059 comprobaciones HTTP/BD por motor, de las cuales 1 581 corresponden al bloque final de restauración. Las 46 huellas del esquema y las 277 de PWA sustentan la reutilización de sus ensayos específicos |

## Estado al 17 de diciembre de 2026

- **Consolidación local verificada.** Los 24 criterios de la matriz quedaron verificados o documentados como no aplicables. Quedan las actividades de preproducción fuera de este cierre.
- Los bloques indican las corridas nuevas y recuperadas y preservan la secuencia de trabajo. El paquete de cierre incluye los registros, las muestras y los manifiestos de huellas. [Evidencias definitivas](SICRAT-Etapa7B-evidencias-cierre.zip)

### Bloque de formatos de Estadísticas

Se reutilizaron los archivos de `mysql-final-corte-atencion.log` y `maria-final-corte-atencion.log` del directorio local `/private/tmp/sicrat-7b-cierre.R5uIlP`. Se cotejaron contra el JSON que registra los valores leídos de BD y API para cada archivo.

| Motor | Día civil congelado | Publicación UTC | Corte del PDF | Generación del PDF |
|---|---|---|---|---|
| MySQL 8.0.46 | 2026-12-16 | 2026-12-16T21:21:59Z | 2026-12-16T21:22:00Z | 2026-12-16T21:22:00Z |
| MariaDB 10.4.21 | 2026-12-16 | 2026-12-16T21:21:52Z | 2026-12-16T21:21:52Z | 2026-12-16T21:21:53Z |

- CSV y XLSX conservan los dos valores de publicación y sus propios corte y generación UTC. El XLSX conserva el monto `1034.41` como número y el día de referencia como texto.
- Se renderizaron las páginas 1 y 3 de ambos PDF. Los encabezados y la columna de publicación muestran completas las marcas ISO.
- Los PNG de `*-final-atencion-estadisticas.log` miden 892 × 664. Ambos muestran 33 registros en diciembre y el corte UTC de la consulta representada. El ensayo de Chrome compara esa etiqueta con el corte de la vista.
- Huellas, rutas y valores extraídos en `sicrat-7b-verificacion.uic4e_wf/{mysql,maria}-exportaciones.json` del directorio temporal del sistema.

### Bloque de regresión recuperada

Resultados por motor, MySQL 8.0.46 y MariaDB 10.4.21, de `/private/tmp/sicrat-7b-cierre.R5uIlP`. El registro TSV conserva el intento fallido de Personas y Eventos. El fixture de cuota omitía el segundo argumento de `CommonRepository::insert()`. La llamada actual incluye `[]` y las repeticiones `*-final-personas-eventos-ok.log` pasan en ambos motores.

| Bloque | Comprobaciones por motor |
|---|---|
| Migraciones 001–045 | 35. Instalación limpia y actualizaciones desde 022 y 026 |
| Personas y Eventos, repetición | 1 126 HTTP/BD |
| Encuestas, Tareas y Cola | 1 044 HTTP/BD, con 10 de programación y 10 de cola a reloj fijo |
| Atención, Estadísticas y Cartografía | 1 412 HTTP/BD y 26 de Estadísticas en Chrome. La repetición de límites pasó 1 414 HTTP/BD |
| Jornada, Mensajería y Finanzas | 3 613 HTTP/BD |
| Restauración integral | 1 566 HTTP/BD. JSON con 29 archivos, 26 tablas, cinco versiones cartográficas y cinco comprobaciones HTTP en la aplicación restaurada |
| Dashboard y PWA | 298 HTTP/BD y 84 de PWA en Chrome |
| Relevo PWA | 52 HTTP/BD y 31 en Chrome. Migración desde 015, actualización y recuperación en el mismo perfil. El intervalo recuperado conserva exactamente 43 200 000 ms |

Las 277 huellas del manifiesto PWA actual coinciden con los activos. Los JSON de relevo identifican la versión `32b35adc5cbb0ead`. Las corridas recuperadas corresponden a la última compilación registrada antes de esta continuación.

### Bloque de Encuestas e inventario JSON

- Con las encuestas fijadas en Matamoros y la aplicación en UTC, un envío a las `2027-04-01T04:30:00Z` pertenece a marzo. MySQL reprodujo el corte incorrecto. Tras corregir los escritores y el agrupamiento, ambos motores publicaron marzo en los escenarios identificado y anónimo. Se comprobó el origen histórico sin UTC, la cohorte congelada y la coincidencia de la publicación de Encuestas con la tabla de Estadísticas.
- `php tests/integration.php --etapa4 --etapa7b-ops --etapa6` pasó 1 302 comprobaciones HTTP/BD por motor. Logs `*-encuestas-verde.log` y reproducción `mysql-encuestas-red.log` en `/private/tmp/sicrat-7b-selectiva.9krEva`. Las sesiones SQL fueron `+09:00` en MySQL y `-08:00` en MariaDB.
- La relectura del CSV, XLSX y PDF de esta corrida verificó que la fila de Encuestas presenta el mismo instante ISO en cada formato. Se volvieron a cotejar los campos de T13.
- Se documentaron las rutas JSON concretas de programación y vigencia, apertura de Jornada, confirmación de Transporte y días efectivos de Recursos. Los valores históricos se conservan como fueron registrados.

### Bloque de Jornada, Transporte y Recursos

- `php tests/integration.php --phase7 --jornada-media --jornada-assignments` pasó 2 948 comprobaciones HTTP/BD por motor. Evidencia en `*-jornada-recursos-verde.log` de `/private/tmp/sicrat-7b-selectiva.9krEva`.
- Transporte conserva la confirmación efectiva del `2024-02-29 23:45:00` en detalle y listado. El registro posterior comparte su UTC entre historial persistido y auditoría. El intento previo consultaba una ruta de historial genérica que Transporte no ofrece. Se ajustó la prueba para leer el historial persistido y cotejarlo con la auditoría.
- Los dos motores generaron los nueve informes de Jornada en PDF, XLSX y CSV. Los XLSX de validación, historial y asignaciones tienen 4, 19 y 23 filas respectivamente y declaran UTC en las columnas de fecha. La regresión prueba la apertura en zona IANA, el día electoral y dos intervalos distintos durante la hora repetida.
- Las altas de movimientos de inventario, pagos, reversiones de pago, transferencias de fondos, aportaciones y solicitudes de reembolso reutilizan el instante de la fila creada. Historial y auditoría de pagos y movimientos registran además el día efectivo. Los CSV de prueba conservan `2024-02-29` para el pago de `25.01` y la entrada de `10.000`, con los mismos valores en API y BD. Se conservaron saldos y existencias esperados. Huellas y filas extraídas en `*-reportes-recursos-jornada.json`.

### Bloque de reloj SQL

- `NOW()` permanece en la rama heredada de cola, silencios, caducidad de exportaciones y caducidad y purga de lotes de Personas. Las ramas con UTC canónico reciben su referencia por parámetro. Las migraciones históricas conservan sus escritores originales y sus huellas.
- El único valor predeterminado `CURRENT_TIMESTAMP` del esquema inventariado corresponde a `geo_territorial_versiones.importado`. La importación actual escribe explícitamente la marca civil y la canónica. PDO y los procesos CLI conservan la zona de sesión heredada.
- En 20 000 consumos ficticios con reloj fijo, Geocodificación devolvió 720 unidades activas, una reserva y 121 segundos de espera en `+09:00` y `-08:00` por motor. La fila en el límite exacto de 24 horas quedó fuera. El consumo accedió por `ix_geocodificacion_frecuencia`, la reserva por `ix_geocodificacion_gasto_lote` y el optimizador resolvió el mínimo de la espera. Quince muestras por consulta y zona. Mediana de consumo de 0.848–0.878 ms en MySQL y de 1.029–1.059 ms en MariaDB.
- Se conservaron el reloj UTC del motor para las cuotas y la política de sesión existente. Los resultados y planes completos están en `*-geocodificacion-plan-ok.log` de `/private/tmp/sicrat-7b-selectiva.9krEva`.

### Bloque de Estructura y acceso electoral

- El cambio directo de nivel y la promoción de Estructura pasan el instante de su transición a la sincronización del rol. El permiso efectivo, el control de jerarquía y el rollback siguen usando la transacción original.
- `php tests/integration.php --phase3 --level-role` pasó 959 comprobaciones HTTP/BD por motor. Se comparó el nivel de detalle y listado, y un único instante UTC en historial, auditoría estructural, auditoría de la cuenta y API de acceso electoral. Los escenarios de otra elección, rol manual, denegación y rollback permanecen cubiertos. Logs `*-nivel-rol.log` en `/private/tmp/sicrat-7b-selectiva.9krEva`.

### Bloque de restauración de esta continuación

- `php tests/integration.php --etapa7-restore` pasó 1 568 comprobaciones HTTP/BD por motor tras las correcciones de Encuestas, Recursos y Estructura. Los respaldos se restauraron en otro esquema del mismo motor con sus destinos privados de ensayo.
- Un intento de MariaDB se solapó con otro arranque de la misma instancia desechable. El lanzador de ensayo incorporó exclusión por motor y la repetición exclusiva pasó. Logs `mysql-restauracion-continuacion.log` y `maria-restauracion-continuacion-ok.log` en `/private/tmp/sicrat-7b-selectiva.9krEva`.

### Bloque de Metas automáticas

- El cálculo anterior asignaba al día de abril una tarea cuyo instante canónico pertenece al 31 de marzo en Matamoros. La prueba reprodujo el fallo en MySQL. El cálculo actual construye límites UTC semiabiertos desde el calendario de la meta y compara la hora civil original en registros históricos. El listado y el resumen conservan una consulta por indicador para cada lote.
- La exportación de Tareas y Metas selecciona los periodos que se solapan con el filtro, con los mismos límites civiles que sus listados. Para Metas reutiliza el cálculo del detalle. La prueba comprueba una meta iniciada el 30 que figura en la exportación del 31 y conserva su avance.
- `php tests/integration.php --etapa4 --etapa7b-ops --etapa6` pasó 1 304 comprobaciones HTTP/BD por motor con los cambios de Encuestas y Metas. Se aisló la zona del caso de Metas de la comprobación posterior de series diarias y mensuales. Logs `mysql-metas-red.log` y `*-metas-verde-ok.log` en `/private/tmp/sicrat-7b-selectiva.9krEva`.

### Bloque de Usuarios y Auditoría

- `php tests/integration.php --etapa7b-auditoria` pasó 94 comprobaciones HTTP/BD por motor. El alta y la última conexión de una cuenta canónica se proyectan al día civil operativo. La cuenta histórica conserva las horas originales.
- El filtro de Auditoría para el 29 de febrero usa el UTC canónico aunque su valor civil heredado indique marzo. Excluye el primer instante del día siguiente y ordena los eventos incluidos por ID descendente. Logs `*-auditoria-cuentas.log` en `/private/tmp/sicrat-7b-selectiva.9krEva`.

### Medición de S01. Avance por lote de Metas automáticas

El ensayo ejecutó el listado y el resumen de producción en el esquema 045 con 20 000 tareas completadas, aproximadamente un tercio históricas. Comparó la consulta capturada con el predicado civil anterior sobre las mismas metas generales y fuentes compatibles. Alternó el orden de ejecución, descartó dos rondas de calentamiento y registró once muestras por combinación. La tabla da las medianas en ms. Los JSON incluyen los planes completos y las muestras.

| Motor y zona SQL | 1 meta civil / mixta | 25 metas civil / mixta | 100 metas civil / mixta |
|---|---:|---:|---:|
| MySQL 8.0.46, +09:00 | 23.028 / 22.512 | 157.776 / 115.410 | 510.037 / 325.136 |
| MySQL 8.0.46, -08:00 | 22.418 / 22.008 | 160.870 / 119.880 | 521.796 / 331.538 |
| MariaDB 10.4.21, +09:00 | 30.717 / 30.426 | 122.120 / 125.749 | 435.492 / 447.965 |
| MariaDB 10.4.21, -08:00 | 30.215 / 29.942 | 124.114 / 127.300 | 441.155 / 461.740 |

- Ambos predicados devolvieron los mismos resultados compatibles. MySQL mantuvo el acceso por `PRIMARY` a Metas y materializó la fuente de Tareas con la misma estimación de 19 980 filas examinadas en el lote de cien. MariaDB mantuvo la forma de acceso y mostró un incremento de mediana de hasta 4.7 % en ese lote. Las diferencias observadas no justifican cambiar el esquema.
- Una consulta de avance y ocho SELECT totales para 1, 25 y 100 metas del indicador Tareas. Cinco consultas de avance para 15 metas de cinco indicadores. El resumen ejecutó 11 SELECT para 251 metas, con dos consultas de avance en lotes de 250 y 1. Se midieron listado y resumen, que usan el cálculo por lote. La ruta de exportación tiene su propio recorrido y aplica el permiso de descarga a cada cálculo.
- A las 04:30 UTC del 1 de abril, la tarea canónica pertenece al 31 de marzo en Matamoros y la fila sin UTC con la misma marca literal pertenece al 1 de abril. El primer instante UTC del día nuevo entra en abril. Lote y detalle dieron 1 y 2 para marzo y abril respectivamente, frente a 0 y 3 del cálculo civil, en las dos zonas de sesión de cada motor.
- Evidencia nueva en `{mysql,maria}-metas-lote-ajustado.log` y fuente reproducible `metas-lote.php`. El primer intento con red abierta falló al preparar el fixture por omitir la fecha obligatoria de la habilitación del módulo. La corrida registrada incluye esa fecha.

### Bloque J01. Contratos de Auditoría

Se cotejaron las 42 columnas JSON inventariadas con 42 contratos por ruta, más los anexos de historial. Se siguieron las llamadas a `AuditService::record`, los escritores indirectos de Operaciones, Recursos y Estructura y los lectores de JSON de Servicios, Dashboard y Mensajería. El [inventario temporal](INVENTARIO_TEMPORAL_SICRAT.md#instantáneas-de-auditoría) registra las propiedades temporales por entidad y acción, separa representación SQL UTC, hora civil e instante ISO, e identifica sus productores y consumidores. El cotejo aclaró, entre otros, las marcas previas de configuración del mapa, módulos y niveles, y el alcance material de la edición de gastos. No se ejecutó ninguna mutación de históricos.

### Bloque C01. Personas, Estructura y Cartografía

- La respuesta de edición del centro del mapa de Personas, la consulta administrativa y la inicial de la vista exponen el mismo instante ISO que BD y Auditoría. El valor anterior sin instante queda nulo. Las listas de transferencias e historial de Estructura exponen el UTC de la resolución ya cotejada.
- El inventario cartográfico entrega alta, publicación y activación en ISO UTC. El mapa y la ficha GeoJSON conservan el corte y la extracción documentales. Con una fila ficticia sin alta canónica, el inventario conservó `2024-02-29 23:59:00` literalmente. Se restituyó el fixture antes de continuar.
- Los registros exportados de Personas, Participaciones y Estructura tienen campos de identificación, asociación y estado. El catálogo cartográfico entrega capas y metadatos documentales en JSON. Las cabeceras técnicas de los reportes comunes se verifican en E01.
- MariaDB completó 1 264 comprobaciones HTTP/BD y 30 en Chrome. MySQL completó las comprobaciones HTTP/BD de este bloque y escribió `etapa6b-api.json`. Chrome no abrió el puerto de DevTools en el intento concurrente. La repetición de navegador con MySQL se ejecuta por separado.

La repetición exclusiva de Cartografía en MySQL pasó 426 comprobaciones HTTP/BD y 30 en Chrome. El conjunto de Personas y Estructura de MySQL había alcanzado las 518 comprobaciones de Fase 3 y 97 de Etapa 2, además de la fase cartográfica completa antes del arranque fallido de Chrome. El registro API y las pruebas de Chrome quedan vinculados por motor en las evidencias.

### Bloque C02. Vigencia, reprogramación y alta de Metas

- Una tarea creada en Matamoros conservó su zona al editarla desde UTC durante el cambio estacional. Listado, selector del mapa, detalle y exportador coinciden en el periodo civil y el detalle y el listado dan el mismo límite UTC. La edición comparte marca con el historial.
- La nueva versión de una encuesta conservó los límites heredados y la zona. Se verificaron edición de borrador, publicación, archivo, selector cartográfico y reapertura, incluida la limpieza del instante de archivo. La aprobación por un tercero comparte UTC entre encuesta, paso, resolución e historial. El bloque de Fase 5 de ambos motores superó esa prueba. El ensayo combinado se detuvo luego en la exportación de Etapa 4 y se repitió con los bloques separados.
- Una prueba inicial reprodujo que el listado de Metas carecía de la marca de alta que proyecta el detalle. Se mantuvo el inicio civil en `fecha` y se expuso el alta en `fecha_registro` y `fecha_utc`. La fila histórica conserva el literal y UTC nulo. El primer ajuste proyectaba sobre la clave de inicio, y la comparación de fechas detectó esa sobreescritura.
- `--etapa4 --etapa7b-ops` pasó 1 049 comprobaciones por motor. Logs `*-c02-listado-historico.log`. La descarga real por formato se continúa en E01.

### Bloque C04. Finanzas e Inventario

- El historial de merma toma el instante de resolución de la aprobación. Se cotejó su valor con el paso aprobado, el historial y la auditoría del movimiento. En presupuestos, alta y revisión inicial comparten instante y la ampliación coincide con su historial.
- La recepción en el día efectivo `2024-02-29` aparece en listado e informe de caja. El corte de ese día incluye el ingreso de 500.00 y el pago de 25.01. Las regresiones conservan saldos, existencias, idempotencia y reversión.
- El conjunto de Recursos pasó 2 346 comprobaciones HTTP/BD por motor, 115 del bloque de artefactos. Se descargaron los 12 reportes en CSV, XLSX y PDF. Se leyeron las filas vinculadas con la API y las huellas de los 36 archivos por motor. Los PDF declaran el UTC de generación tomado de BD. En los formatos tabulares se conservan de manera literal las fechas de operación, vigencia y vencimiento.

### Bloque C05. Administración y Auditoría

La suite selectiva completó 99 comprobaciones HTTP/BD en cada motor. Además de cuentas, sesión y cambio de contraseña, cotejó permisos con UTC y sin UTC y verificó una instantánea de Tareas con dos horarios civiles distintos y proyección nula. MySQL serializa las claves JSON en un orden diferente a MariaDB. La primera aserción comparó el orden incidental de las claves y se ajustó para compararlas por nombre y valor. Los escritores y lectores de instantáneas se conservaron. Evidencia en `maria-c05-administracion.log` y `mysql-c05-administracion-ok.log`.

### Bloque E01. Contenido de exportaciones

- Encuestas, Tareas y Metas pasaron 1 082 comprobaciones HTTP/BD por motor, 33 de descargas y cronología técnica. Nueve archivos por motor conservan el periodo publicado, el horario de la tarea que abarca el día bisiesto o el periodo y avance de la meta. En los CSV y XLSX genéricos se verificaron las filas. El encabezado PDF identifica la generación UTC que guarda la exportación. Las fechas de solicitud, generación y archivo están en orden y el vencimiento cae a siete días absolutos.
- Se releyeron las tres ramas con fechas de Jornada desde las descargas previas. CSV y XLSX concuerdan en las marcas UTC de las 4 filas de validación, 19 de historial y 23 de asignaciones. Los PDF contienen las mismas marcas y el encabezado de generación. Se rindieron páginas de control de Recursos, Tareas e historial de Jornada y se verificó la legibilidad de sus fechas. El folio en la columna estrecha del PDF de Gastos puede partirse en dos líneas y conserva todos sus caracteres.
- Se reutilizaron el CSV, XLSX, PDF y PNG de Estadísticas, ya cotejados en ambos motores con el corte y las filas de origen. Personas y Estructura aportan datos sin fechas de negocio. Los datos cartográficos exponen sus días documentales en JSON.
- El primer ensayo operativo instanció el generador con la ruta privada por omisión y dejó dos CSV de la tarea ficticia en el directorio privado habitual. Se identificaron por UUID y contenido y se trasladaron al directorio temporal. La prueba ahora pasa explícitamente el almacenamiento desechable. La repetición válida es `*-e01-formatos-operacion-ok.log`.

### Bloque S01. Caducidad y primeras comparativas recuperadas

- Al revisar los archivos dejados por la sesión interrumpida, se encontraron dos corridas completas de `consultas-mixtas.php` en `/private/tmp/sicrat-7b-selectiva.9krEva/*-s01-consultas-mixtas.log`, con 20 000 filas por tabla, dos zonas SQL y 15 muestras por consulta y zona. La exportación y el lote de Personas quedan fuera en el límite exacto y siguen activos un segundo antes de expirar. La purga selecciona el lote vencido. En las filas canónicas se desplazó expresamente la marca civil para comprobar que decide el UTC. Los resultados compatibles de trabajos, respaldo base, descarga, lotes activos y predicado de purga coincidieron con el recorrido previo.
- Los ordenamientos de archivos, notificaciones y encuestas no dejaron una salida válida. El primer fixture omitió el código obligatorio de Persona y el intento con el código falló al limpiar Encuestas entre zonas por su relación de serie. Se conserva la evidencia de ambos intentos. El siguiente paso es reiniciar la preparación de este fixture con las referencias de serie nulas antes de eliminar las filas ficticias.

La corrección de limpieza se aplicó al ejecutor temporal `ordenamientos-final.php`. Las referencias de serie se anulan únicamente en los datos sintéticos después de medir cada zona. El lint PHP 8.3 pasó. Sigue la corrida en ambos motores.

El cotejo de relevo PWA pasó. Coinciden los 277 activos, la versión `32b35adc5cbb0ead` y las huellas del worker y del manifiesto con ambos resultados de Chrome. Las concesiones conservaron exactamente 43 200 000 ms y las mismas marcas de validación y caducidad al recuperarse. Evidencia `validacion-huellas-pwa.json`. Se reutilizan las dos corridas de relevo. El siguiente pendiente sigue siendo completar S01 y ejecutar las regresiones de R01.

### Bloque S01. Ordenamientos y planes conciliados

Los archivos `*-s01-ordenamientos-final.log` de `/private/tmp/sicrat-7b-selectiva.9krEva` contienen las corridas completas con 20 000 filas por tabla, 30 % históricas, dos zonas de sesión y 15 muestras por consulta y zona después de dos rondas de calentamiento. Se compararon los mismos primeros 26 identificadores de cada conjunto compatible. Los planes de archivos usan `ix_archivos_contexto` y la clave primaria de variante. Los de envíos conservan el índice de organización. Las encuestas conservan `ix_encuesta_contexto` y el ordenamiento por serie. Los dos primeros arranques bajo el sandbox no abrieron las instancias; las corridas con loopback autorizado pasaron.

Medianas en ms, versión civil / versión mixta. Las proyecciones y predicados medidos se aíslan de la autorización, la escritura de la purga y la generación de archivos.

| Consulta | MySQL +09:00 | MySQL -08:00 | MariaDB +09:00 | MariaDB -08:00 |
|---|---:|---:|---:|---:|
| Trabajos por estado | 14.564 / 15.147 | 14.066 / 14.405 | 25.538 / 25.939 | 25.764 / 26.141 |
| Respaldo base | 15.376 / 15.893 | 15.081 / 15.450 | 26.513 / 26.524 | 26.152 / 26.359 |
| Descarga de exportación | 0.050 / 0.059 | 0.166 / 0.188 | 0.078 / 0.083 | 0.164 / 0.168 |
| Lotes activos de Personas | 11.502 / 13.614 | 11.681 / 12.835 | 15.105 / 16.336 | 14.792 / 16.449 |
| Predicado de purga de lotes | 1.344 / 1.811 | 1.313 / 1.752 | 2.252 / 2.767 | 2.290 / 2.827 |
| Archivos | 22.795 / 23.231 | 22.531 / 23.132 | 42.337 / 43.019 | 41.660 / 41.557 |
| Envíos de notificaciones | 25.901 / 29.250 | 22.293 / 25.462 | 23.671 / 24.313 | 43.630 / 45.073 |
| Encuestas por serie | 37.883 / 38.260 | 63.831 / 81.683 | 38.321 / 38.677 | 57.720 / 61.760 |

La descarga conserva acceso por clave primaria y una fila estimada. La selección de lotes activos conserva el índice de usuario. El predicado de purga usa rango UTC, con unas 17 400 filas estimadas frente a unas 10 000 del predicado civil. Encuestas mostró el mayor incremento absoluto de esta muestra, de 17.852 ms en MySQL a `-08:00`, con el mismo acceso por contexto. Las consultas de ambos motores se midieron en el mismo equipo. Las cifras describen esta carga local sintética. Los planes vigentes de cola, aprobaciones, auditoría y series de Atención se recuperaron del ZIP inicial. Se conservan los índices y el esquema 045. Siguiente bloque, R01.

### Bloque R01. Regresiones del árbol final

El cotejo con `esquema-final.sha256` del ZIP original confirmó las 46 huellas de SQL base y migraciones. Los resultados de instalación limpia y actualización desde 022 y 026 conservan sus 35 comprobaciones por motor. Cada regresión actual también aplica el esquema en una base nueva y verifica la reejecución. Se reutilizan los ensayos específicos de migración y el relevo PWA. El siguiente pendiente es la primera regresión HTTP/BD en cada motor.

Los registros de las corridas nuevas se guardan en `/private/tmp/sicrat-7b-definitivo.zmouFd/r01/{mysql,maria}`.

- maria, personas-eventos. OK: 1136 comprobaciones HTTP/BD (10.4.21-MariaDB). Evidencia: `r01/maria/personas-eventos.log`. Siguiente: encuestas-tareas-metas.
- mysql, personas-eventos. OK: 1136 comprobaciones HTTP/BD (8.0.46). Evidencia: `r01/mysql/personas-eventos.log`. Siguiente: encuestas-tareas-metas.
- maria, encuestas-tareas-metas. OK: 1059 comprobaciones HTTP/BD (10.4.21-MariaDB). Evidencia: `r01/maria/encuestas-tareas-metas.log`. Siguiente: cola-concurrencia.
- mysql, encuestas-tareas-metas. OK: 1059 comprobaciones HTTP/BD (8.0.46). Evidencia: `r01/mysql/encuestas-tareas-metas.log`. Siguiente: cola-concurrencia.
- maria, cola-concurrencia. OK: 1124 comprobaciones HTTP/BD (10.4.21-MariaDB). Evidencia: `r01/maria/cola-concurrencia.log`. Siguiente: atencion-estadisticas-cartografia.
- mysql, cola-concurrencia. OK: 1124 comprobaciones HTTP/BD (8.0.46). Evidencia: `r01/mysql/cola-concurrencia.log`. Siguiente: atencion-estadisticas-cartografia.
- maria, atencion-estadisticas-cartografia. OK: 1422 comprobaciones HTTP/BD (10.4.21-MariaDB). Evidencia: `r01/maria/atencion-estadisticas-cartografia.log`. Siguiente: jornada-mensajeria-finanzas.
- mysql, atencion-estadisticas-cartografia. OK: 1422 comprobaciones HTTP/BD (8.0.46). Evidencia: `r01/mysql/atencion-estadisticas-cartografia.log`. Siguiente: jornada-mensajeria-finanzas.
- Reloj fijo actual: 41 comprobaciones en cinco zonas. Lint PHP 8.3 correcto en los 44 archivos con cambios posteriores al informe de lint original. Evidencia: `r01/etapa7b-time.log` y `r01/php-lint-posterior.log`. Sigue completar las regresiones HTTP/BD y las restauraciones.
- maria, jornada-mensajeria-finanzas. OK: 3638 comprobaciones HTTP/BD (10.4.21-MariaDB). Evidencia: `r01/maria/jornada-mensajeria-finanzas.log`. Siguiente: administracion-auditoria.
- maria, administracion-auditoria. OK: 99 comprobaciones HTTP/BD (10.4.21-MariaDB). Evidencia: `r01/maria/administracion-auditoria.log`. Siguiente: restauracion.
- mysql, jornada-mensajeria-finanzas. OK: 3638 comprobaciones HTTP/BD (8.0.46). Evidencia: `r01/mysql/jornada-mensajeria-finanzas.log`. Siguiente: administracion-auditoria.
- mysql, administracion-auditoria. OK: 99 comprobaciones HTTP/BD (8.0.46). Evidencia: `r01/mysql/administracion-auditoria.log`. Siguiente: restauracion.

Las seis regresiones principales pasaron en cada motor. Al conciliar la matriz general se localizó una comprobación de Eventos pendiente de evidencia directa: conservar el comienzo civil al reprogramar tras un salto estacional y cotejarlo con los archivos de Eventos y Asistencias. Sigue este ensayo acotado y la restauración final en cada motor.
- maria, Eventos y Asistencias. Pasaron reprogramación estacional, proyección histórica y seis archivos generados y cotejados por contenido. Evidencia: `r01/maria/eventos`. Siguiente: restauración final.
- mysql, Eventos y Asistencias. Pasaron reprogramación estacional, proyección histórica y seis archivos generados y cotejados por contenido. Evidencia: `r01/mysql/eventos`. Siguiente: restauración final.
- La relectura por fila de Asistencias confirmó en los tres formatos de ambos motores la proyección canónica `2027-03-14 08:15:00` y el literal histórico `2027-03-14 03:20:00`. Evidencia: `r01/{mysql,maria}/eventos/asistencias-verificadas.json`. Sigue cotejar las dos restauraciones.
- maria, restauracion. OK: 1581 comprobaciones HTTP/BD (10.4.21-MariaDB). Evidencia: `r01/maria/restauracion.log`. Siguiente: verificar el JSON de restauración y consolidar la evidencia.
- mysql, restauracion. OK: 1581 comprobaciones HTTP/BD (8.0.46). Evidencia: `r01/mysql/restauracion.log`. Siguiente: verificar el JSON de restauración y consolidar la evidencia.

La restauración integral final quedó comprobada en ambos motores. Se verificó de nuevo la huella del respaldo generado y se cotejaron 29 archivos, 26 tablas, cinco versiones cartográficas y cinco comprobaciones HTTP en la aplicación restaurada por motor. Las marcas de solicitud, inicio y fin están ordenadas. Evidencia en `r01/{mysql,maria}/etapa7-restauracion.json` y `restauracion-verificada.json`. Las instancias de ensayo quedaron detenidas. El último paso fue consolidar estas evidencias junto con los cotejos recuperados.

El paquete `SICRAT-Etapa7B-evidencias-cierre.zip` pasó la comprobación de integridad ZIP y el cotejo de las huellas de sus archivos. Contiene 64 exportaciones por motor, las regresiones finales, resultados de restauración, planes de consulta y resultados de Chrome recuperados. El ZIP original se preservó. El cierre local queda concluido.
