# Matriz de validación de SICRAT · Etapa 7

Las corridas utilizaron bases locales efímeras y datos ficticios. HTTP/BD cubre operaciones de extremo a extremo, incluidas transiciones y efectos persistidos. Chrome emula tamaños de pantalla.

| Módulo | Operaciones y transiciones verificadas | Relaciones, permiso e historia | Evidencia | Validación pendiente |
|---|---|---|---|---|
| Personas | Alta, edición, coincidencias, importación y fotografía | Organización, elección, ámbitos, variantes y archivos privados. Rechazo de duplicados estrictos y de consulta ajena | Fases 1–3 y Etapa 2 en ambos motores, Chrome | Cámara, GPS y HEIC físicos. Revisión operativa de coincidencias |
| Estructura | Adscripción, baja, transferencia, cambios de responsables, niveles y roles. Rechazo de conflictos | Vínculos por elección, historia, proyecciones, concurrencia y alcance descendiente | Fase 3, Personas y Dashboard | Recorrido completo de teclado y móvil físico |
| Eventos y brigadas | Alta, edición, sede, participantes, asistencia, cierre y cancelación. Recuperación de importación | Participación autorizada, privacidad, exportación y cambios de estado registrados | Etapa 3 y Chrome, lote de 3 000 | Captura en dispositivos físicos y permisos GPS |
| Encuestas | Borrador, publicación, versiones, anonimato, captura, corrección y archivo. Rechazo fuera de frecuencia | Versión original de la captura, publicaciones agregadas y selección autorizada | Fase 5 y Etapa 4, Chrome y exportación | Safari móvil y todas las modalidades durante cambios de horario |
| Tareas y Metas | Asignación, subtarea, avance, corrección, validación, cancelación, cierre, reapertura y concurrencia | Asignaciones con estados propios. Cancelados fuera del avance. Una meta alcanzada puede seguir activa | Etapa 4, Chrome, Fase 5 y pruebas con varios procesos | Casos de negocio del piloto |
| Atención e interacciones | Registro, asignación, corrección, resolución, validación, cierre y cancelación | Ubicación física autorizada, contacto privado, duración en UTC, historia y evidencia | Etapa 5, Chrome, volumen y comparación de duraciones | Clasificar registros históricos ambiguos |
| Jornada y Casillas | Configuración, captura, evidencia, validación, ajuste, consulta y reenvío | Referencias por elección, evidencia protegida, versiones preliminar y validada, concurrencia | Reglas, actas y asignaciones, PHP, HTTP/BD y Chrome | Cámara/GPS y permisos físicos |
| Transporte | Necesidades, estados y reportes de los flujos existentes | Persona, elección, alcance y consultas autorizadas | Fases 5 y 7 en MySQL | Validación táctil y cartográfica en equipos físicos |
| Finanzas | Ingreso, gasto, traspaso, caja, rechazo, aprobación y cancelación | Asientos de caja, elección, saldo organizacional, concurrencia y DECIMAL | Fase 6, Estadísticas y checksums de restauración | Validación contable con cortes operativos |
| Inventario | Productos, almacenes, entrada, salida, traspaso, consumo, devolución, merma y reversión | Existencia por almacén. Rechazo de saldo insuficiente y de dobles movimientos | Fase 6, Estadísticas y restauración | Carga sostenida en el entorno objetivo |
| Aprobaciones | Solicitud simple o secuencial, aprobación, rechazo, cancelación y vencimiento. Rechazo fuera de orden | Solicitud y recurso, permisos, auditoría y cierre idempotente | Fase 4 en ambos motores. Límite antes, durante y después, conexión SQL +09:00 y cinco zonas IANA | Clasificar solicitudes históricas sin origen verificable |
| Mensajería | Directas, grupos, anuncios, envío, adjuntos, retiro, lecturas y polling. Token anterior o ausente rechazado | Sesión, elección, membresía, roles, protección de archivos e idempotencia | Regresión histórica MySQL y rotación CSRF con cuentas ficticias | Safari móvil y redes de alta latencia |
| Servicios y colas | Programación y ejecución, cancelación y reintento. Lease, exclusión y recuperación | Trabajo y recurso, estado y propietario. Permiso se vuelve a revisar al entregar | Fases 4–7 y suites de exportación | Carga y alertas en infraestructura objetivo |
| Respaldos y archivos | Full, incrementales, restauración y rechazo de daño o cadena incompleta | Hash de archivo y ZIP, propietario, BD y cartografía. Almacenamiento fuera del webroot | Restauración nativa del mismo motor en MySQL 8.0 y MariaDB 10.4 | Simulacro de infraestructura, originales externos y recuperación de claves |
| Dashboard y Estadísticas | Contexto, filtros, pendientes, comparativas, publicaciones y exportación | Permisos por origen, agregación de referencia, cifras reservadas e historia de cortes | Dashboard, Etapa 6, Chrome, PDF/XLSX/CSV | Contraste con cortes operativos y carga objetivo |
| Cartografía | Validación, importación, activación y publicación histórica, ETag, compresión, búsqueda y multiselección | Entidad, fuente, versión, relaciones oficiales y contexto | Etapa 6B en ambos motores y Chrome. Cuatro paquetes validados por CLI | Cartografía electoral vigente y métricas por escala |
| Usuarios, auditoría y sesiones | Acceso, caducidad, invalidación, ámbitos y DOM simulado | Organización, elección, rol, CSRF, archivos. Nuevos instantes de sesión y auditoría común | Regresiones de ambos motores y 26 comprobaciones frontend de base | Auditoría independiente y entorno objetivo |
| PWA | Reconexión, lectura, pestañas, recarga, cierre real, 12 horas, revocación, logout, actualización y cambio de cuenta | Clave no exportable, ámbito y límite absoluto en IndexedDB | Chrome en ambos motores, 83 comprobaciones por corrida del flujo completo y 40 de persistencia | Hardware, Safari, cambio de binario instalado y redes móviles |

