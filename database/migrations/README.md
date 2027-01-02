# Migraciones de SICRAT

El SQL original es el punto de partida y permanece intacto. No ejecutar migraciones desde páginas o peticiones API.

Antes de aplicar en una base con datos: respaldar y comprobar restauración, revisar el nombre de base configurado y ejecutar el diagnóstico de lectura `php database/preflight.php`. Después ejecutar explícitamente:

```sh
php database/migrate.php
```

El ejecutor registra nombre y SHA-256 en `esquema_migraciones`, aplica los archivos PHP por orden y usa un bloqueo para evitar dos ejecutores simultáneos. Repetirlo no reaplica migraciones completas. Una migración ya registrada no puede modificarse; un cambio posterior requiere otro archivo.

MySQL/MariaDB hacen commit implícito en DDL. Las migraciones de esta fase consultan columnas e índices antes de añadirlos y admiten reanudar pasos parciales. No se promete atomicidad de toda la migración. Ejecutar con la aplicación detenida durante el cambio de esquema y desplegar el código junto con su esquema compatible.

## 20261011_001_identidad_personas.php

- Añade código de diez caracteres a personas, comprueba duplicados antes de crear UNIQUE, asigna códigos solo a registros que no los tienen y después impone NOT NULL. El backfill recorre grupos de cien y reintenta colisiones.
- Conserva IDs, UUID, nombres, organización, sección y demás campos existentes.
- Permite sección NULL.
- Añade dos banderas independientes de unicidad en organizaciones, activadas por defecto.
- Añade índices NO únicos por organización e identificador/contacto.
- Añade `usuarios.persona` nullable con índice y FK; las cuentas existentes quedan sin vincular.
- CURP y clave históricamente repetidas se conservan. La regla activa impide nuevas altas/cambios repetidos, sin exigir eliminar fichas anteriores. Todas las escrituras de identidad y política de la aplicación bloquean la fila de organización dentro de su transacción.

No se incluye un `down` automático que borre códigos permanentes o vínculos ya usados. Volver a imponer sección obligatoria tampoco es seguro después de altas rápidas. La reversión de datos requiere restaurar un respaldo validado o diseñar una migración compensatoria según los datos reales. No volver a una versión anterior que inserta personas sin código: su alta sería incompatible con NOT NULL.

## 20261011_002_importaciones_personas.php

Añade área de revisión específica de importaciones de personas y sus filas, con FKs e índices. No representa infraestructura general de archivos, trabajos ni auditoría. Los archivos originales no se conservan; las filas/resultados caducan a las 24 horas. Al cargar otro archivo se eliminan una importación ya caducada por carga, con sus filas mediante FK. La caducidad impide acceso aunque la limpieza física no haya ocurrido. Una limpieza programada general corresponde a una fase posterior.

Eliminar estas tablas para revertir pierde las revisiones y resultados temporales. Solo sería razonable hacerlo después de comprobar que no hay importaciones que deban conservarse.

Las pruebas importan el esquema original en una base desechable, añaden datos previos, ejecutan ambas migraciones, verifican conservación y repiten el ejecutor. La base local de trabajo se migró después de restaurar su respaldo en otra base desechable, ensayar las migraciones y comparar todos los campos originales de personas, usuarios y organizaciones. No se intervino en producción.


## 20261012_003_autorizacion.php

Preflight de cuentas por persona, UNIQUE nullable para `usuarios.persona`, ampliación de los tres identificadores de permiso a 128 caracteres conservando IDs/FKs, roles propios de una organización y permisos globales, plantillas electorales, permisos por elección, alcances/editor/fecha. Añade catálogo y configuración de módulos y secciones autorizadas. No cambia contraseñas, sesiones ni vínculos electorales existentes. Las tablas de permisos conservan sus UUID anteriores.

## 20261012_004_estructuras.php

Preflight de estructura antigua: exige cuentas vinculadas a personas de la misma organización, relaciones sin ciclos ni cruce electoral, orden válido y responsables activos. Un conflicto se informa sin borrar/fusionar/crear identidades. Evoluciona `estructura` conservando IDs y columnas originales, añade contenedores y personas, niveles por elección, proyecciones activas/históricas, historial y solicitudes específicas de transferencias. Reutiliza `estructura_relaciones` y conserva las referencias de `personas_responsables`.

