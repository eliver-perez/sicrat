# SICRAT · Catálogo técnico de indicadores de la etapa 6

Versión de definiciones del 14 de diciembre de 2026. La interfaz recibe definiciones de `App\Services\Statistics\Definitions`. Las fórmulas se ejecutan en los servicios de origen y en los servicios de agregación descritos en este documento.

## Contexto y tratamiento común

| Aspecto | Regla |
|---|---|
| Acceso | `estadisticas.ver` habilitado con alcance de elección u organización. Cada consulta exige además el permiso de lectura del origen y aplica su predicado por filas |
| Elección | Se toma de la sesión. Las personas cuentan si participan o forman parte de una estructura activa de esa elección |
| Existencia actual | Estado consultado en el momento de la lectura. Las distribuciones de estado muestran categorías mutuamente excluyentes |
| Actividad | Ventana civil inclusiva presentada al usuario. SQL usa un límite superior exclusivo. Los instantes UTC se acotan con la zona operativa |
| Comparación | Ventana civil equivalente inmediatamente anterior. Los cortes de calendario parciales se recortan al fin del ciclo anterior. La interfaz expone ambas fechas |
| Variación | Actual menos anterior. La variación relativa divide esa diferencia por el anterior positivo. Las tasas se comparan en puntos porcentuales |
| Resultado vacío | Un conteo conocido puede ser cero. Un denominador vacío, un dato reservado o una fuente insuficiente se presenta como no disponible |
| Publicación | Cohorte y corte estables. Los filtros generales no particionan publicaciones demográficas o territoriales. Las encuestas consultan meses completos de una versión |
| Moneda | Cálculos con DECIMAL en SQL y centavos como enteros en PHP. La hoja muestra dos decimales |
| Identidades | Las estadísticas no devuelven fichas, domicilios, identificadores personales ni cruces demográfico-electorales |

## Dashboard y panorama

| Identificador o nombre | Fuente y cálculo | Unidad y tiempo | Permiso de origen |
|---|---|---|---|
| `people` · Personas registradas | Personas en el resultado autorizado del predicado de participación activa | Personas actuales | Personas |
| `people_created` · Nuevos registros | Conteo de la misma cohorte con `personas.f_registro` en la ventana | Personas por periodo | Personas |
| `structure_people` · Integrantes de estructura | Vínculos activos con integrante, estructura y adhesión de estructura a elección activos | Integrantes actuales | Estructura |
| `structure_levels` · Niveles utilizados | Identificadores de nivel distintos y no nulos de esos vínculos | Niveles actuales | Estructura |
| Eventos próximos | Inicio dentro de los siguientes siete días desde la consulta. Estados Programado y En curso | Eventos futuros | Eventos |
| Tareas pendientes | Estados Pendiente, En proceso, Corrección y Validación | Tareas actuales | Tareas |
| `tasks_overdue` · Tareas vencidas | Tareas abiertas cuyo límite pasó. En validación se exige además una asignación o subtarea visible aún pendiente | Tareas actuales | Tareas |
| `goals_total` · Metas activas | Estado Activa | Metas actuales | Metas |
| `goals_reached` · Objetivo alcanzado | Activas con avance autorizado igual o superior a su objetivo | Metas actuales | Metas y fuente de avance |
| Peticiones abiertas | Abierta, En atención, Corrección y Validación. El detalle cuenta En atención | Casos actuales | Peticiones |
| Incidencias abiertas | Los mismos estados. El detalle cuenta las prioridades Alta y Urgente | Casos actuales | Incidencias |
| Encuestas activas | Series distintas publicadas dentro de su vigencia, con versiones históricas excluidas | Encuestas actuales | Encuestas |
| `interacciones_activity` | Fecha civil y UTC de la captura. El registro de fecha de actividad se usa en el informe de Interacciones | Registros por periodo | Interacciones |
| `peticiones_activity`, `incidencias_activity` | Fecha de recepción o reporte. En las nuevas escrituras se usa su instante canónico | Casos por periodo | Peticiones, Incidencias |
| `tareas_activity` | Tareas en estado Completada con fecha efectiva de finalización | Tareas por periodo | Tareas |
| `eventos_activity` | Primer acto de finalización registrado en el historial de la elección | Eventos por periodo | Eventos |
| `published_captures` | Suma de las capturas de meses completos publicados. En Panorama se cuentan capturas y cada versión conserva su propia publicación | Capturas congeladas | Resultados de encuestas con alcance amplio |
| Jornada y pendientes | Se conservan capturas autorizadas. Mis pendientes utiliza asignaciones, cuentas destinatarias y pasos vigentes de aprobación | Registros actuales | Permisos de la operación |