## Registro de defectos e intermitencias

| Caso | Etapa y severidad | Reproducción y causa | Corrección y resultado |
|---|---|---|---|
| QA1212 | Etapa 5 · Alta | Diferencia histórica de seis horas por mezclar horas civiles y UTC en un DATETIME. Cubierta por la regresión de Peticiones | Se preservó la corrección de casos. Se amplió la cobertura en auditoría y sesiones. Normalización transversal parcial |
| Vencimientos | Etapa 5 · Alta | El reloj SQL elegía candidatos y el reloj civil de PHP verificaba la caducidad. Ensayo en UTC y +09:00 | UTC canónico y comparación inclusiva en todas las rutas de expiración. Corregido y verificado |
| Usuarios | Etapa 2 · Media | El DOM de la prueba carecía de querySelectorAll. Reproducción directa | Adaptador comprueba que se identifica el botón de accesos. Corregido y verificado |
| DOM post Fase 7 | Media | El ejecutor de UUID fallaba al montar security.js. Carecía de document y de la forma invocable de jQuery | Corregido y verificado |
| Frecuencia de Encuestas | Fase 5 · Media | Reaplicación falló al preparar su fixture con NOW() en UTC y leerlo como civil | Fixture con ambos relojes y frecuencia horaria a partir del instante UTC. Corregido y verificado |
| Incorporaciones de Estructura en Dashboard | Etapa 7 · Alta | Al llegar al día siguiente en UTC antes que en la zona operativa, la fecha de la nueva proyección quedaba fuera de la gráfica diaria | La proyección guarda UTC y la consulta agrupa por el día civil de operación. Se conservan los datos previos |
| Sesión de Dashboard | Etapas 4–6B · Alta | Chrome antes de Cartografía invalidó la sesión HTTP que compartía el actor sintético | HTTP antes que Chrome, perfiles distintos. Corregido en la composición comprobada |
| Transferencia PWA | Etapas 3–6B · Alta | Diez avisos tardíos por motor. Además falló una reconexión MySQL porque una lectura de estado podía bloquear la concesión mientras se verificaba | Respuesta tardía descartada y bloqueo limitado a la pestaña autorizada. Carreras demostradas corregidas. El registro histórico carece del orden de eventos necesario para atribuirle una causa única |
| Reinicio de Chrome | Etapa 5 · Media | Falló históricamente en suites combinadas. El ejecutor no distinguía fallo de arranque, archivo de puerto incompleto y cierre del proceso | Espera por cierre y endpoint en el perfil de ensayo. El fallo original no volvió a observarse |
| CSRF al cambiar de sesión | Etapa 7 · Alta | 403 con token anterior y sin token, en dos cuentas ficticias. Cookie y token del documento pueden quedar desfasados | Mensajería indica que se debe recargar y detiene operaciones de la vista obsoleta. El servidor mantiene la validación |
| Exportación de Atención | Etapa 7 · Alta | Con casos abiertos y UTC verificable, la antigüedad cambiaba entre el cálculo y la verificación de firma | La exportación conserva el corte UTC durante la generación y la descarga. Permisos y conjunto se comprueban en ambas operaciones |
| Atención a escala | Etapa 6 · Media | Cinco muestras por tamaño sobre el mismo conjunto. Agregación de historial y cuatro distribuciones | Resultados idénticos. Mejora comprobada en MariaDB y latencia mixta en MySQL |