La columna generada nullable `persona_activa` y su índice único permiten varias proyecciones históricas y exactamente una activa por persona/elección. La adaptación de datos antiguos es transaccional después del DDL. La aplicación actual debe desplegarse junto con estas migraciones; los cambios DDL no tienen reversión automática destructiva.

El módulo de estructura queda sin habilitar por defecto. El Super Administrador autoriza su disponibilidad para la organización y, cuando corresponda, la elección; el administrador selecciona su uso dentro de esos límites. Los componentes esenciales permanecen disponibles.

## 20261012_005_servicios_comunes.php

Reutiliza `auditoria` y `archivos`: añade referencia/información JSON e índices de auditoría, permite contexto global NULL; añade elección, integridad, estado, dimensiones y variantes privadas de archivos, y amplía tamaño a BIGINT. Conserva todos los IDs y campos anteriores. Un archivo antiguo queda `historico`: su ruta no se publica ni se transforma sin revisión explícita.

El preflight rechaza auditoría electoral con organización incompatible y archivos cuyo cargador ordinario pertenece a otro cliente antes del primer DDL. No concilia ni elimina datos.

Añade aprobaciones/pasos, trabajos, notificaciones/configuración/envíos, exportaciones, respaldos/política y restauraciones. Las tablas de transferencias de Fase 3 permanecen intactas. Se añaden permisos granulares, con plantilla electoral del administrador, sin conceder privilegios de backup a clientes. Valores iniciales: BD diaria, archivos full semanal, incremental diario, retención 14 días.

Se ensayó en bases desechables, con datos/conflictos históricos y mediante restauración del respaldo real local. La aplicación local preservó los registros originales de 76 tablas y la reejecución no dejó migraciones pendientes. El SQL original, las cuatro migraciones anteriores y los informes previos conservaron sus hashes. El procedimiento y respaldo están documentados en `FASE4.md`; no existe un `down` destructivo.


## 20261012_007_finanzas_inventario.php

Añade 28 tablas de finanzas, inventario y control de recursos. No altera columnas de tablas anteriores ni genera saldos/movimientos durante backfill. Reutiliza personas, organización/elección, roles, módulos y los motores comunes de auditoría, aprobación, archivos, notificaciones, exportación y cola.

El preflight de tablas coincidentes comprueba InnoDB, columnas/tipos/longitudes/escala DECIMAL, claves foráneas e identificadores únicos requeridos. Rechaza contextos y relaciones históricas incompatibles antes del DDL; no borra ni corrige registros automáticamente. `CREATE TABLE IF NOT EXISTS` permite reanudar las tablas completas creadas antes de una interrupción, sujeto a esas comprobaciones.

Añade 23 permisos granulares y su plantilla electoral del administrador con alcance de organización. Marca Finanzas e Inventario como implementados; conserva autorizaciones y selecciones de clientes. La disponibilidad requiere autorización del Super Administrador y selección administrativa dentro de los límites existentes. No habilita Jornada Electoral.

Dinero MXN `DECIMAL(14,2)`, cantidades `DECIMAL(14,3)`, folios por organización/tipo/año. Pagos, caja, revisiones y movimientos conservan su historia; las cancelaciones/reversiones generan trazabilidad en vez de borrar operaciones. El código serializa escrituras por organización y revalida saldos bajo bloqueo.

Antes de aplicar en otra instalación, respaldar y ensayar restauración con el procedimiento general de este documento. El DDL no es una transacción reversible completa; no existe `down` destructivo. Validación y resultado de la aplicación local en `FASE6.md`. Los SQL originales y las migraciones 001–006 permanecen intactos.

## 20261017_011_catalogos_geograficos.php

Corrige duplicados físicos de los catálogos de ubicación. El SQL original de geografía usa INSERT sin protección de repetición y contiene además cuatro nombres de municipios repetidos dentro de Oaxaca. Permanece intacto; no se debe volver a ejecutarlo sobre una instalación poblada.

