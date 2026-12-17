# Política temporal de SICRAT

## Representaciones y procedencia

| Clase | Almacenamiento y API | Interpretación |
|---|---|---|
| Instante absoluto | `DATETIME` UTC con procedencia explícita. ISO 8601 con `Z` en API. Milisegundos desde época para el protocolo PWA | Escrituras, lecturas, cierres, auditoría, leases, TTL y generación técnica |
| Fecha de calendario | `DATE` y `YYYY-MM-DD` | Día civil de nacimiento, elección, ocurrencia, operación contable, corte o vigencia documental |
| Horario civil programado | Fecha y hora civil, identificador IANA de origen cuando se conoce y proyección UTC en las comparaciones que la requieren | Evento programado, vigencia, aviso o recurrencia. Presentar el horario en la zona de programación |
| Histórico ambiguo | Valor original y campo canónico nulo. Si existe evidencia verificable, conservar la fuente de la interpretación | Presentación histórica y orden de registro por identificador. Las duraciones exactas requieren dos instantes verificables |

Un `DATETIME` admite la representación de cualquiera de estas clases. El escritor, la relación con la operación y la procedencia del campo determinan su significado. Los sufijos `_utc` de esta entrega identifican UTC canónico o una proyección de horario cuya zona está registrada. Los campos de compatibilidad mantienen su formato civil para consumidores existentes.

## Escritura y presentación

- Usar `OperationalTime::instant()` o `OperationalTime::now()`. Capturar el instante cerca de la escritura y reutilizarlo para el registro, su historial y la auditoría de la misma transición.
- Usar `fromUtc()` para leer un valor SQL canónico, `iso()` en API y `local()` para presentar. `present()` devuelve el valor civil para consumidores existentes y el campo explícito en ISO 8601. Elegir una de las dos representaciones para renderizar.
- Los valores históricos sin UTC se presentan como se registraron. Etiquetar las vistas mixtas según su orden real. Un orden por identificador representa secuencia de registro.
- Las listas de archivos, envíos de notificaciones y encuestas por serie muestran primero los registros con instante canónico, por UTC descendente. Para las filas históricas usan su literal civil y un identificador de desempate. Auditoría presenta la secuencia por identificador descendente y conserva las instantáneas JSON originales. La clase temporal de cada propiedad depende del productor y de la acción registrada.
- Una cuenta nueva, su acceso electoral inicial y su auditoría comparten el instante de alta. El cambio de contraseña conserva la marca de actualización. Su auditoría registra la operación con la identidad de la cuenta y el instante.
- Usar `Values::date()` y conservar el día de calendario. Un valor como `2028-02-29` permanece igual desde Tijuana, Matamoros y UTC.
- Usar `APP_TIMEZONE` con una zona IANA. Su valor por omisión es `America/Mexico_City`. Los offsets fijos son apropiados para simular una sesión SQL en pruebas. La programación usa las reglas IANA.

## Programación, límites y duraciones

Para horarios nuevos de Eventos, Tareas y vigencias de Encuestas se guardan las horas civiles, su zona IANA y las proyecciones UTC aplicables. Un cambio de `APP_TIMEZONE` conserva esa zona y sus proyecciones. Una edición de horario usa la zona asociada. Una programación histórica conserva su interpretación civil hasta una reprogramación completa. Registro, asistencia y captura tienen sus propios instantes. Jornada ya guarda en UTC el inicio de captura y conserva la zona IANA elegida junto con el día electoral.

Los avisos periódicos de Jornada usan intervalos de minutos absolutos. Las dos ocurrencias de una hora civil repetida tienen intervalos distintos. Un solo instante se comparte entre el resumen, su marca técnica y la solicitud a la cola. El lote de brigada vence a las 24 horas desde la carga y, tras confirmarlo, a los siete días absolutos desde la confirmación. Repetir la confirmación conserva el vencimiento. El listado, la consulta y la purga del lote aplican el mismo criterio temporal.

`OperationalTime::utc()` valida el formato y rechaza horas saltadas o repetidas al programar manualmente. Las recurrencias de Tareas avanzan en el calendario de la serie. Una ocurrencia en el salto de primavera se desplaza por la duración del salto y una repetición toma el primer instante. Se conserva la hora civil de referencia para las siguientes ocurrencias. Las frecuencias de Encuestas en horas usan duración UTC. Las de días, semanas y meses usan el calendario de la zona de la encuesta. Una fecha efectiva de Transporte ingresada expresamente puede preceder al instante de registro de su confirmación.

Para los resultados de Encuestas, el mes de un envío canónico se obtiene en la zona guardada de la encuesta. Un envío identificado histórico sin instante o sin zona guarda su mes según la marca civil original. Un envío anónimo conserva únicamente el mes calculado al recibirlo. Las publicaciones previas conservan las cohortes congeladas. El instante de publicación se lee de la primera acción de publicación registrada y se expone con `Z` cuando existe su referencia canónica.

Los vencimientos de Aprobaciones incluyen el límite. La disponibilidad de una descarga y de un lote de importación termina en el instante de expiración. La purga de lotes incluye ese instante. Una exportación nueva dura siete días absolutos y un lote nuevo de importación de Personas, 24 horas absolutas. El silencio temporal de Mensajería se resuelve al instante correspondiente a la hora civil ingresada. El vencimiento de anticipos aplica al día civil operativo y la caja conserva la fecha efectiva. Las comparaciones históricas conservan su referencia original cuando la procedencia es ambigua.

El formulario de recordatorios usa la zona operativa, incluida la edición desde otro huso horario. La API acepta un horario civil validado o un instante ISO UTC explícito. Cambiar sólo el texto conserva el instante guardado. En Recursos, el día efectivo por omisión se obtiene en la zona operativa. Las dos partes de una transferencia comparten ese día.

