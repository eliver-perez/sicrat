# SICRAT RC2 · Aislamiento de Secciones y marco INE 2026–2027

Base `6fba97a`, rama `preproduccion-20261217`. PWA `9b139fd49b73be85`.

## Causas y correcciones

`GeographyService::sectionsScope()` devolvía `1=1` para el Superadministrador. `assertSection()` omitía la comprobación para ese mismo perfil. Por ello el listado presentaba el catálogo maestro completo aunque se hubiera seleccionado LFD. La resolución por UUID de Personas y las asignaciones territoriales permitían ampliar esa exposición. Ahora la consulta operativa y las escrituras exigen la asociación de la sección con la elección de destino, también para administración global. La búsqueda por número usada en importaciones aplica el mismo contexto.

El maestro compartido es `secciones_electorales`. La habilitación existente es `secciones_procesos`, cuya clave primaria es `(proceso,seccion)`. `procesos_electorales.organizacion` determina la organización habilitada. Esa relación permite que una misma sección física sea habilitada expresamente por varias organizaciones. Las responsabilidades permanecen en sus tablas operativas. Esta entrega utiliza las relaciones actuales y requiere las migraciones existentes hasta 051. No añade tablas ni migraciones.

Se corrigieron los consumidores de Secciones, Personas/importaciones, asignaciones de usuarios, catálogo territorial de Estructura y selección de secciones de Jornada. Estadísticas ya establece organización y elección desde `Statistics/Access`; Territorio filtra sus referencias operativas por `secciones_procesos`. Las consultas del catálogo oficial permanecen independientes de las habilitaciones.

Alta masiva y Territorio usan `geo_territorial_versiones`, `geo_territorial_areas`, `geo_territorial_relaciones` y las políticas de `Territory/Catalog`. La diferencia estaba en una condición adicional de Alta masiva que rechazaba una edición histórica autorizada cuando faltaba fecha electoral. Se retiró esa condición y se conserva la validación de vigencia declarada. La interfaz muestra proceso/edición y conserva el motivo del bloqueo junto al selector aunque se modifiquen otros criterios. Una instalación sin esquema territorial recibe un mensaje que identifica la dependencia.

Además, las claves municipales del INE difieren de las geoestadísticas. En el paquete actual Monterrey es `040` y San Nicolás de los Garza `047`. `Catalog::link()` exigía coincidencia de clave y nombre con la tabla operativa. Ahora las ediciones INE utilizan una coincidencia nominal única dentro de la entidad, normalizando acentos y abreviaturas comunes. Las coincidencias ambiguas siguen pendientes. Los registros físicos incompatibles se muestran como conflictos y conservan sus datos.

## Diagnóstico existente

En la base local configurada, 0722–0728 de Miguel Alemán tienen asociaciones con **Eleccion MA / Presidencia Miguel Aleman**. Se encontraron cero secciones sin asociación electoral. Esa base carece de `geo_territorial_versiones`, por lo que el diagnóstico de la configuración territorial del VPS debe ejecutarse en su propia base. Se realizaron consultas de sólo lectura sobre la instalación local.

Ejecutar `php bin/sections-diagnostic.php` en el VPS para obtener IDs, referencias organizacionales/electorales y conteos de dependencias. Conservar el resultado en almacenamiento privado. Si aparecen registros sin habilitación verificable, cotejar auditoría, usuario registrador, Personas, casillas y responsabilidades. Un operador autorizado debe documentar el contexto legítimo antes de habilitar explícitamente la sección mediante el alta individual. Los casos con evidencia contradictoria permanecen pendientes de resolución.

## Paquete oficial

Edición independiente `ine-pef-2026-2027-octubre`. Originales descargados del portal oficial el 1 de enero de 2027. Catálogos publicados bajo `CATALOGOS 19OCT26 PEF 2026-2027`, corte **19 de octubre de 2026**. Polígonos publicados bajo `MGS_UTM_SHAPEFILE_15OCT_2026`, corte **15 de octubre de 2026**. Se conservaron ambos cortes y sus originales en el manifiesto.

| Capa de Nuevo León | Registros |
|---|---:|
| Entidad | 1 |
| Municipios electorales | 51 |
| Distritos locales | 26 |
| Distritos federales | 14 |
| Secciones con polígonos | 3,156 |
| Relaciones verificadas | 12,715 |
| Relaciones pendientes | 0 |

Se cotejaron las 3,156 claves del XLSX de secciones federales con el de distritos locales. Coinciden entidad, distrito federal y municipio. El preparador verificó las relaciones de los polígonos contra los catálogos, cobertura exacta de claves, CRS, geometría e integridad SHA-256. No hubo reparaciones geométricas ni excepciones de límites. El paquete validado ocupa 8,255,180 bytes sin contar su manifiesto. Su huella de manifiesto es `4d713af892fed22b7ed7e5a0bb74abbab5258d5d9f64140da96ec8e971ba647e`.

