# SICRAT RC2 · Territorio, eventos e identidad

Rama **preproduccion-20261217** · Referencia anterior **7586e7af82da** · PWA **6e1a00426d2477ca** · 285 activos públicos. [12 capturas de Chrome](SICRAT-RC2-identidad-capturas.zip).

## Qué cambia en la operación

- **Territorio.** La vista de secciones permite filtrar por tipo y número de distrito, volver a la opción Todos y cambiar entre local y federal. Consulta la cartografía permitida para el estado y la elección. Al cambiar el filtro se conservan el centro, el zoom y las selecciones que siguen dentro del resultado. Leaflet recibe la rueda dentro del mapa.
- **Eventos y brigadas.** El sistema deriva Pendiente de cierre cuando vence el fin previsto o, si falta, el inicio. Los datos UTC y la conversión operativa existente alimentan listados, mapa, indicadores, filtros e informes. Un usuario con autorización puede confirmar la realización al crear el evento histórico o solicitar el cierre después de importar. Los lotes con incidencias quedan para revisión.
- **Asistencia.** El registro individual admite participantes o participantes con asistencia en eventos administrativos autorizados, incluidos los finalizados. La fecha de asistencia histórica se guarda como día del evento. La importación conserva su propio instante UTC. El alta desde el evento usa la ficha general y la relación directa de participación. La inscripción electoral, el apoyo, la posición y la cuenta requieren sus propios flujos.
- **Importación.** Ambos módulos comparten encabezados, plantillas por usuario y organización, limpieza y evidencia de identidad. Cada asignación se puede revisar. Las columnas ajenas al modelo quedan fuera del procesamiento. Un encabezado genérico de distrito requiere elegir el tipo. Las referencias territoriales usan el catálogo y la relación de la sección con la elección. El importador deja para revisión las referencias ambiguas, los distritos inconsistentes y las secciones incompatibles. La geocodificación sigue siendo independiente.
- **Personas.** La lista conserva la selección entre páginas. Posibles duplicados consulta grupos de 50 fichas, muestra evidencia, permite descartar un par y abre el comparador. La fusión admite entre 2 y 20 fichas, selección de principal, foto y domicilio preferentes, correcciones, vista previa, confirmación y justificación ante conflictos. Las fichas secundarias conservan el código anterior y apuntan a la principal. La acción es irreversible desde la interfaz.

## Diseño e integridad

El servicio de importación existente mantiene el área temporal de revisión y la cola de Eventos. ImportProfile resuelve encabezados y geografía. PersonEvidence compara código, CURP, clave de elector, nacimiento, nombre, correo, teléfonos, sección y domicilio cuando se dispone de ellos. Usa formato y consistencia interna de fechas. La autenticidad documental requiere comprobación por la autoridad competente. Un teléfono compartido o un homónimo quedan para revisión. El enriquecimiento exige identidad confirmada, conserva los datos válidos existentes y registra los cambios por lote.

PersonMerge bloquea la política de identidad y las fichas en orden de ID dentro de una transacción. Al confirmar vuelve a comprobar permisos, fichas, relaciones y la huella de la comparación. Ante una contradicción de identificadores o nacimiento se exigen valores explícitos, motivo y confirmación de que se trata de la misma persona. El historial conserva los valores previos, resultado, actor, hora UTC, relaciones y discrepancias.

La consolidación conserva los archivos en sus rutas y actualiza los propietarios en la base. El domicilio elegido queda como principal. Los teléfonos y correos alternativos se preservan como canales sin conceder permiso de contacto. Se trasladan vínculos operativos, asignaciones, respuestas, consentimientos e interacciones. Para un mismo evento prevalece la asistencia válida sobre la invitación. Se registran los vínculos anteriores. Las referencias históricas de auditoría conservan su significado.

La operación se bloquea si exige conciliar cuentas distintas, posiciones, participaciones incompatibles, tareas repetidas o autorizaciones pendientes. El operador resuelve estos casos en sus módulos de origen y vuelve a comparar. La importación completa los campos vacíos de la ficha confirmada. Para consolidar fichas ya existentes se requiere la acción manual.

## Esquema y acceso

La migración [20261228_050_identidad_importaciones.php](database/migrations/20261228_050_identidad_importaciones.php) incorpora la fecha histórica, el instante de importación, los alias de fichas fusionadas, las tablas de plantillas, historial y descartes, y las columnas indexadas de búsqueda por organización y lote. Es la única pendiente sobre la referencia 049.

El permiso nuevo es **personas.fusionar**. También se exigen consulta y edición de Personas con alcance organizacional, más autorización para los procesos relacionados. Consulta de posibles duplicados, descarte, comparación, historial y confirmación comparten ese control. Para importar en Eventos se verifican el contexto, el tipo habilitado y los permisos de Personas para consultar e importar. El alta, la edición, la asistencia y el cierre se validan por separado. Al procesar el lote se vuelven a comprobar los permisos.

## Siete formatos y resultados controlados

Se recibieron siete adjuntos. Las claves L1 a L7 siguen el orden del mensaje. El análisis privado de encabezados y coincidencias detectó números compartidos, variaciones de formato y repeticiones entre listas. La segunda columna describe únicamente dimensiones de origen. Cada lote de laboratorio contiene veinte filas de nueva generación. Los resultados siguientes son observaciones de los lotes sintéticos en bases desechables.

