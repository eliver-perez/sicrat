# SICRAT · Informe técnico de la etapa 6

14 de diciembre de 2026 · Entorno local · PHP 8.3

## 1. Resumen de implementación

La etapa amplía el Dashboard y habilita Estadísticas e indicadores como módulo independiente. El Dashboard organiza la operación inmediata y las acciones de la cuenta conectada. Estadísticas reúne consultas agregadas, comparaciones, publicaciones congeladas y exportaciones en Servicios del sistema. La entrega contiene ejemplos y capturas con datos sintéticos.

## 2. Arquitectura del Dashboard

`Dashboard/Summary` prepara el contexto, ocho tarjetas como máximo, series diarias, pendientes, agenda, actividad y acciones de alta. Las tarjetas apuntan a los filtros de los módulos de origen. Los accesos rápidos abren los formularios existentes y regresan al Dashboard al guardar. Se conservaron las notas privadas, el detalle mediante Eye y la preparación PWA antes de consultar la caché privada.

La agenda utiliza inicios en los siguientes siete días y un límite de seis eventos. La lista de actividad usa el alcance de origen, la cuenta y los movimientos de la estructura autorizada. Las peticiones e incidencias figuran por folio y las interacciones por su tipo. Las transiciones con historial verificable incluyen cierres, importaciones de participantes y exportaciones de la cuenta.

## 3. Arquitectura de Estadísticas e indicadores

`Statistics/Access` resuelve el contexto electoral y comprueba el módulo, los permisos y el alcance antes de consultar. `Statistics/Service` prepara una sola sección. Los servicios Administrativo, Operativo, Territorial y Recursos usan repositorios autorizados y entregan métricas, gráficos, tablas, opciones y notas a la vista.

La interfaz mantiene el periodo al cambiar de pestaña. Carga Panorama general al entrar, aborta peticiones obsoletas, descarta respuestas fuera de secuencia y libera las instancias de ApexCharts y Leaflet al cambiar de vista. Las gráficas conservan tablas de datos expandibles.

## 4. Archivos

| Área | Archivos principales |
|---|---|
| Dashboard | `app/Services/Dashboard/Summary.php`, `app/Views/dashboard/index.php`, `public/assets/js/dashboard/index.js`, `public/assets/css/dashboard.css` |
| Estadísticas | `app/Controllers/StatisticsController.php`, `app/Services/Statistics/`, `app/Views/statistics/index.php`, `public/statistics/index.php`, `public/assets/js/statistics/index.js`, `public/assets/css/statistics.css` |
| Fuentes compartidas | `ActivitySeries`, `RecordQuery`, `RecordIndicators`, `EventMap`, `TaskService`, `GoalService`, `SurveyResults`, `Overview`, `TreasuryService`, `InventoryService` y mapas compartidos |
| Territorio | `bin/geometries.php`, `bin/prepare-geometries.py`, paquete en `database/geometries/tamaulipas/`, API territorial e integración con Geocodificación |
| Servicios y UI | Registro de exportadores, escritor PDF, vistas y scripts de Operación, Personas, Servicios, mapas y menú |
| Validación | `tests/etapa6.php`, `tests/etapa6-browser.js`, `tests/etapa6-volume.php`, `tests/etapa6-load.php`, ampliaciones en Dashboard y en el router de pruebas |

## 5. Migración

`20261214_021_estadisticas.php` registra el módulo opcional, sus dos permisos y el catálogo geográfico. Carga la copia geográfica inicial desde el paquete local. El sistema de migraciones registra su huella y verifica la versión aplicada.

## 6. Modelo de datos

| Tabla | Contenido |
|---|---|
| `estadisticas_publicaciones` | Una cohorte demográfica publicada por elección, organización, autor, fecha de referencia, publicación y resultados protegidos |
| `geo_versiones` | Identificación, fecha de extracción, fuente y atribución |
| `geo_areas` | Versión, claves, nombre, geometría WGS84 simplificada, huella, URL de origen y atributos públicos de población |
| `geo_municipios_vinculos` | Correspondencia comprobada entre una clave de versión y el municipio local, con evidencia de asociación |

## 7. Permisos

La organización y la elección habilitan el módulo `estadisticas` mediante el mecanismo vigente. El permiso `estadisticas.ver` requiere alcance electoral amplio. Las secciones mantienen los permisos y predicados de origen. `estadisticas.publicar` exige la misma amplitud y acceso amplio de Personas. Las exportaciones comprueban los permisos de generación y descarga en cada fase y permanecen ligadas a la elección elegida.

## 8. Componentes reutilizados