## Composición y calidad

| Indicador | Fuente, fórmula y tiempo | Autorización y disponibilidad |
|---|---|---|
| `population` | Conteo de la publicación demográfica fija de la elección | Personas y Estadísticas con alcance amplio |
| `demography_available`, `age_unknown`, `sex_unknown` | Personas con edad o sexo, sin edad o sin sexo. Cada conteo exige que los grupos observables y sus complementos sean admisibles | Publicación fija, sin filtros de composición |
| `age_mean` | Suma de edades enteras en la fecha de referencia dividida por edades conocidas, redondeada al año. Fecha de nacimiento anterior a 1900, futura o ausente se trata como desconocida | Al menos diez edades conocidas |
| Grupos de edad | 0–17, 18–29, 30–44, 45–59 y 60 o más. La distribución se reserva completa si contiene una celda pequeña | Publicación fija |
| Sexo registrado | Hombre, Mujer y Sin dato según el catálogo y el valor registrado. Se aplica la misma regla de distribución completa | Publicación fija |
| Población pública | Atributos tabulares del servicio vectorial INEGI, identificados por clave y fecha de extracción | Fuente independiente del registro administrativo |
| `structure_branches`, `structure_missing`, `structure_review` | Estructuras activas distintas, integrantes sin nivel y vínculos de padre que requieren revisión por la asociación de la elección | Estructura |
| Niveles y roles | Conteos actuales de niveles configurados. Roles de cuentas activas vinculadas, con permiso de administración de usuarios | Estructura y Usuarios donde corresponde |
| Altas, bajas y reactivaciones | Conteo mensual de transiciones con elección explícita y miembro en el ámbito | Estructura. La lectura histórica no reconstruye instantáneas desde el estado actual |
| `quality_total`, `quality_complete` | Cohorte visible y número con nombre, código y sección referenciados | Personas con alcance amplio. El indicador de completitud aplica los requisitos actuales |
| `quality_contact`, `quality_address`, `quality_locality` | Disponibilidad de un medio de contacto, domicilio y localidad. Contacto disponible es una señal de presencia | Personas con alcance amplio. Conteos protegidos y sin cortes de subgrupos |
| `quality_postal`, `quality_valid` | CP con cinco dígitos y relación localidad–municipio coherente. La colonia de un domicilio rural es opcional | Personas con alcance amplio |
| `quality_review` | Puntos guardados de finalidades públicas en revisión o pendientes de verificación | Administración global, organización activa |

## Territorio

| Indicador | Fuente y fórmula | Unidad y condición |
|---|---|---|
| `catalog_municipalities`, `catalog_localities`, `catalog_neighborhoods` | Conteos independientes de catálogos | Referencias de catálogo |
| `territory_linked`, `territory_missing` | Personas con una localidad referenciada con coherencia de colonia cuando existe, y el complemento | Registros administrativos actuales con alcance amplio |
| Rangos publicados | Bandas de diez de sedes verificadas en Atención e Interacciones y publicaciones fijas de Eventos, Tareas, Metas o Encuestas en sus mapas | Intervalos enteros, sin estimar el punto medio ni el total exacto |
| Geometría | Áreas del Marco Geoestadístico asociadas mediante versión, clave explícita y verificación de municipio y entidad | Polígono o ausencia de vínculo. La forma oficial es una delimitación geoestadística |

