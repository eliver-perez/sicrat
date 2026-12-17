# SICRAT · Informe técnico de la Etapa 7B

**Dictamen al 17 de diciembre de 2026. Etapa 7B consolidada localmente, sin pendientes bloqueantes.**

## 1. Resumen ejecutivo

SICRAT actualizó una PWA instalada desde un commit histórico auténtico al árbol consolidado local en Chrome de escritorio, conservando el ámbito y el vencimiento offline original de 12 horas. Las migraciones 027–045 incorporan instantes comprobables, separan fechas civiles de horarios programados y mejoran los selectores de cola y de vencimientos. Los dos motores aplicaron el esquema y restauraron la aplicación en bases locales independientes.

El cotejo transversal cubre las relaciones entre escritura, historial, consulta y exportación. Las rutas canónicas comparan UTC y los datos históricos ambiguos conservan sus valores y las reglas de compatibilidad documentadas. La matriz registra las correcciones, los escenarios de aceptación y las evidencias por consumidor. [Matriz de cierre](CIERRE_TEMPORAL_ETAPA7B.md)

## 2. Problemas bloqueantes iniciales

La Etapa 7 dejó abierta la normalización transversal de instantes y horarios. También dejó pendiente la actualización entre dos publicaciones completas de SICRAT en el mismo origen y el mismo perfil. Se tomó como base la rama local en `35db272`, sus modificaciones acumuladas, los seis documentos de referencia y el ZIP de la Etapa 7.

## 3. Inventario temporal

El esquema hasta 045 contiene 375 columnas de fecha, hora o JSON en 117 tablas. El inventario documenta finalidad, zonas, consumidores, API, origen histórico y verificación. El ZIP ubica las referencias de tiempo en el código e incluye el cotejo del esquema de ambos motores. La cobertura por columna y por propiedad JSON está indicada en el inventario. [Matriz del esquema y consumidores](INVENTARIO_TEMPORAL_SICRAT.md)

## 4. Política temporal

Las cuatro clases son instante UTC, día de calendario, horario civil programado e histórico de origen ambiguo. La API serializa las marcas canónicas con zona explícita. El calendario se conserva como día civil. Las nuevas programaciones de Eventos, Tareas y Encuestas guardan su zona IANA y sus proyecciones. Jornada conserva la zona elegida de la captura. [Política temporal](POLITICA_TEMPORAL_SICRAT.md)

## 5. Correcciones por módulo