## Inventario temporal por área

| Área | Instantes que cuentan con referencia canónica | Fechas de calendario u horarios civiles | Punto de control |
|---|---|---|---|
| Dashboard | Recordatorios de notas, pendientes de Aprobaciones y presentación de auditoría canónica | Límites diarios y periodos se calculan en la zona de operación | Orden mixto por fecha al incluir auditoría histórica |
| Personas, Estructura y Cartografía | Auditoría común e incorporaciones y bajas canónicas de integrantes por elección | Nacimiento, fecha de elección, corte y vigencia de catálogos oficiales | Altas y cambios antiguos de adscripción, cargas, geocodificación y fotos |
| Eventos y brigadas | Auditoría común y registros operativos que ya facilitan UTC | Inicio, fin y finalización programada mantienen su hora civil | Validación estacional de formularios y equivalencia de fechas de cada tipo de asistencia |
| Encuestas | Captura identificada y envío UTC. El anonimato conserva su granularidad aprobada | Vigencia, cortes de publicación y frecuencia por calendario | Marcas de publicación, archivo, correcciones y flujos de fechas históricas |
| Tareas y Metas | Auditoría común de operaciones nuevas | Inicios, límites, recurrencia, periodos y cierres administrativos | Historial operativo y conversión estacional de todos los horarios programados |
| Peticiones, incidencias e interacciones | Entrada, actividad, captura y eventos con UTC verificable. Las duraciones descartan marcas ambiguas | Fechas de filtro según la zona de operación | Cobertura de fechas de mapas, notas históricas y agrupación mensual después de un cambio de zona |
| Jornada, casillas y transporte | Auditoría común | Horario de jornada, avisos y fechas de operación | Historial y reportes de cada modalidad, especialmente en cambio de zona |
| Finanzas e Inventario | Auditoría común | Fecha de asiento/movimiento, corte contable y vigencia administrativa | Marcas de registro, aplicación, corrección y cancelación, y su interpretación en exportaciones |
| Aprobaciones | Solicitud, vencimiento, resolución y paso UTC | Fecha civil ingresada se valida en la zona configurada | Revisión de plazos históricos de procedencia indeterminada |
| Mensajería | Auditoría común y vencimiento canónico de sesión | Programación civil de silencios temporales | Envío, lectura, retiro y notificación. Cotejar con exportaciones y caché autorizada |
| Usuarios y autenticación | Registro de sesión, última actividad, última conexión, caducidad y cierre UTC | Alta histórica de cuenta conserva el valor original | Lecturas de registros históricos y eventos que escriben auditoría fuera del servicio común |
| Servicios, cargas y respaldos | Hora de generación del manifiesto en UTC, auditoría común | Programación por día de la política operativa | Marcas SQL de cola, adquisición de lease, archivos, importaciones y finalización. Comparación con reloj PHP |
| Exportaciones y estadísticas | Hora ISO UTC de corte en Estadísticas, duraciones verificables, auditoría de servicio | Periodos, fechas de publicación y cortes de catálogos | Formatos de fecha por exportación y horas históricas reinterpretadas por el cliente |
| PWA | Fecha de última validación y vencimiento en milisegundos de época, reloj monotónico del navegador como comprobación auxiliar | Presentación del dispositivo para el aviso local | Presentación transversal con zona global y validación de reinstalación en dispositivos físicos |

## Verificación de la Etapa 7B