Los polígonos municipales de Monterrey y San Nicolás difieren de la edición histórica, sin trasladar automáticamente sus relaciones operativas. La edición histórica 2023–2024 conserva 2,912 secciones. La edición nueva contiene 3,156. La comparación de relaciones arroja 1,352 incorporaciones y 376 ausencias, sin cambios de destino entre las relaciones comunes. Estas diferencias requieren revisión cuando afecten a registros operativos. El alta masiva presenta los conflictos frente al maestro físico.

El acuerdo INE/CG526/2026 aprueba el marco 2026–2027 e incorpora como antecedente INE/CG523/2026 sobre Monterrey y San Nicolás. Se verificó su identificación y fecha oficial, 3 de septiembre de 2026. La descarga directa de los PDF y del anexo técnico del repositorio quedó bloqueada por su protección web. Queda pendiente el cotejo detallado del anexo de CG523 con cada modificación limítrofe. La validación técnica descrita corresponde a los productos publicados explícitamente para PEF 2026–2027, con sus cortes declarados. [Acuerdo CG526](https://repositoriodocumental.ine.mx/xmlui/handle/123456789/189757), [acuerdo CG523](https://repositoriodocumental.ine.mx/xmlui/handle/123456789/189755), [catálogos](https://cartografia.ine.mx/productosCartograficos/catalogos), [bases](https://cartografia.ine.mx/productosCartograficos/bases).

## Pruebas

Se usaron esquemas desechables. El ensayo de aislamiento contiene siete secciones 0722–0728 de Miguel Alemán en organización A y una organización B inicialmente sin habilitaciones. Comprueba listado vacío en B, conservación en A, cambio de contexto, rechazo de UUID ajenos en consulta y edición, rechazo de UUID/número ajenos en Personas, alta e idempotencia por elección, CSV/XLSX, conflictos y auditoría. Chrome comprueba ambos temas, 390 y 1280 px, teclado, importación y confirmación en B. El caso de importaciones usa el resolvedor compartido de secciones. No se ejecutó una importación masiva de participantes de Eventos en esta entrega.

Las pruebas oficiales ejercitan las 747 secciones de Monterrey, distritos locales 01 y 26, su unión y el estado completo. Las tres filas incompatibles del maestro sintético se separan para revisión. Se comprueba la repetición de cada operación, conservación del registro incompatible, disponibilidad de Territorio con la edición autorizada y consulta histórica explícita. Se comprobó Territorio mediante su API y Chrome, contando sus 26 capas de distritos locales de la edición nueva. Se inspeccionó visualmente el mapa móvil y Chrome verificó la vista previa oficial de las 747 secciones de Monterrey.

Resultados finales en MySQL 8.0.46 y MariaDB 10.4.21, 76 comprobaciones HTTP/BD por motor y Chrome sin excepciones JavaScript. La suite de políticas PWA pasó 16 comprobaciones. En los datos oficiales los distritos locales 01 y 26 contienen 205 secciones y su unión con Monterrey contiene 874. El alta estatal habilitó las 3,153 secciones compatibles y dejó tres conflictos del maestro sintético en revisión. Las siete secciones de Miguel Alemán permanecieron en A.

Comandos de reproducción con acceso local autorizado a cada motor, definiendo las variables de conexión del laboratorio por entorno.

```sh
php tests/integration.php --section-batch --electoral-official --browser
node tests/pwa-unit.js
php bin/geometries.php validate storage/private/cartografia/package-19-ine-2026
```

## Actualizar el VPS

Respaldar base y almacenamiento privado. Distribuir el commit de esta entrega por el remoto habitual y copiar el paquete privado validado al VPS. Desde la raíz del proyecto ejecutar lo siguiente, ajustando la ruta del paquete.

```sh
git switch preproduccion-20261217
git pull --ff-only origin preproduccion-20261217
php database/migrate.php
php bin/sections-diagnostic.php > /ruta/privada/diagnostico-secciones.json
php bin/geometries.php validate /ruta/privada/package-19-ine-2026
php bin/geometries.php import /ruta/privada/package-19-ine-2026
php bin/geometries.php activate 19 INE ine-pef-2026-2027-octubre
php bin/build-pwa.php
```

En Configuración electoral → Cartografía territorial, autorizar Nuevo León y seleccionar la edición para la organización y elección. Territorio y Alta masiva utilizarán esa misma selección. La publicación del paquete conserva las habilitaciones existentes. Seleccionar organización/elección, abrir Alta masiva, revisar y confirmar los criterios deseados. Renovar la PWA con conexión.

Para reconstruir desde originales, utilizar Python 3.10 o posterior en un entorno virtual con `openpyxl shapely>=2.1 pyproj pyshp py7zr`. La especificación incluye huellas de los originales descargados. Si el INE cambia un archivo, el descargador detiene la reconstrucción para revisar el nuevo corte.

```sh
python bin/download-electoral.py database/geometries/specifications/19-ine-2026-2027.json /ruta/privada/originales-ine-2026
python bin/prepare-geometries.py --spec /ruta/privada/originales-ine-2026/spec.json --output /ruta/privada/package-19-ine-2026
php bin/geometries.php validate /ruta/privada/package-19-ine-2026
```