| Lote | Dimensiones de referencia | Filas ensayadas | Altas | Existentes | Completadas | Por revisar | Conflictos | Participaciones | Asistencias | Duplicados omitidos | Rechazadas |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| L1 | 323 × 29 | 20 | 18 | 0 | 0 | 1 | 0 | 18 | 18 | 0 | 2 |
| L2 | 313 × 32 | 20 | 12 | 4 | 1 | 2 | 0 | 16 | 16 | 1 | 3 |
| L3 | 11 347 × 34 | 20 | 12 | 3 | 0 | 3 | 1 | 15 | 15 | 1 | 4 |
| L4 | 1 261 × 32 | 20 | 12 | 3 | 0 | 3 | 1 | 15 | 15 | 1 | 4 |
| L5 | 146 × 32 | 20 | 12 | 3 | 0 | 3 | 1 | 15 | 15 | 1 | 4 |
| L6 | 1 319 × 32 | 20 | 12 | 3 | 0 | 3 | 1 | 15 | 15 | 1 | 4 |
| L7 | 267 × 32 | 20 | 12 | 3 | 0 | 3 | 1 | 15 | 15 | 1 | 4 |
| **Total** | | **140** | **90** | **19** | **1** | **18** | **5** | **109** | **109** | **6** | **25** |

Las 19 vinculaciones existentes son participaciones en eventos distintos. La ficha completada está incluida en ellas. Las 25 rechazadas comprenden 18 sin resolver y siete filas insuficientes. Cinco de las pendientes contienen conflicto. Las seis repetidas se contabilizan como omitidas. El control adicional de reimportación de L1 produjo cero altas y cero vinculaciones nuevas. Las identificaciones de las cuatro primeras fichas se incorporaron deliberadamente entre L1 y L2 para probar la vinculación posterior y los conflictos. Las siete hojas se generaron y procesaron bajo la opción de asistencia.

## Validación local

| Prueba | Resultado observado |
|---|---|
| MariaDB 10.4.21, --etapa3 --rc2 --browser | 1 304 comprobaciones HTTP/BD y 38 en Chrome |
| MySQL 8.0.46, --etapa3 --rc2 | 1 304 comprobaciones HTTP/BD |
| --territory-browser | 135 comprobaciones HTTP/BD y 25 en Chrome, incluidas rueda y selección de distrito |
| --etapa2 | 995 comprobaciones HTTP/BD de regresión acumuladas |
| --phase5 | 1 696 comprobaciones HTTP/BD acumuladas |
| --etapa6 | 353 comprobaciones HTTP/BD, incluidos Dashboard y exportaciones PDF, XLSX y CSV |
| --pwa y node tests/pwa-unit.js | 157 comprobaciones HTTP/BD, 40 de persistencia, 84 de Chrome y 16 de políticas y deltas |

Cada ejecución de PHP usa el prefijo `php tests/integration.php`. El comando de identidad es `php tests/integration.php --etapa3 --rc2 --browser`. Las suites comparten preparativos y comprobaciones. Se ejecutaron por separado porque al combinar etapas se acumularon trabajos anteriores en la cola de exportaciones y una sesión de prueba caducó. Las ejecuciones aisladas completaron ambas verificaciones.

Se agregaron 10 000 personas al conjunto de prueba. Cien búsquedas de candidatos por nombre y teléfono con normalización y alcance tardaron 57,37 ms en MariaDB y 37,77 ms en MySQL 8 en una corrida local por motor. Es la duración del conjunto de consultas. El tiempo de carga completa de la hoja más extensa queda por medir.

Los casos de fusión cubrieron dos y tres fichas, confirmación de conflictos, rechazo entre organizaciones y por permisos, asociación de fotografía mediante metadatos sintéticos, domicilio, teléfono adicional, dos cuentas y posiciones incompatibles, consolidación de participación, historial, reintento y reversión forzada al fallar la auditoría. La búsqueda y la importación encontraron la ficha principal mediante un código secundario. Un evento histórico con una fila de asistencia válida pasó de pendiente de cierre a finalizado después de la solicitud expresa de cierre. El ensayo de foto verificó las referencias de perfil y galería. No se midió la lectura del binario tras la fusión. Queda por ejercitar una carrera real entre dos fusiones y una matriz integral de todas las combinaciones de relaciones y elecciones.

Chrome revisó el mapa, la plantilla, la vista previa y el comparador en temas claro y oscuro, con vistas de móvil y escritorio. El ZIP contiene doce PNG obtenidos del entorno sintético.

## Actualización de pruebas

1. Pausar escrituras y trabajadores. Respaldar la base y el almacenamiento privado. Conservar la revisión actual junto con su respaldo.
2. Actualizar la rama preproduccion-20261217 al commit entregado. Desde la raíz, con la configuración de pruebas, ejecutar `php database/migrate.php`. Verificar la 050 y repetir el comando para comprobar que quedó al día. Programar la operación considerando la creación de índices y columnas almacenadas.
3. Asignar personas.fusionar al personal autorizado y revisar su alcance de lectura y edición. Publicar juntos los activos y `public/pwa-assets.js`. Confirmar la versión 6e1a00426d2477ca con `php bin/build-pwa.php`.
4. Reiniciar los trabajadores y reabrir la PWA. Probar una sección filtrada, un evento con fecha pasada, la importación de una lista ficticia y la comparación de dos fichas. Para revertir el esquema, restaurar la copia coordinada con la revisión de código anterior.