| Área | Cambios |
|---|---|
| Cola, workers y scheduler | Disponibilidad, lease, primer inicio, reintento y fin UTC. El índice mixto encuentra candidatos y el worker revalida bajo bloqueo de la fila por clave primaria. El scheduler determina el día de su política en la zona operativa |
| Aprobaciones | Se conserva el vencimiento inclusivo. El índice 041 cubre el selector mixto y conserva la secuencia por identificador |
| Mensajería | Instante común para envío, lectura del remitente y trabajo de notificación. Acuses, incorporación, moderación y silencio UTC. Listados y detalle presentan el instante en la zona operativa. Los cursores de polling siguen por identificador |
| Evidencias y fotografías | Hora UTC de carga y retiro de archivos. La sustitución de una fotografía comparte instante con su auditoría |
| Exportaciones y Dashboard | Solicitud, generación y límite de descarga UTC. Descarga y actividad reciente consultan el mismo criterio de expiración. Se conserva el corte de datos y la autorización original |
| Eventos | Registro, asistencia, corrección e historial comparten instante. Inicio y fin civiles permanecen anclados a su zona. El cierre de importación y «Eventos próximos» comparan la proyección UTC cuando existe. La confirmación de brigada aplica siete días absolutos a listado, consulta y purga |
| Tareas, Metas y Encuestas | La vigencia, la recurrencia y la frecuencia distinguen intervalos absolutos y calendario civil. Las cohortes de Encuestas usan la zona persistida. Las Metas automáticas comparan límites UTC del calendario operativo para tareas canónicas y conservan la fecha civil de las filas históricas. Listado, detalle y exportación comparten el cálculo |
| Respaldos y restauraciones | Solicitud, inicio, fin, verificación y retención con referencia UTC. La copia y el trabajo de cola comparten el instante de la solicitud. El manifiesto nuevo identifica UTC. La retención protege las cadenas y copias de antigüedad ambigua |
| Personas y Transporte | Altas y edición, participación, fotografías y vigencia de importaciones. Domicilios y geocodificación guardan coordenadas, verificaciones y vencimientos. La confirmación de traslado conserva el instante efectivo junto con el instante del historial |
| Estructura | Alta de estructura e integrante, asociación electoral, baja, transferencias, niveles y reglas registran UTC. La solicitud preserva la versión usada para detectar cambios. La resolución de transferencia comparte instante con el movimiento, historial y auditoría |
| Jornada, Finanzas e Inventario | Jornada coteja captura, decisión, registro de casilla, avisos y auditoría. El scheduler distingue los intervalos de las dos horas civiles repetidas. Finanzas e Inventario registran en UTC las altas técnicas, revisiones, aprobaciones y entrega de anticipos. La caja y las operaciones conservan sus días civiles |
| Notificaciones | Solicitud, emisión, primera lectura, configuración y entrega. Envíos y cola comparten la solicitud UTC |
| Usuarios y accesos | Alta y acceso inicial comparten el instante con auditoría. Cambio de rol, baja electoral, vínculo de persona y cambio de contraseña conservan UTC. La auditoría del cambio de contraseña registra la acción y el instante |
| Cartografía | Importación, primera publicación y activación guardan UTC. La reactivación de la misma versión conserva la marca original. Corte, extracción y vigencia conservan el día del documento |
| Administración y esquema | Organizaciones, elecciones, permisos, territorios, módulos y categorías registran UTC. El ejecutor conserva los instantes observados de aplicación del DDL |
| Atención | Las series de recepción, actividad y cierre usan los límites del mes operativo. La duración y los grupos de antigüedad usan un mismo corte UTC. Una interacción inmediata toma el instante actual incluso durante la hora civil repetida y lo comparte con el cierre de la tarea relacionada |
| Estadísticas administrativas | Las series de alta de Personas y movimientos de Estructura usan los límites del calendario operativo. Las publicaciones nuevas capturan su día de referencia y la marca de publicación a partir del mismo reloj. Las publicaciones anteriores conservan su contenido |
| Historial operativo común | La inserción y la auditoría reutilizan la misma referencia UTC, incluyendo operaciones de módulos cuyos registros de dominio aún tienen campos heredados |

## 6. Tratamiento de datos históricos

Las migraciones dejan nulo el campo canónico cuando el origen histórico es ambiguo. Cola, silencios, importaciones y exportaciones mantienen la comparación previa para esos casos. Atención excluye los históricos ambiguos de las duraciones exactas. La retención conserva copias sin fecha UTC verificable. Las listas mixtas conservan el orden de registro o agrupan por disponibilidad de instante, según la ruta. El orden histórico tiene precisión limitada.

## 7. OperationalTime

El reloj acepta una referencia explícita y valida marcas UTC en SQL e ISO 8601, incluidos microsegundos de respaldo. La conversión valida la hora en una zona IANA y contempla los saltos y repeticiones al avanzar una serie. Auditoría, Finanzas y los indicadores de actividad comparten el cálculo de límites civiles semiabiertos.

## 8. Conexiones SQL

Los ensayos mantuvieron MySQL en `+09:00` y MariaDB en `-08:00` como zona de sesión predeterminada. La prueba de cola cruzó ambas zonas dentro del mismo motor. Se conservó la configuración global de la aplicación para los escritores y filtros que todavía usan una convención SQL histórica.

## 9. Migraciones

Se añadieron 027–045. Se validó la instalación limpia y la actualización desde 022 y 026 con 35 comprobaciones por motor. Se cotejaron las 27 huellas del esquema inicial, el origen ambiguo de las filas históricas, claves foráneas, índices, idempotencia y la conservación de importes, existencias y días efectivos en el lote contable. El ensayo de PWA migró de 015 a 045 en la base ya usada por la aplicación instalada.

## 10. Actualización real de la PWA