## Operación, atención y encuestas

El indicador de Dashboard «Eventos próximos» mide los siete días civiles que siguen desde el instante de consulta en la zona de operación. Para eventos nuevos, compara contra la proyección UTC de su inicio programado en la zona IANA original. La fecha programada se muestra en su forma civil. Los eventos históricos que carecen de zona usan el criterio civil previo. Los filtros de Estadísticas por fechas programadas siguen el calendario de programación. La actividad de exportaciones usa el vencimiento UTC cuando está disponible y conserva el corte del dato de la solicitud. [Política temporal](POLITICA_TEMPORAL_SICRAT.md)

| Indicador | Fuente y fórmula | Unidad y condiciones |
|---|---|---|
| `events_created`, `events_scheduled`, `events_cancelled` | Creaciones con historial comprobable. Programados y cancelados según estado actual | Eventos. Creación por periodo |
| `eligible_attendance`, `attended` | Participaciones individuales no canceladas y asistencias dentro de esas participaciones. Eventos finalizados programados en el periodo | Participaciones y asistencias. Predicado de Eventos |
| `unique_attendance` | Personas internas distintas entre las asistencias elegibles | Personas. Alcance amplio de Eventos |
| `attendance_rate` | 100 × asistencias ÷ participaciones individuales elegibles | Porcentaje. Indisponible con denominador vacío |
| `aggregate_attendance` | Conteos de modalidad agregada informados en eventos finalizados del periodo | Asistencias agregadas, independientes de las individuales |
| `task_*`, `tasks_created` | Estado actual de la tarea. Creaciones por fecha de registro | Tareas |
| `task_fulfilment` | 100 × tareas completadas ÷ (tareas visibles − canceladas) | Porcentaje actual. Vencimiento es independiente del estado |
| `goals_exceeded`, `goals_average`, `goals_unknown` | Activas con avance mayor que el objetivo. Promedio simple de porcentajes por meta con objetivo positivo y avance visible. Avance desconocido por fuente inaccesible | Metas y porcentaje actual. Admite valores mayores a 100 |
| `goals_finished`, `goals_cancelled` | Estado formal actual. La serie de cierres usa el primer cierre registrado y no reconstruye el logro histórico | Metas |
| Interacciones | Actividades por fecha civil y tipo real. Evidencias activas con permiso de Archivos. Ubicaciones guardadas según consulta autorizada | Registros por periodo |
| `peticiones_*`, `incidencias_*` | Conteos según la fecha de recepción y el estado actual de esa cohorte. Abiertas agrupa los cuatro estados activos. Sin responsable toma el valor nulo | Casos y estados definidos en `RecordQuery` |
| Tasa de resolución | 100 × cerradas ÷ (registros de la cohorte − cancelados) | Porcentaje |
| Duraciones | Segundos entre el alta UTC y el primer seguimiento o atención, asignación, cierre o consulta en caso abierto. La vista convierte a minutos | Media y mediana por duración válida. Muestra el tamaño de muestra y las exclusiones. Resolución y cierre son el mismo acto |
| `surveys_created`, `surveys_versions`, `surveys_published`, `surveys_archived` | Serie creada y versiones o series distintas por estado | Encuestas y versiones |
| `survey_own_drafts` | Borradores identificados capturados por la cuenta actual que puede aplicar la encuesta | Pendientes personales |
| `survey_published_goal` | 100 × capturas publicadas de la versión ÷ objetivo documentado | Porcentaje de avance publicado |
| Resultados por pregunta | `SurveyResults` aplica definiciones de la versión, omisiones, intervalos y reserva de celdas | Publicación congelada. El texto libre no se expone |

## Recursos