La migración conserva el ID menor por identidad geográfica, archiva cada fila fusionada en `geografia_fusiones` y reasigna todas sus referencias declaradas por FK antes de eliminar exclusivamente el duplicado. Los municipios se comparan dentro de su estado; localidades y colonias dentro de su padre y código postal. Si dos municipios homónimos tienen claves oficiales distintas, aborta para revisión. Conserva homónimos con códigos postales diferentes. No elimina personas, domicilios, secciones ni códigos postales. Una colisión de integridad revierte la transacción de limpieza.

Añade índices únicos para impedir que una carga repetida o concurrente vuelva a duplicar los catálogos. CP nulo y vacío comparten una clave generada de ausencia. El DDL admite reanudación y no se modifican migraciones anteriores. No usa DISTINCT para ocultar duplicados. Los IDs antiguos y su destino quedan documentados en la tabla de fusiones; no hay reversión destructiva automática.

Antes de aplicar: respaldar los cuatro catálogos y las referencias afectadas y validar la restauración. Si hay referencias personales, el respaldo requiere el mismo tratamiento privado que el resto de los datos del sistema. Ejecutar durante una ventana sin escrituras. Prueba aislada: `php tests/geography-dedup.php`. El ensayo reproduce dos cargas del catálogo original, verifica FKs adicionales, reanudación, unicidad y conservación de homónimos con CP distinto.

## 20261018_012_mapa_personas.php

Añade `organizaciones_mapa` con el centro (latitud/longitud) y zoom inicial del mapa de Personas, por organización, y autor/fecha de edición. No modifica domicilios ni el SQL original. La configuración se administra desde Personas → Ubicación inicial del mapa, con los mismos permisos administrativos y aislamiento por organización que las reglas de identidad. Las coordenadas de una persona tienen prioridad y la geolocalización solicitada al navegador sólo centra el mapa.

Migración aditiva e idempotente. Probada en base desechable y aplicada de forma individual a la instalación local el 2026-10-19, con su checksum registrado en `esquema_migraciones`. La tabla quedó vacía: cada organización puede guardar su centro desde la interfaz. La migración 011 de geografía permanece pendiente y no se ejecutó durante este ajuste. No ejecutar otras migraciones pendientes como parte de este cambio sin revisar su alcance.

## 20261019_013_niveles_roles.php

Añade `niveles_organizacionales.rol_asociado` (`SMALLINT NULL`) con FK a `usuarios_tipos.id`. El contexto electoral lo conserva el nivel mediante `proceso`; la aplicación admite roles globales o de la organización correspondiente, excluyendo Super Administrador. Todos los niveles existentes quedan sin asociación; no se crean roles ni se reasignan cuentas existentes.

La asociación se utiliza al crear una cuenta para una persona estructurada y al cambiar su nivel. La sincronización modifica únicamente el acceso electoral afectado dentro de la misma transacción y mantiene las verificaciones de permisos y alcance. Cambiar manualmente un rol no modifica niveles; guardar un nivel sin cambiarlo conserva la asignación manual. Cambiar la configuración del rol asociado tampoco reasigna masivamente cuentas.

Validación aislada: `php tests/integration.php --phase3 --level-role --browser`. La suite Personas/Estructura puede añadirse con `--persons-structure`. Incluye creación derivada, niveles sin rol, aislamiento, permisos efectivos, modificación manual, rollback y Chrome de escritorio/móvil.

## 20261109_014_dashboard.php

Crea `dashboard_notas`, notas generales privadas por usuario con recordatorio UTC, estado y fijado. Añade índices por propietario/estado/recordatorio, auditoría por organización/elección/fecha e incorporaciones de estructura por elección/estado/fecha. No añade permisos ni cambia datos históricos. Sólo se ejecutó sobre bases desechables durante el desarrollo; aplicar siguiendo el procedimiento de migraciones antes de usar el nuevo Dashboard. Ver `DASHBOARD.md`.

## 20261213_018_eventos.php

