# SICRAT · Informe técnico de consolidación de la Etapa 7

## Dictamen al 15 de diciembre de 2026

**Consolidación incompleta con problemas bloqueantes.** Las correcciones verificadas abarcan los vencimientos de Aprobaciones, las carreras demostradas de la PWA, los ejecutores DOM y de navegador, las exportaciones de Atención, y el rechazo de operaciones de Mensajería cuando cambia la sesión. Se restauró un respaldo integral en cada motor y se comprobó el acceso a las instalaciones recuperadas. Sigue pendiente la normalización transversal de instantes heredados y su validación entre todos los módulos, además de la evaluación funcional del usuario y del desempeño en la infraestructura objetivo. El procedimiento de actualización queda disponible para revisión.

## 1. Repositorio y alcance

La rama de partida era `main` en `35db272`, con cambios locales acumulados y archivos nuevos correspondientes a las etapas anteriores. Se revisaron los informes de Etapas 2, 3, 4, 5, 6 y 6B, el catálogo de indicadores, el esquema base, las migraciones, los servicios compartidos, el manifiesto PWA y los ejecutores. Las prioridades y el estado de cada defecto están en la [matriz de validación](MATRIZ_VALIDACION_SICRAT.md). Las correcciones se incorporaron a los componentes existentes. Las bases habituales y las dos instalaciones remotas quedaron fuera de las operaciones realizadas.

Las pruebas se ejecutaron en loopback con PHP 8.3.36, MySQL 8.0.46, MariaDB 10.4.21 y Chrome de escritorio con perfiles temporales. Composer validó la plataforma de las dependencias instaladas en PHP 8.3. El proyecto conserva Tailwick, Tailwind, SicratUI, Lucide, Leaflet, ApexCharts, el Worker y el esquema de migraciones.

## 2. Instantes, calendarios y programación civil

`OperationalTime` centraliza el identificador IANA, la obtención del instante UTC, la conversión para presentación y la serialización ISO con Z. `APP_TIMEZONE` configura la hora civil global y su valor por omisión es `America/Mexico_City`. La prueba incluye Monterrey, Ciudad de México, Matamoros, Tijuana y UTC, con transiciones estacionales y días inválidos. En los puntos que convierten una hora civil a instante, los saltos y repeticiones se rechazan con un mensaje explícito. Las fechas de calendario, como las de operación contable o nacimiento, conservan el día.

Se añadieron campos UTC para Aprobaciones, sus pasos, sesiones, última conexión e incorporaciones y bajas de integrantes de Estructura. El servicio común de auditoría emite UTC para nuevos registros y usa ese instante para filtrar y presentar cuando está disponible. Los filtros por fecha aplican el límite civil a los valores históricos sin instante. El intervalo de encuesta por horas parte del instante de envío. Los intervalos expresados por días, semanas o meses usan el calendario civil. Los valores históricos se conservaron. Los vencimientos históricos de aprobación y sesión conservan la interpretación anterior de PHP en Ciudad de México. Las demás marcas históricas conservan sus valores y los casos sin UTC verificable quedan excluidos de las duraciones exactas.

Dashboard cuenta las incorporaciones de Estructura en el día de operación aunque SQL ya esté en el día siguiente. El inventario temporal detectó puntos restantes en altas e historiales antiguos de Personas y Estructura, horarios de Eventos/Tareas/Jornada, capturas y acuses de Mensajería, y marcas técnicas de archivos, trabajos, respaldos y exportaciones. El control de vigencia PWA continúa en milisegundos de época. Las conexiones SQL conservaron su configuración para preservar la interpretación de las columnas con semántica mixta. Hasta cerrar este inventario, un cambio de la zona operativa en una instalación existente requiere validar los módulos que aún presentan horas civiles y sus indicadores.

## 3. Vencimientos y sesiones