El árbol histórico completo de `35db272` se sirvió y se instaló como app independiente en Chrome. El árbol de 7B sucedió al anterior en la misma dirección, perfil y base migrada. Se verificaron las huellas y los estados de instalación y activación. El informe PWA incluye los resultados por motor, los escenarios y las incidencias observadas durante el ensayo. [Validación de actualización PWA](VALIDACION_ACTUALIZACION_PWA_SICRAT.md)

## 11. Correcciones de la PWA

El worker valida la identidad por hash de los activos antes de instalar y al guardarlos bajo demanda. Si falla un recurso del núcleo, se retira la caché parcial y continúa el worker activo. La recuperación repetida desde la vista ya autorizada mantiene la concesión y el control de otras pestañas. La pantalla offline incluye sus dependencias de sesión, tema y marca desde la primera instalación. El sondeo público se ejecuta sin emitir una cookie de sesión y evita interferir con la regeneración de la sesión al entrar.

## 12. Pruebas automatizadas

| Comprobación | Resultado |
|---|---|
| PHP 8.3.36 y Composer | 385 archivos con lint correcto, 28 comprobaciones unitarias de Jornada y requisitos de plataforma aprobados |
| Suites JavaScript | Nueve ejecutores de frontend, con 374 comprobaciones. El resumen de cada suite está en el ZIP |
| Política temporal | 36 comprobaciones de Etapa 7 y 41 de Etapa 7B en el árbol de cierre. Cinco zonas IANA, cambios de día y año, año bisiesto, horas saltadas y repetidas, y vencimientos |
| Cola | 10 comprobaciones con reloj fijo y dos zonas SQL, y 10 rondas de concurrencia por motor. Se verificaron reintentos, lease, terminación e históricos |
| Programación y periodos | 10 comprobaciones con reloj fijo por motor de recurrencia, cierre, vigencia, frecuencia y agrupación. Casos de cambio estacional, año y calendario |
| Sesiones fronterizas | 88 comprobaciones HTTP/BD en Tijuana con MySQL y 88 en Matamoros con MariaDB |

## 13. Pruebas de navegador

Chrome de escritorio ejecutó 31 comprobaciones de actualización de release por motor, además de 84 de regresión PWA, 40 de reapertura persistente y 26 de Dashboard. La suite hizo coincidir la revalidación de la primera pestaña con la apertura del perfil en la segunda y repitió diez bloqueos tardíos por motor. Brigadas pasó 34 comprobaciones por motor. Jornada pasó 52 comprobaciones Chrome por motor en la corrida 040. Mensajería pasó 80 por motor con dos perfiles y sesiones independientes en la regresión 045. El ZIP conserva el formulario abierto y la recuperación offline en el perfil original.

El cierre reutilizó el relevo PWA tras cotejar los 277 activos, el manifiesto, el Service Worker y la versión `32b35adc5cbb0ead` con ambas corridas. Las marcas de validación y caducidad se conservaron durante la recuperación con una vigencia de 43 200 000 ms. El ZIP de cierre contiene los dos resultados de Chrome y la comprobación de huellas.

## 14. Regresiones

La corrida histórica 039 completó 4 175 comprobaciones HTTP/BD por motor e incluyó saldos, existencias, permisos, Mensajería y Jornada. El lote operativo de las Etapas 2–5 con volumen completó 1 915 por motor. Sus recorridos de navegador se verificaron por separado, incluida la prueba del mapa de Atención con su conjunto funcional. La corrida final de Estadísticas y Cartografía incluyó 25 y 30 comprobaciones de Chrome respectivamente, con exportaciones CSV, XLSX, PDF y PNG. La prueba original de selección manual de roles admitía dos causas simultáneas de denegación y los motores llegaban a mensajes distintos. Se añadieron casos independientes de cada motivo y del rollback de los intentos. El resumen del ZIP indica las corridas, sus cifras y sus fallos.