Añade metadatos de tipo y de ubicación en Eventos, la vía administrativa de participación y la clave de idempotencia de externos. Conserva la referencia histórica a `personas_procesos`. El área temporal de importación relaciona lote, evento y trabajo. La publicación territorial por evento conserva rangos ya autorizados y se genera al finalizar. Los tipos históricos se inicializan con importación deshabilitada.

Los campos son aditivos y el ejecutor comprueba su existencia. La verificación de esta migración se hace con bases locales desechables mediante `php tests/integration.php --etapa3`. La secuencia de instalación y las reglas funcionales están en el [informe de la Etapa 3](../../INFORME_ETAPA3_SICRAT.md).

### 019 · Encuestas, tareas y metas

`20261213_019_encuestas_tareas_metas.php` incorpora modo de privacidad y objetivo opcional por versión, UTC para nuevas capturas identificadas, descripciones de metas, envíos anónimos sin relaciones personales, publicaciones agregadas inmutables y sedes públicas. Conserva los datos y las fechas de aplicaciones existentes. Las versiones que existían antes de la migración quedan en modo histórico protegido. La clasificación de una encuesta se define al preparar una nueva versión.

Las publicaciones de resultados y cobertura se crean desde las operaciones del módulo. La migración no publica datos históricos ni geocodifica domicilios. Requiere las migraciones anteriores, incluida la infraestructura de ubicaciones de Etapa 2.

### 020 · Atención operativa

`20261213_020_atencion_operativa.php` añade asunto, referencia física, procedencia municipal y registro UTC a Peticiones e incidencias. Añade instantes UTC de actividad y captura a Interacciones, y metadatos de tiempo y cobertura a las sedes, el historial y la auditoría. Las fechas históricas y el SQL base se conservan. Ver el [informe de la Etapa 5](../../INFORME_ETAPA5_SICRAT.md).

## 021 · Estadísticas e infraestructura territorial (20261214)

Registra el módulo opcional Estadísticas y sus permisos electorales de consulta y publicación. Incorpora una publicación administrativa fija por elección y un catálogo versionado de polígonos oficiales. La muestra de Tamaulipas se instala desde el paquete local y conserva vínculos explícitos con los catálogos. El comando `bin/geometries.php` admite otros paquetes preparados con `bin/prepare-geometries.py` en el entorno local.

## 022 · Cartografía territorial multiestado (20261215)

`20261215_022_cartografia_territorial.php` incorpora versiones por fuente y entidad, capas tipadas, relaciones oficiales y correspondencias documentadas. Proyecta el catálogo de la Etapa 6 hacia la API nueva y conserva la geometría en sus tablas originales. La configuración por organización o elección se guarda en tablas propias. Los paquetes nuevos pasan por validación, importación y activación explícita mediante CLI. Una versión histórica se puede publicar para consulta con `publish-history`.

Consulta el [informe de la Etapa 6B](../../INFORME_ETAPA6B_SICRAT.md) para el procedimiento local y los cortes disponibles.

## 023 y 024 · Instantes de aprobaciones, sesiones y última conexión

Las migraciones añaden columnas UTC nullable para solicitudes, pasos, sesiones y la última conexión. Los valores históricos se conservan. Los vencimientos anteriores mantienen la interpretación civil de la aplicación histórica en `America/Mexico_City`. Los nuevos se comparan mediante UTC, con caducidad inclusiva en el instante límite. Se conserva una representación civil de compatibilidad y se presenta a partir del instante UTC cuando se conoce.

El DDL comprueba la existencia de cada columna e índice. Los procesos web y CLI requieren el esquema de su release. `php tests/etapa7-migrations.php` ensaya desde el esquema limpio y 022, preserva huellas y repite el ejecutor.

## 025 · Índice del historial de Atención

Añade un índice por entidad, registro, organización, elección e instante UTC. Permite consultar los eventos del expediente bajo su contexto y evita búsquedas masivas por organización en planes locales de MariaDB. Los datos históricos se conservan. El ensayo de Etapa 7 compara los conteos, promedios y medianas de las consultas en ambos motores.

## 026 · Instantes de las proyecciones de Estructura