La causa histórica fue que SQL seleccionaba solicitudes con `NOW()` y PHP interpretaba otro reloj en la resolución. Los campos nuevos usan UTC y un mismo punto de comparación. El vencimiento es inclusivo. La solicitud, sus pasos y la auditoría conservan el instante de la actuación. Dashboard excluye vencidas y el detalle deshabilita la decisión si caducó. El scheduler revisa los vencimientos en cada ejecución y el mantenimiento sigue siendo idempotente. Las pruebas cubren un segundo antes, en el límite y un segundo después, conexión SQL `+09:00`, pasos secuenciales, rechazo y cancelación. Las reglas de notificación existentes se conservaron.

Las sesiones nuevas registran creación, actividad, caducidad y destrucción en UTC. El acceso valida el registro de sesión del servidor y su caducidad. Los navegadores reciben presentaciones en la zona de la aplicación y conservan la protección de CSRF. Los ZIP de pruebas no incluyen archivos de sesión ni material de autenticación.

## 4. PWA, aislamiento y Mensajería

En la corrida inicial, una reconexión de una concesión vencida falló entre la restauración en IndexedDB y la validación. Una lectura de estado podía bloquearla durante ese intervalo. La consulta de estado dejó de modificar la concesión y espera la preparación en vuelo de su pestaña. Una pestaña anterior también podía bloquear la concesión actual mediante un aviso tardío. El Service Worker verifica que la pestaña siga autorizada antes de procesar el bloqueo y el frontend descarta respuestas de vistas invalidadas. En cada motor se repitió diez veces el escenario de bloqueo tardío y se comprobó que la concesión conservó su vencimiento y que el DOM anterior se vació. El rastro original de Etapa 3 no permite atribuir todas las manifestaciones históricas a la misma carrera.

Se probaron pérdida y recuperación de conexión, consulta offline, reapertura, recarga, cifrado, cambio de cuenta y elección, revocación y cambios de permisos al reconectar, logout y límite de 12 horas. La persistencia cerró el proceso Chrome y abrió el mismo perfil ficticio. La actualización de caché usó revisiones controladas por el router de pruebas. Queda pendiente una actualización desde el binario anterior instalado en un dispositivo físico.

El ejecutor de Usuarios reproduce la consulta de los botones creados en el DOM. Se corrigió otro adaptador de seguridad en la regresión posterior a Fase 7. En la suite combinada, el inicio de sesión en Chrome reemplazó al usuario ficticio de Dashboard que todavía necesitaba Cartografía. Las comprobaciones HTTP relacionadas terminan antes de iniciar el navegador. Cada ejecución emplea su propio puerto, cookies, perfil, base y rutas privadas. En la prueba de reapertura, el ejecutor espera el cierre y verifica que Chrome publique un endpoint completo. El fallo histórico de reinicio no volvió a observarse.

En Mensajería se comprobó la rotación de token en cuentas ficticias. Los envíos con token de la sesión anterior o sin token devolvieron 403. El token correcto siguió sujeto a permisos y membresía. La vista obsoleta informa que debe recargarse y detiene el polling y nuevas modificaciones de la conversación. Se conservó la autorización para directas, grupos, anuncios, adjuntos, archivos y lecturas.

## 5. Interfaces, integridad y permisos

Se aplicó el patrón de encabezado y acciones de SICRAT al detalle de Aprobaciones, con cierre accesible, fecha límite, acciones según permiso y rechazo de respuestas de una selección anterior. Las regresiones visualizaron Personas, Eventos, Encuestas, Tareas, Metas, Atención, Dashboard, Estadísticas, Cartografía, Jornada y Mensajería, con ambos temas y tamaños de 320, 390, 768, 1280 y 1920 px en las suites que los definen. La cobertura por flujo y tamaño varía por módulo. No equivale a un recorrido completo de teclado, lector de pantalla o hardware físico.