| Área | Evidencia nueva | Estado |
|---|---|---|
| Migraciones | Instalación limpia y actualización desde 022 y 026 hasta 045 en MySQL y MariaDB. Reejecución, huellas, históricos y comparación contable | 35 comprobaciones por motor |
| Cola y scheduler | Reloj fijo, dos zonas SQL, disponibilidad, lease, reintento, idempotencia e histórico original. Diez rondas por motor y comparación sobre 20 000 trabajos | Selector mixto y bloqueo por fila verificados. La última muestra redujo la mediana en ambos motores |
| Aprobaciones | Límite inclusivo, históricos y selector mixto ordenado por identificador. El índice 041 cubre el selector sobre 20 000 filas | Misma selección en ambos motores y menor latencia local |
| Mensajería y archivos | UTC en conversaciones, pertenencia, envíos, acuses, moderación, silenciado y registro de nuevos archivos. Regresión de Mensajería, restauración y planes mixtos de archivos y entregas | Verificado en ambos motores |
| Eventos | Zona de programación persistida, horas civiles, proyección UTC, asistencia e historial. Ventana de siete días, inicio de cola con auditoría y vencimiento compartido por consulta y purga | Reprogramación durante cambio estacional, listado y detalle. Inicio civil y asistencia histórica y canónica cotejados en CSV, XLSX y PDF |
| Tareas, Metas y Encuestas | Programación persistida, recurrencia estacional, vigencias, aprobación, cierre, frecuencia UTC o civil y agrupaciones | Listados, detalle, mapas, historial, cohortes, avance automático y archivos de los tres reportes verificados |
| Personas, Jornada y Transporte | Domicilios, caducidad geográfica, casillas y avisos, captura y auditoría, confirmación de traslado | Geocodificación 915 y Jornada 1 194 comprobaciones HTTP/BD por motor. Avisos probados durante la hora repetida |
| Estructura | Instantes de alta, asociación, baja, historial y transferencia. La resolución comparte la marca con la auditoría. La promoción comparte UTC con la sincronización de rol | Cotejo de listados, API e historial en ambos motores |
| Finanzas e Inventario | Fechas efectivas de caja y movimientos, instantes técnicos y recepción de anticipos. Comparación de privilegios, saldos y existencias | Cotejados historial, revisiones, aprobación de merma y 36 archivos por motor |
| Exportaciones y Dashboard | UTC en solicitud, generación y vencimiento de nuevos archivos. Consulta, descarga y actividad de Dashboard con el criterio de expiración compartido | Fronteras de caducidad y formatos cotejados. Recordatorios probados con zona de Chrome distinta a la aplicación |
| PWA | Instalación auténtica desde `35db272`, actualización con publicaciones completas y evidencia de la concesión. Ensayos de aislamiento y persistencia por motor | [Resultados por escenario](VALIDACION_ACTUALIZACION_PWA_SICRAT.md) |
| Restauración | Copia completa y aplicación restaurada en otro esquema del mismo motor. Muestreo de fotos, permisos, datos de operación y cartografía | Verificado en ambos motores |
| Usuarios | Alta y acceso electoral, registro del cambio de contraseña e instantes de actualización. La auditoría y la operación comparten marca UTC | Pruebas HTTP y de base de datos por motor |
| Cartografía | Importación, primera publicación y activación UTC comprobadas con paquetes locales y fechas documentales preservadas | Flujos principales de la Etapa 6B |
| Atención y Estadísticas administrativas | Mes operativo de recepciones, cierres, interacciones, altas de Personas y movimientos de Estructura. Caso de año bisiesto y registro de las dos ocurrencias de una hora civil | 1 397 comprobaciones HTTP/BD por motor con Estadísticas y Cartografía |
| Normalización transversal | 375 columnas inventariadas, 42 contratos JSON por ruta y anexos de Auditoría. Cotejo de consumidores y dependencias de reloj por origen | Verificado según las pruebas de aceptación de la matriz de cierre |

El inventario identifica los campos por tabla. El informe y la matriz de cierre documentan resultados, evidencias y limitaciones. [Inventario temporal](INVENTARIO_TEMPORAL_SICRAT.md) · [Informe técnico](INFORME_ETAPA7B_SICRAT.md) · [Cierre temporal](CIERRE_TEMPORAL_ETAPA7B.md)