Guarda en UTC las nuevas incorporaciones y bajas de integrantes por elección. El Dashboard agrupa las incorporaciones verificables por día en la zona global y conserva la fecha civil de las filas históricas. La actualización mantiene las fechas antiguas y los vínculos.

## 027–045 · Consolidación de instantes y horarios

| Migración | Campos e índices añadidos |
|---|---|
| 027 | Creación, disponibilidad, lease, inicio y fin UTC de trabajos. Índices para disponibilidad y recuperación |
| 028 | Creación de conversaciones, cambios de política, incorporaciones, silencios, envíos, lecturas y retiros UTC |
| 029 | Registro y retiro de archivos. Solicitud, vencimiento y generación de exportaciones |
| 030 | Inicio y fin proyectados a UTC, zona IANA y creación de Eventos. Registro UTC de participantes e índice de próximos eventos |
| 031 | Índice de selección de trabajos con disponibilidad UTC y registros históricos |
| 032 | Programación y transiciones de Tareas, asignaciones, subtareas y creación de Metas |
| 033 | Vigencia, publicación, archivo y correcciones de Encuestas |
| 034 | Solicitud, ejecución, verificación y configuración de copias. Solicitud, inicio y fin de restauraciones |
| 035 | Registros y revisiones de Finanzas e Inventario, historial y avisos. Entrega de anticipo y autorización de gasto |
| 036 | Emisión, primera lectura, configuración y entregas de notificaciones |
| 037 | Alta, actualización y participación de Personas. Expiración de lotes de importación, coordinación y confirmación de Transporte |
| 038 | Estructuras, asociaciones, niveles, altas, bajas, solicitud y resolución de transferencias e historial |
| 039 | Alta y actualización de usuarios, acceso electoral, cambios de rol y bajas |
| 040 | Marcas técnicas de importación, primera publicación y activación de versiones cartográficas |
| 041 | Índice de lectura por estado e identificador para el selector de vencimientos de Aprobaciones |
| 042 | Instantes de coordenadas y de edición del domicilio |
| 043 | Registro, edición y asociación territorial de casillas y secciones, avisos y generación de resúmenes de Jornada |
| 044 | Marcas de organizaciones, procesos, permisos, territorios, módulos y categorías de Atención |
| 045 | Instante UTC de cada aplicación de esquema observada por el ejecutor. El registro histórico conserva su marca anterior |

Las columnas son anulables. Los registros anteriores mantienen sus horas de origen y sólo se interpretan como instantes verificables donde existe la referencia canónica. El ensayo `php tests/etapa7-migrations.php` aplica el esquema vigente desde la instalación limpia y desde 022 y 026, con comprobación de huellas, relaciones, índices y reejecución. [Política temporal](../../POLITICA_TEMPORAL_SICRAT.md)

## 047 · Módulo Territorio

Registra el módulo opcional `territorio` y el permiso `territorio.ver`. Reutiliza las selecciones de organización y elección de 022 y agrega `geo_territorial_usuario` para restricciones de consulta ligadas a una cuenta y una organización. La actualización conserva los registros previos. Una elección con estados fuera de la lista de su organización queda limitada a la intersección. Sin una lista organizacional explícita, el explorador queda sin estados. La instalación conserva la disponibilidad operativa de los demás módulos y deja Territorio pendiente de habilitación administrativa.

`php tests/integration.php --territory` verifica la transición desde 046, ejecuta las comprobaciones sobre una base desechable y comprueba que la migración se pueda volver a ejecutar.

## 052 · Alta masiva y provisionales

`20270102_052_secciones_resoluciones.php` permite municipio NULL en el maestro y conserva sus claves foráneas. Añade estado provisional y origen INE por elección, equivalencias operativas separadas del catálogo oficial y decisiones de descarte/provisional limitadas a operación, selección, usuario y elección. Es necesaria para representar relaciones desconocidas sin IDs ficticios. Los registros existentes mantienen `provisional=0`; no modifica relaciones oficiales ni geometrías. Ejecutar antes de habilitar la nueva Alta masiva. No aplicar un rollback que restaure NOT NULL mientras existan municipios pendientes; completar o resolver esos registros primero.