Administración, brigadas y Jornada completaron 1 403 comprobaciones HTTP/BD por motor con PHP en Tijuana y Matamoros y zonas SQL distintas. La nueva corrida histórica completó 3 656 por motor. Atención, Estadísticas y Cartografía completaron 1 397 por motor en la corrida final, incluida la comparación del día bisiesto y de la hora repetida. Una prueba de Jornada simulaba avisos del futuro y pedía ejecutarlos inmediatamente. Se movieron sus intervalos de ensayo al pasado para comprobar la entrega, conservando el criterio de disponibilidad. Un recorrido de brigadas esperaba únicamente el encabezado antes de volver a elegir un evento. Ahora espera también a que termine la consulta de participantes.

La regresión de cierre usó PHP 8.3.36, MySQL 8.0.46 y MariaDB 10.4.21. Aprobó siete bloques y 10 059 comprobaciones HTTP/BD por motor. Además, 44 archivos PHP modificados después del lint de referencia pasaron el análisis de sintaxis.

| Bloque final | Comprobaciones por motor |
|---|---:|
| Personas y Eventos | 1 136 |
| Encuestas, Tareas, Metas y programación | 1 059 |
| Cola, servicios y concurrencia | 1 124 |
| Atención, Estadísticas y Cartografía | 1 422 |
| Jornada, Mensajería y Finanzas | 3 638 |
| Administración y Auditoría | 99 |
| Restauración integral | 1 581 |

## 15. Respaldos y restauraciones