La última decisión registrada de consentimiento de contacto se determina por el identificador del registro. Su fecha histórica se conserva. La fecha del canal sirve para comprobar que se documentó el consentimiento y la entrega revalida el permiso vigente. El cierre de una incidencia usa en detalle el mismo historial UTC que los indicadores. Ante un cierre histórico sin evento canónico se muestra la fecha original.

Construir límites semiabiertos `[desde, hasta)` en la zona civil aplicable. Para búsquedas por instantes, convertir los límites una vez antes de enviar la consulta a SQL. Tratar de forma explícita los límites para registros históricos sin instante. Las series por día contable, fecha documental o fecha programada usan el calendario de la métrica. Para Atención, calcular la duración sólo entre instantes canónicos coherentes y conservar los conteos de exclusiones.

Las Metas automáticas cuentan las actividades de su periodo civil operativo. Detalle, listados y Estadísticas aplican los límites UTC a las fuentes canónicas y los límites civiles a las filas históricas. Las exportaciones de Tareas y Metas seleccionan periodos que se solapan con el filtro civil.

## Conexiones, procesos y copias

Web, CLI, workers, migraciones y restauraciones conservan su configuración de sesión SQL. Las rutas canónicas reciben UTC explícito como parámetro. Los usos de `NOW()` que continúan en cola, Mensajería, importaciones y exportaciones corresponden a registros de compatibilidad sin instante canónico y mantienen la convención anterior de la conexión. Geocodificación usa `UTC_TIMESTAMP()` como reloj de la base para reserva, bloqueos, comprobaciones, frecuencia y demora hasta que vence la cuota. La comparación de ventanas y el tiempo de reintento usan la misma referencia UTC.

El ejecutor de migraciones anota el fin de cada aplicación con su reloj UTC. Conserva la marca original de migraciones previas y añade una marca canónica exclusivamente cuando observó la aplicación en la misma ejecución. Las huellas de archivos y la exclusión mutua del ejecutor siguen vigentes.

Los trabajos nuevos fijan disponibilidad, inicio, lease y fin en UTC. El scheduler convierte su reloj a la zona operativa para determinar el día civil de la política. Cada worker consulta candidatos, toma el bloqueo nominal e intenta adquirir y volver a validar una sola fila dentro de la transacción. El manifiesto nuevo de respaldo indica UTC explícito. El inicio y el fin de la copia conservan microsegundos. Para borrar por retención se requiere una fecha verificable y se protegen las cadenas activas. La restauración activa exige una copia previa protegida, verificada y con fin UTC dentro de los últimos treinta minutos. Se conservan los `mtime` en segundos de época y la procedencia de los manifiestos anteriores.

## Exportaciones y PWA

La fecha del dato, el límite de corte, el instante de solicitud, la creación del archivo y el acto de descarga son distintos. El mismo corte UTC almacenado gobierna la validación de la exportación de Atención y Estadísticas. Las publicaciones congeladas conservan sus datos y granularidad, incluidos los periodos agregados de encuestas anónimas.

La marca `generada_utc` corresponde al inicio de la generación exitosa y se reutiliza en las cabeceras que declaran la generación. La publicación del archivo y su auditoría registran la finalización. El PDF de Estadísticas identifica el corte de consulta y la generación por sus propios valores. La gráfica PNG conserva el corte de los datos dibujados. La fecha de referencia de una publicación demográfica es un día civil y su instante de publicación se serializa en ISO UTC.

Una versión cartográfica nueva registra en UTC la importación, la primera publicación y la última activación al cambiar de versión. El corte, la extracción y la vigencia del original son días documentales. Volver a activar la misma versión conserva su marca original.

El domicilio guarda un instante de obtención de coordenadas cuando cambian sus coordenadas. Editar otros datos conserva esa marca y retirar las coordenadas la limpia. Los cambios de verificación geográfica comparten el instante con la auditoría. Usar una sugerencia desde la caché conserva el vencimiento absoluto original.

La PWA usa `validated_at` y `expires_at` en milisegundos de época. El máximo es 43 200 000 ms. El reloj monotónico complementa el reloj civil del dispositivo y el almacén cifrado conserva el vencimiento original durante la recuperación. Una comprobación nueva de permisos mediante el servidor puede renovar la concesión. Una recarga o el cambio de worker por sí mismo conserva su límite. La revocación remota se aplica cuando la aplicación vuelve a tener conectividad.

## Ejemplos para mantenimiento

| Operación | Tratamiento correcto | Error que se debe evitar |
|---|---|---|
| Enviar un mensaje y registrar la lectura del remitente | Un instante UTC compartido. Presentación civil en el listado e ISO con zona explícita | Ejecutar dos lecturas distintas de reloj bajo conexiones de zonas diferentes |
| Filtrar el 14 de marzo en Tijuana | Construir la medianoche local y el inicio civil del día siguiente. Enviar ambos límites UTC | Sumar 86 400 segundos sin considerar el horario estacional |
| Guardar una fecha contable | Guardar y mostrar el día original | Convertir una medianoche UTC en la zona del navegador |
| Programar un evento en Matamoros | Guardar la hora civil, la zona y la proyección validada | Inferir la zona a partir del navegador o de `@@session.time_zone` |
| Presentar asistencia histórica | Mostrar el valor original y conservar nulo su instante cuando la procedencia sea desconocida | Aplicar `UNIX_TIMESTAMP()` a la hora civil histórica |

Ante una nueva columna o propiedad JSON, registrar en la matriz su finalidad, procedencia y consumidores, y probarla con relojes controlados. Documentar las diferencias de zona, los límites de periodo y el tratamiento de datos escritos antes del cambio. [Inventario de campos y consumidores](INVENTARIO_TEMPORAL_SICRAT.md)