SicratUI, Lucide, estilos y temas de SICRAT, ApexCharts, Leaflet, SicratMaps, los formularios de alta, selección existente de registros en los mapas, OperationalTime, Registro de exportadores, TCPDF y OpenSpout.

## 9. Secciones

| Sección | Contenido |
|---|---|
| Panorama general | Existencias actuales, registros del periodo, actividad mensual, distribución por módulo y comparación |
| Composición poblacional | Publicación administrativa fija de edad y sexo, con contexto público INEGI presentado por separado |
| Distribución territorial | Referencias, cobertura publicada, polígonos estatales y municipales y tabla de rangos |
| Composición organizacional | Integrantes, niveles, roles autorizados, estructuras, integridad y transiciones explícitas |
| Seguimiento operativo | Eventos y brigadas, Tareas, Metas e Interacciones |
| Atención y solicitudes | Peticiones, Incidencias, estados, categorías, prioridades, evolución y duraciones válidas |
| Encuestas | Series y versiones, borradores de la cuenta, resultados congelados de una versión, objetivos y cortes |
| Recursos | Caja y movimientos financieros, inventario por unidades y existencias por almacén |
| Calidad de información | Completitud, disponibilidad, coherencia de geografía y puntos pendientes de revisión |

## 10. Definiciones y fórmulas

El [catálogo técnico](CATALOGO_INDICADORES_SICRAT.md) documenta fuentes, fórmulas, unidades, condiciones, permisos y tratamiento de ausencias. La página y las exportaciones usan las mismas consultas autorizadas.

## 11. Fuentes

Personas y Estructura, historial de operaciones, catálogos, publicaciones de Eventos y Encuestas, casos de atención, libro de caja, movimientos aplicados de Inventario y el servicio público del Catálogo Único de INEGI.

## 12. Filtros y comparaciones

Este mes, trimestre, año, todo el periodo y personalizado. Las comparaciones indican ambas ventanas, valores, diferencias y, cuando hay base positiva, variaciones porcentuales. Los filtros de tipo, estado, modalidad, prioridad, categoría, versión, periodo publicado, producto, concepto y territorio afectan únicamente las consultas que los admiten. Las publicaciones congeladas aplican sus propios cortes.

## 13. Fechas y cortes

`OperationalTime` aplica la zona civil configurada a las ventanas y, para instantes canónicos, las convierte a UTC. Las series distinguen creación, recepción, actividad realizada y finalización. Las duraciones aceptan registros con UTC verificable. El historial conserva las fechas civiles anteriores cuando sólo existe esa representación.

## 14. Geometrías incorporadas

Versión inicial `INEGI-servicio-2026-12-14-28`, con el área estatal de Tamaulipas y sus 43 áreas geoestadísticas municipales. La preparación verifica topología, WGS84, claves y unicidad. La simplificación conserva topología y recupera el original si pierde validez o el cambio relativo de área excede el 1 % en el plano de coordenadas.

## 15. Fuente y atribución territorial