| Indicador | Fuente y fórmula | Unidad y condiciones |
|---|---|---|
| `finance_income` | Suma con signo de ingresos y reversas de caja en la elección | MXN por fecha efectiva |
| `finance_expense` | Pagos y anticipos menos devoluciones y reversas | MXN por fecha efectiva |
| `finance_flow` | Ingresos menos egresos netos. Traspasos internos excluidos | MXN por periodo, distinto del saldo |
| `finance_movements` | Filas externas de caja de la elección | Movimientos |
| Productos y existencias | Catálogo de artículos, activos y existencias por producto–almacén visibles. La existencia usa la suma con signo de movimientos aplicados y respeta el mínimo vigente | Productos y unidades del artículo |
| `inventory_movements`, `inventory_in`, `inventory_out` | Movimientos aplicados, positivos y negativos de la elección | Movimientos por periodo |
| Cantidades mensuales | Entradas y salidas separadas por unidad de medida | Unidades conservadas. La tabla de existencias muestra hasta cien combinaciones autorizadas |

### Cartografía de referencia por versión

El selector de Distribución territorial consulta cartografía oficial por entidad, fuente, versión y división. Conserva la procedencia del límite geoestadístico o electoral, su clave y las relaciones verificadas del corte. Las capas de referencia pueden combinarse visualmente. Los intervalos de cobertura y sus exportaciones conservan la publicación municipal congelada, sus bandas y su método de vinculación. Las divisiones electorales aparecen con el estado de disponibilidad estadística que corresponda. El cambio de capa y la selección múltiple operan sobre geometrías públicas y carecen de efecto sobre las cohortes y consultas administrativas.

### Validación de tiempos de Atención en la Etapa 7

Los tiempos de primera atención, asignación, resolución y antigüedad se calculan sobre los instantes UTC válidos de cada caso y los eventos autorizados de su historial. La mediana usa las dos posiciones centrales cuando corresponde. El ajuste de consulta comparte la agregación de historial entre las cuatro métricas y utiliza un índice por registro, contexto e instante. Una comparación de cinco muestras por tamaño, con los mismos registros ficticios y reloj fijo, verificó igualdad de conteos, promedios y medianas. El cierre por cohorte de entrada y el cierre ocurrido en un periodo conservan sus fechas de referencia respectivas.

La antigüedad en exportaciones se evalúa en el corte UTC que se registra al solicitar el informe. La fecha de generación se identifica por separado. Las verificaciones de permiso y del conjunto autorizado se vuelven a aplicar al entregar el archivo.

### Periodos operativos de la Etapa 7B

Las series de registro de Eventos y Tareas y las de cierre de objetivo usan los límites UTC del calendario operativo en los registros canónicos. Las filas históricas se consultan por el valor civil conservado. Eventos próximos y Tareas pendientes consultan la proyección de la programación cuando se conoce la zona de origen. Las cifras de caja, operación contable, existencias y periodos de encuestas anónimas conservan su calendario de referencia. [Política temporal](POLITICA_TEMPORAL_SICRAT.md)

En Atención, cada serie agrupa por el mes civil de la zona operativa. Altas, reportes e interacciones con instante canónico se asignan por límites UTC de ese mes. Los históricos conservan el mes registrado. La serie de cierres usa la primera transición verificable y los mismos límites de calendario. Los grupos de antigüedad y las duraciones de un informe comparten su instante de corte.

El corte UTC se conserva en los filtros de la exportación de Estadísticas. En Atención limita las altas y los cierres canónicos que alimentan la serie y las duraciones. Los estados actuales consultan la cohorte incluida en el corte. Una gráfica PNG indica el corte de la consulta que se dibujó. La publicación administrativa conserva por separado el día de referencia y el instante UTC de publicación.

Las series administrativas de altas de Personas y de movimientos de Estructura aplican esos mismos límites cuando existe un instante canónico. Las altas, bajas y reactivaciones de Estructura requieren una elección explícita en el historial. La composición administrativa congelada conserva su día de corte y la marca UTC observada al publicar.