Las suites de integración comprobaron identidad, importaciones, fotografías, jerarquía, eventos, versiones de encuesta, avance/cierre de metas, seguimiento de casos, actas de Jornada, flujos monetarios, existencias, autorización por alcance y servicios. Se recorrieron transiciones rechazadas, escrituras concurrentes, recuperación de trabajos y descargas con permiso revocado. Las verificaciones financieras comprobaron flujo del periodo y saldos según su origen. El ejemplo ficticio de exportación concilia 1 234.56 MXN de ingreso y 200.15 MXN de egreso con 1 034.41 MXN de flujo neto.

La semántica de personas frente a participaciones, respuestas frente a capturas, metas alcanzadas frente a metas cerradas, signo de caja frente a saldo y existencias frente a movimientos se conserva en el [catálogo de indicadores](CATALOGO_INDICADORES_SICRAT.md). El PDF de ejemplos tiene 16 páginas. Se renderizaron todas para comprobar márgenes, gráficas, encabezados y numeración. El CSV y el XLSX se cotejaron con las muestras de Finanzas e Inventario. El corte UTC de las exportaciones de Estadísticas queda registrado al solicitarlas y se usa en la antigüedad de los casos durante generación y descarga. La autorización y la firma de contenido se siguen comprobando. La descarga PNG de ApexCharts conserva el título, la unidad, el periodo, la elección y la fecha de corte. Una serie temporal de un solo dato muestra un marcador visible.

## 6. Migraciones, restauración y cartografía

Se verificaron 26 migraciones en instalación limpia y actualización de 022 a 026 en ambos motores. Los ensayos cotejaron las huellas registradas, la reejecución y la conservación de datos anteriores. Se usó el mismo motor para producir y restaurar el respaldo. La restauración entre motores distintos queda pendiente de ensayo. Las verificaciones de Finanzas y Jornada identificaron una incompatibilidad de metadatos al reanudar DDL en MySQL. El ejecutor adapta el nombre de las columnas de metadatos para 007–009 y conserva sus archivos y huellas. Las migraciones 023–026 son aditivas y el DDL puede confirmar cambios parciales. El [procedimiento de actualización](PROCEDIMIENTO_DESPLIEGUE_PRUEBAS_SICRAT.md) indica cómo reanudar o recuperar un estado conocido.

Los respaldos completos volvieron a una base separada y se verificaron los checksums de 15 tablas, incluidos permisos, archivos, caja, inventario, publicaciones y relaciones territoriales. Se verificó SHA-256 de los 29 archivos recuperados por motor. Una aplicación separada sobre cada base restaurada comprobó el inicio de sesión, la selección de elección, la restricción por rol, la descarga protegida de una miniatura y la geometría municipal. Las regresiones también comprobaron incrementales, borrados, daño y cadena incompleta. El comprobador ZIP ahora exige una aparición de cada entrada esperada. La restauración integral de infraestructura añade originales de cartografía, claves, configuración y release. El manifiesto de BD enumera las versiones, fuentes y huellas para recuperar los originales mantenidos por separado.

La Etapa 6B verificó versiones, vínculos oficiales, ETag, compresión, selección múltiple, capas y catálogo. Se validaron cuatro paquetes locales. Tamaulipas y Nuevo León tienen INEGI validado. El paquete electoral de Nuevo León 2023–2024 es histórico y Aguascalientes es de ensayo. Siguen pendientes las capas electorales oficiales 2026–2027 de ambas entidades. El [inventario](INVENTARIO_CARTOGRAFIA_SICRAT.md) conserva rutas, huellas, fuentes y comandos.

## 7. Rendimiento y concurrencia

La consulta de duraciones de Atención comparte la agregación del historial entre cuatro métricas. Al subir el volumen en MariaDB, el plan anterior buscaba eventos por organización y filtraba el resultado por registro. Se añadió un índice que localiza el historial por entidad, registro, contexto e instante. La consulta de duraciones elige ese índice. Se comparó la consulta anterior y la nueva con las mismas filas, filtros y un reloj fijo. Se realizaron cinco muestras por tamaño y el resultado de conteos, promedios y medianas coincidió, incluida la muestra vacía. Los tiempos miden la consulta comparada y no el informe completo.