La versión corresponde a una extracción fechada del servicio vectorial, sin inferir una edición distinta desde los atributos del servicio. Los límites son geoestadísticos. Los archivos conservan su contenido original y se incluyen comprimidos. La población pública mantiene la fuente y fecha de consulta del servicio. [Catálogo Único de INEGI](https://www.inegi.org.mx/servicios/catalogounico/) · [Marco Geoestadístico](https://www.inegi.org.mx/temas/mg/) · [Términos de libre uso de INEGI](https://inegi.org.mx/inegi/terminos.html).

## 16. Almacenamiento geográfico

Originales comprimidos fuera de la raíz pública, geometrías simplificadas por versión y clave en MySQL o MariaDB, API que carga un estado por petición. El vínculo exige nombre y clave compatibles en la entidad correspondiente. Una referencia que carece de enlace permanece en la tabla. Los mapas anteriores consultan polígonos bajo demanda y preservan las bandas originales. Geocodificación muestra un contraste orientativo del punto guardado de una sede autorizada y conserva el proceso de revisión.

## 17. Exportaciones

El motor existente solicita, ejecuta, registra y descarga PDF, XLSX y CSV. La interfaz permite exportar una sección, indicadores elegidos o el informe de todas las secciones autorizadas. PNG se descarga desde la gráfica tras volver a consultar la autorización del informe. El informe conserva los filtros y cortes de la solicitud, resultados, intervalos y definiciones. El XLSX usa una hoja inicial de contexto y hojas de resultados. Las celdas de texto con prefijos de fórmula se escapan.

La firma de los resultados agregados se vuelve a calcular al descargar. Si cambian el alcance o los datos usados en una exportación, se requiere generar otra copia. Las publicaciones conservan su resultado congelado.

## 18. Agregaciones

Conteos, distribuciones, mediana, sumas DECIMAL y relaciones se calculan en SQL. El avance de metas reutiliza lotes por clave y el servicio de cálculo de progreso. Los CSV y hojas se generan desde datos agregados. El modelo conserva existencias en su origen y separa conteos de participaciones, personas únicas y conteos agregados.

## 19. Caché

Estadísticas consulta en línea y mantiene separación de caché por el diseño existente. La PWA precarga los activos estáticos y conserva la política privada del Dashboard. Las publicaciones son persistencia histórica, no caché. La validación de solicitudes se realiza en cada lectura y exportación.

## 20. Exactitud

Las pruebas contrastan la cohorte activa, la fecha de capturas y finalizaciones, las asignaciones durante validación y los periodos comparables. En el fixture de caja, 1,234.56 MXN de ingreso y 200.15 MXN de egreso producen 1,034.41 MXN de flujo. Una entrada de 10.000 piezas con mínimo 12.000 queda bajo el mínimo. Quince sedes sintéticas en Reynosa publican 10–19 y conservan ambos extremos en API y exportaciones.

## 21. Privacidad

Se verifican la denegación inicial, la elección y los permisos de origen, las secciones restringidas, la inmovilidad de una publicación bajo filtros sucesivos y la separación de exportaciones al revocar un permiso. Las cohortes de composición son fijas, las celdas pequeñas se reservan con sus complementos y la interfaz presenta bandas tal como fueron publicadas.

## 22. Automatización

`tests/integration.php --etapa6` prepara su propia base desechable y valida HTTP, cálculo y exportaciones. `--etapa6-browser` añade Chrome. `--etapa6-volumen` añade medición con tamaños crecientes y tres lecturas concurrentes.

## 23. Navegador

Se comprueban 320, 390, 768, 1280 y 1920 px, tema claro y oscuro, interacción táctil emulada, PWA, menú, opciones, formularios de exportación, mapa y retiro de instancias. El ZIP contiene vistas con datos sintéticos y ejemplos salidos del worker.

## 24. Rendimiento

MySQL 8.0.46, mediana en milisegundos de tres lecturas por escenario. El conjunto máximo contiene 100.000 peticiones, 25.000 transiciones UTC, 10.000 personas con participación, 10.000 ingresos con asiento de caja y 10.000 entradas aplicadas, además del conjunto funcional.

| Peticiones | Dashboard | Panorama | Atención | Calidad | Finanzas | Inventario | Territorio |
|---:|---:|---:|---:|---:|---:|---:|---:|
| 100 | 12,01 | 5,23 | 8,42 | 1,36 | 3,42 | 2,23 | 5,38 |
| 1.000 | 11,79 | 11,26 | 31,88 | 1,54 | 2,69 | 2,43 | 4,89 |
| 3.000 | 20,53 | 24,52 | 84,53 | 2,42 | 4,09 | 4,01 | 5,62 |
| 10.000 | 47,67 | 80,10 | 287,39 | 5,16 | 5,12 | 6,20 | 6,39 |
| 25.000 | 108,08 | 195,19 | 715,38 | 11,41 | 10,31 | 13,53 | 9,23 |
| 50.000 | 202,91 | 381,59 | 1.451,91 | 22,22 | 18,14 | 27,29 | 13,87 |
| 100.000 | 405,49 | 786,31 | 2.972,60 | 42,93 | 45,69 | 50,27 | 26,35 |

En el conjunto mayor, Atención utilizó 15 consultas, 2.968,57 ms acumulados de ejecución SQL y 6.344 bytes de respuesta. Dashboard utilizó 33 consultas y 7.656 bytes. El máximo observado del proceso fue 22 MiB. La capa de un estado ocupó 348.704 bytes de JSON sin compresión. Las tres lecturas simultáneas de Atención completaron en 5.671–5.818 ms. La reutilización de permisos y catálogo se limita a una lectura. La prueba de alcance restringido del Dashboard pasó de 120 a 26 consultas.

En la captura funcional de Chrome, Dashboard estuvo listo a los 230 ms desde la navegación y las primeras gráficas a los 165 ms. La detección de cambios de sección muestrea cada 100 ms, por lo que las lecturas cortas quedaron entre 104 y 105 ms, con esa resolución. El lote de cuatro exportaciones de entrega tardó 979,1 ms en MySQL 8, incluido el inicio del worker. El PDF revisado tiene 16 páginas. El ZIP incluye 18 capturas, tres ejemplos y tres archivos de medición.

La carga se midió en bases locales desechables. Los resultados describen estos conjuntos y no constituyen garantías de capacidad. El plan inspeccionado usa el índice de contexto y fecha existente para las peticiones del periodo. Se mantiene la consulta bajo demanda y la separación de fuentes.

## 25. Regresiones

| Suite local | Resultado |
|---|---|
| Etapa 6, MySQL 8.0.46 | 336 comprobaciones HTTP y BD, 24 de Chrome y volumen hasta 100.000 |
| Etapa 6, MariaDB 10.4.21 | 333 comprobaciones HTTP y BD con navegador, 23 de Chrome. Reejecución del PDF corregido con 332 comprobaciones HTTP y BD |
| Dashboard, MariaDB | 220 comprobaciones HTTP y BD y 26 en Chrome, incluida reapertura offline |
| Etapas 2, 3, 4 y 5, MariaDB | 903, 1.022, 1.017 y 1.063 comprobaciones HTTP y BD en bases separadas |
| Mensajería y regresión histórica ampliada, MariaDB | 3.283 comprobaciones. Incluye Fases 1–7, permisos, Jornada, Finanzas, Inventario, respaldos, restauración, servicios, exportaciones y mensajería |
| PWA, MySQL 8 | 151 comprobaciones HTTP y BD, 40 de persistencia y 72 de navegador |

La prueba ampliada de navegación detectó el enlace de agenda presente en el HTML de una elección con Eventos deshabilitado. La vista ahora añade ese enlace después de recibir la respuesta autorizada. La suite ampliada posterior pasó con la corrección. El PDF se volvió a renderizar después de corregir el origen horizontal de cada fila. Se revisaron la primera y la última página y se verificó que los importes del XLSX fueran celdas numéricas.

## 26. Problemas corregidos durante la validación

El router de ensayo incorpora la página de Estadísticas. La página declara el inicializador que consume el encabezado de SICRAT. La selección territorial normaliza claves de array numéricas. El generador de secuencias usa una tabla normal dentro de la base desechable para que MySQL pueda reutilizar sus alias. El generador de ejemplos identifica con folios los movimientos ficticios.

## 27. Límites y pendientes

- La copia geográfica incluida cubre Tamaulipas. Otros estados requieren incorporar sus fuentes oficiales mediante el mismo proceso. Las colonias conservan su función de catálogo. La presentación municipal distingue una geometría sin vínculo de una forma ausente. Cuando una publicación omite un grupo, su fuente no permite distinguir ausencia de reserva o datos.
- Los históricos sin fin verificable, las fechas de creación de eventos sin historial, la evolución histórica de calidad y del avance de metas, y una cifra global confiable de duplicados quedan sin valor agregado. Escolaridad y ocupación carecen de campo administrativo en el modelo actual.
- Los saldos de cuentas son organizacionales. Recursos separa el flujo de la elección y las existencias por almacén autorizado, con límite explícito en la tabla de detalle.
- La normalización transversal de fechas, vencimientos de Aprobaciones, transferencia intermitente de contexto offline entre pestañas, reinicios de perfiles combinados de Chrome y aislamiento de sesiones entre suites permanecen como pendientes de consolidación. Continúa pendiente la prueba simulada de Usuarios y la verificación física de cámara, GPS y PWA.

## 28. Instalación y verificación

1. Configurar el entorno de prueba con PHP 8.3 y una base local desechable. El servidor y los tests se ejecutan en loopback.
2. Ejecutar `php database/migrate.php` sobre la base local prevista y `php bin/build-pwa.php`. Las pruebas integradas crean y migran su propia base.
3. Habilitar Estadísticas en la organización y la elección. Otorgar `estadisticas.ver` con alcance de elección u organización a las cuentas autorizadas y conservar sus permisos de módulos de origen.
4. Si se decide incorporar otro paquete oficial, usar `bin/prepare-geometries.py` con Shapely 2 para preparar y validar la copia. Después ejecutar `php bin/geometries.php directorio-del-paquete` con conexión a una base local.
5. Ejecutar las suites y revisar el catálogo técnico y los ejemplos del ZIP. Los archivos de ensayo se guardan en el directorio temporal informado por cada suite.

## 29. Recomendaciones para la etapa 7

Revisar y aprobar primero los resultados y el alcance geográfico. Consolidar horas y vencimientos en los módulos, verificar hardware real y ampliar la estrategia de medición con datos sintéticos y distribuciones de volumen representativas. Evaluar precálculo de duraciones sólo si el uso real lo requiere.