La corrida de referencia del esquema 045 completó 1 552 comprobaciones HTTP/BD por motor. La repetición posterior a las correcciones finales pasó 1 581 por motor. Cada copia se restauró en otro esquema desechable del mismo motor y se cotejaron las huellas del respaldo, 26 tablas, 29 archivos y cinco versiones cartográficas. Cinco verificaciones HTTP comprobaron inicio de sesión, selección de elección, restricciones administrativas, entrega de miniatura protegida y consulta de geometría municipal. [Registro de restauración](CIERRE_TEMPORAL_ETAPA7B.md#bloque-r01-regresiones-del-árbol-final)

## 16. Rendimiento

Se comparó la selección y el bloqueo de una fila de cola sobre las mismas 20 000 filas, con 2 737 candidatos en cada motor y un reloj fijo. Se alternaron los dos recorridos y se conservaron 15 muestras por recorrido. La medición excluye la mutación y el bloqueo nominal.

| Motor | Mediana anterior | Mediana del selector final |
|---|---:|---:|
| MySQL 8.0.46 | 4.891 ms | 1.761 ms |
| MariaDB 10.4.21 | 5.851 ms | 3.070 ms |

El primer filtro mixto degradó la selección y el bloqueo de rangos llegó a interbloquear workers. El plan final usa `ix_trabajo_claim_mixto` y revalida por `PRIMARY` con una fila estimada en ambos motores. Diez rondas concurrentes por motor comprobaron un solo efecto por trabajo.

El filtro de Auditoría devolvió las mismas filas del día bisiesto con 20 000 entradas de ensayo. La mediana del filtro civil y del mixto fue 1.289 y 1.294 ms en MySQL, y 1.421 y 1.501 ms en MariaDB. El ZIP incluye límites, planes y muestras. En Atención se conservaron los resultados y los planes de corridas de volumen hasta 100 000 casos.

La muestra de Aprobaciones tuvo 20 000 registros y 3 372 vencimientos. Los dos motores conservaron el orden y los primeros cien candidatos. El índice 041 redujo la mediana del selector mixto de 0.215 a 0.134 ms en MySQL y de 4.702 a 0.211 ms en MariaDB.

La serie mensual de Atención conservó los conteos del agrupamiento civil en la muestra compatible de 20 000 filas. La consulta mixta agrupa rangos UTC en una sola consulta por bloque de meses. En la muestra de 12 meses, las medianas civil y mixta fueron 9.289 y 20.389 ms en MySQL, y 17.190 y 26.633 ms en MariaDB. Para 36 meses fueron 9.269 y 23.207 ms en MySQL, y 8.796 y 30.683 ms en MariaDB. La prueba de año bisiesto cubre el caso donde las agrupaciones deben diferir porque la marca heredada y el instante canónico corresponden a meses distintos.

El cierre midió Geocodificación, Metas, trabajos, respaldo base, caducidad de descargas y lotes, archivos, envíos y encuestas con muestras de 20 000 filas por tabla y sesiones `+09:00` y `-08:00`. La descarga conservó acceso por clave primaria. La purga conservó su frontera exacta y el predicado mixto usó el índice UTC de lotes. Los ordenamientos conservaron sus índices de contexto. La mayor diferencia absoluta de esas comparativas fue de 17.852 ms en el listado por serie de MySQL a `-08:00`. El listado de 100 Metas bajó de 521.796 a 331.538 ms en MySQL a `-08:00` y pasó de 441.155 a 461.740 ms en MariaDB en esa zona. Las cifras corresponden a consultas con datos sintéticos locales. [Muestras y planes de cierre](CIERRE_TEMPORAL_ETAPA7B.md#bloque-s01-ordenamientos-y-planes-conciliados)

## 17. Archivos modificados

El ZIP lista los archivos de esta etapa y las huellas del esquema. Los cambios principales residen en `OperationalTime`, los servicios operativos y de recursos, `QueueService`, `NotificationService`, `FileService`, `BackupService`, `RestoreService`, el Service Worker y los ejecutores de PHP y Chrome.

## 18. Limitaciones

Los históricos de origen ambiguo conservan su literal y la precisión de su fuente. Sus comparaciones mantienen la convención de origen. Las fechas de nacimiento, los periodos anónimos, los cortes documentales y los días contables conservan su significado civil. Chrome de escritorio cubre el perfil local. Dispositivos físicos, infraestructura de destino y el flujo futuro de recuperación de contraseña se revisan en preproducción. [Pendientes de preproducción](PENDIENTES_PREPRODUCCION_SICRAT.md)

## 19. Cotejo final de consumidores

| Área | Verificación |
|---|---|
| Personas, Estructura y Cartografía | API de edición y listados, transferencias, sincronización de nivel y rol, metadatos documentales e inventario cartográfico. Cuota, espera y reserva de Geocodificación en ambas zonas de sesión |
| Eventos, Encuestas, Tareas y Metas | Reprogramación estacional y zona persistida, proyección en detalle y listados, asistencia, vigencia, publicación y archivo de versiones, cohortes al cambio de mes y avance de Metas |
| Jornada, Casillas, Transporte, Finanzas e Inventario | Instante de registro, horas repetidas, día efectivo, historial, revisiones, caja, saldos y existencias. Cotejo de los reportes con API y BD |
| Autenticación, Administración y Auditoría | Sesiones, cambio autenticado de contraseña, permisos y proyección de cuentas históricas y canónicas. Filtro de día bisiesto, orden por identificador, 42 contratos JSON por ruta y anexos de historial |
| Dashboard, Estadísticas y exportaciones | Recordatorios en otro huso horario, filas congeladas, marcas de corte y generación y fronteras de disponibilidad. El paquete contiene 64 archivos cotejados por motor entre CSV, XLSX, PDF y PNG |
| Control de esquema | Coinciden las 46 huellas de SQL base y migraciones. Las aplicaciones limpias y actualizaciones desde 022 y 026 conservan 35 comprobaciones por motor. Las convenciones SQL de registros históricos quedan documentadas |

## 20. Dictamen

Los criterios de cierre de la Etapa 7B quedaron resueltos con evidencia local en MySQL 8.0.46 y MariaDB 10.4.21. La consolidación utiliza el esquema 045 y la compilación PWA verificada. El paquete nuevo conserva las pruebas finales, las evidencias recuperadas que sustentan el cierre, los archivos de exportación, los planes de ensayo y las huellas. El ZIP inicial permanece disponible como registro histórico. [Evidencias definitivas](SICRAT-Etapa7B-evidencias-cierre.zip) · [Matriz de cierre temporal](CIERRE_TEMPORAL_ETAPA7B.md)

El dictamen corresponde a la instalación local desechable y a las condiciones de ensayo descritas. La validación en infraestructura de destino y en dispositivos físicos pertenece a preproducción. [Pendientes de preproducción](PENDIENTES_PREPRODUCCION_SICRAT.md)