| Motor | Casos | Mediana anterior | Mediana posterior |
|---|---:|---:|---:|
| MariaDB 10.4.21 | 10 000 | 315 ms | 113 ms |
| MariaDB 10.4.21 | 50 000 | 1 816 ms | 588 ms |
| MariaDB 10.4.21 | 100 000 | 3 776 ms | 1 155 ms |
| MySQL 8.0.46 | 50 000 | 520 ms | 568 ms |
| MySQL 8.0.46 | 100 000 | 1 362 ms | 1 403 ms |

La consulta mejoró aproximadamente un 69 % en MariaDB y tardó un 3 % más en MySQL en la muestra de 100 000. El informe completo en MariaDB tuvo una mediana de 2 189 ms y tres lecturas simultáneas de 2.66 a 2.67 s. La carga en el entorno objetivo queda pendiente. El informe completo de Atención con 100 000 casos en la corrida MySQL usó 15 consultas, mediana de 3 673 ms y 22 MiB de pico de PHP. Tres lecturas simultáneas respondieron entre 4.59 y 4.63 s. La Etapa 6 reportó 2 973 ms y 5.67–5.82 s respectivamente en su entorno. Los datos de Etapa 6 sirven como referencia histórica. La comparativa de la tabla usa el mismo conjunto y reloj para cada par de consultas. Cinco muestras no bastan para un p95 estable. La validación cartográfica conserva sus tamaños de respuesta, render por escala y pruebas de ETag en el ZIP.

## 8. Resultados de regresión

| Escenario | Motor | Comprobaciones registradas |
|---|---|---|
| Fases históricas, Mensajería y Jornada | MySQL y MariaDB | 3 587 HTTP/BD en MySQL y 3 586 en MariaDB. Reglas y actas de Jornada verificadas en Chrome |
| Mensajería con perfiles separados | MySQL | 3 313 HTTP/BD. Recorrido Chrome adicional |
| Etapas 2–5 y volumen operativo | MariaDB | 1 893 HTTP/BD. Recorridos individuales de navegador para Etapas 2, 3, 4 y 5 |
| Migraciones y restauración integral | MySQL y MariaDB | 9 comprobaciones de instalación y actualización por motor. 1 510 HTTP/BD por corrida integral de restauración y comprobación de la aplicación recuperada |
| Dashboard y PWA | MySQL y MariaDB | 288 HTTP/BD en la última corrida MySQL y 287 en MariaDB. 83 de PWA y 40 de persistencia por corrida agrupada |
| Servicios y homologación | MariaDB | 1 078 HTTP/BD y 539 comprobaciones Chrome |
| Sesiones con zonas fronterizas y servidor SQL en UTC | MySQL y MariaDB | 86 HTTP/BD en Tijuana y 86 en Matamoros |

## 9. Evidencias, archivos y pendientes

Los cambios de código principales abarcan `OperationalTime.php`, Aprobaciones, autenticación, auditoría, Encuestas, Dashboard, la consulta de Atención, Respaldos, el Service Worker y su frontend, Mensajería y el detalle de Servicios. Se agregaron las migraciones 023–026. Se actualizaron los ejecutores de DOM, integración, Chrome, persistencia y volumen, y se añadieron ensayos de fechas, migraciones y restauración. El ZIP contiene una relación de los archivos de esta etapa, resultados de las corridas, capturas, comprobaciones de restauración, ejemplos de exportación y mediciones. Se excluyeron credenciales, tokens, bases de datos, perfiles y paquetes cartográficos originales.

Para la revisión independiente quedan la clasificación temporal heredada, los límites entre organizaciones/elecciones, la persistencia del grant PWA y su revocación, los archivos y trabajos después de un cambio de permiso y la restauración del entorno completo. El [registro de preproducción](PENDIENTES_PREPRODUCCION_SICRAT.md) identifica la validación del usuario, hardware físico, cartografía vigente, auditoría, carga, preparación de infraestructura y piloto.
